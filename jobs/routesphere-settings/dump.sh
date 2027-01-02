#!/bin/bash
#
# Writes out the PBX settings of all domains, what the login of login.sh could read, without making that login. See README.md.
#
#   dump.sh | <config-manager>/tools/pbx-settings/from-dump.sh <folder>       or through ssh
#
# Run it as root on the server that has the database, with login.sh beside it. PGPORT names the database server when there is more than one.
# It reads only, in a few seconds, and no call records. There are PINs in what comes out, so it does not write to a terminal. Through ssh it cannot see
# one at your end: never leave out the pipe.
set -euo pipefail
[ $# = 0 ] || { sed -n '3,9s/^# \{0,1\}//p' "$0"; exit 1; }
. "$(dirname "$0")/login.sh"
[ ! -t 1 ] || die "there are PINs in what comes out: send it into from-dump.sh, or into a file that only you can read"
find_database

# One line for each table with its columns, one line for each row, and a last one, by which the reader sees that nothing is missing. All of it as it was at one moment.
# The rows come in config-manager's order. Of the dialplan only the rows that are switched on: on a large server most are not.
sql <<SQL
set client_encoding = 'UTF8';
set default_transaction_read_only = on;
set statement_timeout = '10s';
set lock_timeout = '2s';
begin isolation level repeatable read;
do \$\$ begin
    if current_setting('transaction_read_only') <> 'on' or current_setting('statement_timeout') <> '10s' then
        raise exception 'nothing was read: this connection forgets its settings. Is it pgbouncer''s? Set PGPORT to the database server''s own port';
    end if;
end \$\$;
select json_build_object('table', w.t, 'columns', json_agg(w.c order by c.ordinal_position)) from (values $(wanted)) w(t, c) $IN_THIS_VERSION group by w.t order by w.t;
select format('select json_build_object(''table'', %L, ''row'', row_to_json(r)) from (select %s from public.%I t %s) r', w.t,
        string_agg(format('t.%I::text as %I', w.c, w.c), ', ' order by c.ordinal_position), w.t,
        case w.t when 'v_dialplans' then 'where t.dialplan_enabled::text = ''true'' order by t.dialplan_order::int, t.dialplan_name, t.dialplan_uuid' else 'order by 1, 2, 3' end)
    from (values $(wanted)) w(t, c) $IN_THIS_VERSION group by w.t order by w.t
\gexec
commit;
select json_build_object('end', 'nothing is missing');
SQL
