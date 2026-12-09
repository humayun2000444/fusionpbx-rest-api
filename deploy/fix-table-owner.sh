#!/bin/bash
#
# Hand tables the API cannot reach over to fusionpbx.
#
# Since 2026-12-09 the fusionpbx database role is NOT a superuser (the CCL and
# BTCL incidents used superuser rights for COPY ... TO PROGRAM). A superuser
# reads every table; an ordinary role reads only what it owns or was granted.
# Migrations in migrations/ are applied by hand as postgres, so every table one
# of them creates is owned by postgres - and invisible to rest_api, which
# connects as fusionpbx. On CCL that was 22 tables (order confirm, smart IVR,
# callback, branch groups, ...) found when the superuser right was removed.
#
#   fix-table-owner.sh            list what is not owned by fusionpbx
#   fix-table-owner.sh --apply    hand it over (and allow fusionpbx to create tables)
#
# Extension objects (pg_stat_statements, uuid-ossp, ...) are left alone.
set -euo pipefail
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
APPLY=0; [ "${1:-}" = "--apply" ] && APPLY=1
DB=${FUSIONPBX_DB:-fusionpbx}
psql_() { runuser -u postgres -- psql -X -q -At -d "$DB" -v ON_ERROR_STOP=1 "$@"; }
LIST="select c.relkind::text || ' ' || c.oid::regclass::text || ' (owner ' || pg_get_userbyid(c.relowner) || ')'
      from pg_class c join pg_namespace n on n.oid = c.relnamespace
      where n.nspname = 'public' and c.relkind in ('r','v','p','m')
        and pg_get_userbyid(c.relowner) <> 'fusionpbx'
        and not exists (select 1 from pg_depend d where d.objid = c.oid and d.deptype = 'e')
      order by 1"
rows=$(psql_ -c "$LIST")
if [ -z "$rows" ]; then echo "every table and view in public is owned by fusionpbx"; exit 0; fi
echo "not owned by fusionpbx (r = table, v = view, p = partitioned, m = materialized view):"
echo "$rows" | sed 's/^/  /'
[ $APPLY = 1 ] || { echo "rerun with --apply to hand them to fusionpbx"; exit 0; }
psql_ <<'SQL'
begin;
do $$ declare r record; begin
  for r in select c.oid::regclass::text as name, c.relkind from pg_class c join pg_namespace n on n.oid = c.relnamespace
           where n.nspname = 'public' and c.relkind in ('r','v','p','m') and pg_get_userbyid(c.relowner) <> 'fusionpbx'
             and not exists (select 1 from pg_depend d where d.objid = c.oid and d.deptype = 'e')
  loop
    if r.relkind = 'v' then execute format('alter view %s owner to fusionpbx', r.name);
    elsif r.relkind = 'm' then execute format('alter materialized view %s owner to fusionpbx', r.name);
    else execute format('alter table %s owner to fusionpbx', r.name); end if;
  end loop; end $$;
grant create on schema public to fusionpbx;
commit;
SQL
echo "handed over; left: $(psql_ -c "select count(*) from ($LIST) x")"
