#!/bin/bash
#
# Bring back call records that the nightly cleanup deleted before the date the
# customers were told. For CCL, once. See README.md.
#
#   restore.sh              show what is missing; changes nothing
#   restore.sh --apply      put it back
#   restore.sh --undo DIR   take out again what "--apply" put back (it prints DIR)
#
# DUMP=/path/to/dump restore.sh ...    another dump than the one of 18 December
#
# "Missing" is: in the dump, older than the oldest call record that is left, and
# not so old that the cleanup takes it again. The cleanup deletes from the old
# end, so what a customer deleted by hand on a day that is still there stays
# deleted. Nothing that exists is changed.
set -uo pipefail
export LC_ALL=C PAGER=cat
NAME=fusionpbx_pgsql_2026-12-18.sql
CLEANUP=${RESTORE_CLEANUP:-/usr/local/bin/cleanup-old-recordings.sh}
API=${RESTORE_API:-/var/www/fusionpbx/app/rest_api}
BACKUPS=${RESTORE_BACKUPS:-/var/backups/fusionpbx-patches}

mode=plan; dir=
case "${1:-}" in
    "") ;;
    --apply) mode=apply ;;
    --undo) mode=undo; dir=${2:-} ;;
    *) sed -n '3,17p' "$0"; exit 2 ;;
esac
die() { echo "$*"; echo "Nothing was changed."; exit 1; }

if [ -n "${RESTORE_PSQL:-}" ]; then      # tests bring their own database
    pg() { $RESTORE_PSQL -X -qAt -v ON_ERROR_STOP=1 "$@"; }
else
    [ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
    pg() { (cd / && runuser -u postgres -- psql -X -qAt -v ON_ERROR_STOP=1 -d fusionpbx "$@"); }
fi

#-- the right server, and no cleanup that would undo it tonight ----------------
case "$(pg -c 'select pg_is_in_recovery()' </dev/null 2>/dev/null)" in
    f) ;;
    t) die "This is the standby. Run it on the primary; the records come here by replication." ;;
    *) die "The database does not answer." ;;
esac
count() { pg -c "select count(*) from public.v_xml_cdr" </dev/null; }

if [ $mode = undo ]; then
    [ -s "$dir/uuids" ] || die "no list of restored call records in '$dir'"
    before=$(count)
    { echo "begin; create temp table u (id uuid) on commit drop; copy u from stdin;"
      cat "$dir/uuids"; printf '%s\n' '\.'
      echo "delete from public.v_xml_cdr c using u where c.xml_cdr_uuid = u.id; commit;"; } | pg || die "failed"
    echo "taken out again: $((before - $(count))) call records"
    exit 0
fi

# Only look into the script. The old one knows no options: calling it deletes.
grep -q -- '--set-aside' "$CLEANUP" 2>/dev/null \
    || die "Install jobs/recordings-sync first: the cleanup on this server would delete these call records again tonight."
from=$("$CLEANUP" --dry-run | sed -n 's/.*from before \([0-9]\{4\}-[0-9][0-9]-[0-9][0-9]\).*/\1/p' | head -1)
[ -n "$from" ] || die "cannot tell from which date on the cleanup keeps call records"

DUMP=${DUMP:-}
for f in "/var/backups/$NAME" "/var/backups/fusionpbx/postgresql/$NAME"; do
    [ -z "$DUMP" ] && [ -s "$f" ] && DUMP=$f
done
[ -n "$DUMP" ] && [ -s "$DUMP" ] || die "the dump $NAME is not in /var/backups any more"
pg_restore -l "$DUMP" 2>/dev/null | grep -q 'TABLE DATA public v_xml_cdr ' || die "$DUMP has no call records, or cannot be read"

#-- compare, and put back -------------------------------------------------------
W=$(mktemp -d) || exit 1; trap 'rm -rf "$W"' EXIT
from_dump() {      # the call records of the dump, for a temporary table
    pg_restore -a -t v_xml_cdr -f - "$DUMP" | awk '
        !on && /^COPY public\.v_xml_cdr \(/ { sub(/^COPY public\.v_xml_cdr /, "COPY pg_temp.dump "); on = 1 }
        on == 1 { print }
        on == 1 && $0 == "\\." { on = 2 }
        END { exit on != 2 }'
}
{
    echo "begin; set local statement_timeout = '2min';"
    echo "create temp table dump (like public.v_xml_cdr) on commit drop;"
    from_dump || echo "the dump ends too early"      # not SQL: stops psql, and with it the transaction
    cat <<SQL
create temp table back on commit drop as
select d.* from pg_temp.dump d
 where d.start_stamp < (select min(start_stamp) from public.v_xml_cdr)
   and d.start_stamp >= date '$from'
   and d.domain_uuid in (select domain_uuid from public.v_domains)
   and not exists (select 1 from public.v_xml_cdr c where c.xml_cdr_uuid = d.xml_cdr_uuid);
SQL
    [ $mode = apply ] && echo "insert into public.v_xml_cdr select * from pg_temp.back;"
    cat <<'SQL'
select 'uuid ' || xml_cdr_uuid from pg_temp.back;
select 'file ' || record_path || '/' || record_name from pg_temp.back where record_name <> '' and record_path <> '';
select 'day ' || start_stamp::date || '  ' || count(*) || ' call records, ' || count(nullif(record_name, '')) || ' with a recording'
  from pg_temp.back group by start_stamp::date order by start_stamp::date;
select 'domain ' || coalesce(d.domain_name, '?') || '  ' || count(*) || ' call records, ' || count(nullif(record_name, '')) || ' with a recording'
  from pg_temp.back b left join public.v_domains d using (domain_uuid) group by d.domain_name order by count(*) desc;
SQL
    [ $mode = apply ] && echo "commit;" || echo "rollback;"
} | pg > "$W/out" 2> "$W/err" || die "$(head -3 "$W/err")"

sed -n 's/^uuid //p' "$W/out" > "$W/uuids"; sed -n 's/^file //p' "$W/out" > "$W/files"
n=$(wc -l < "$W/uuids"); r=$(wc -l < "$W/files")
[ "$n" -gt 0 ] || { echo "nothing is missing (the cleanup keeps call records from $from on)"; exit 0; }
gone=0; while IFS= read -r f; do [ -s "$f" ] || gone=$((gone + 1)); done < "$W/files"
sed -n 's/^day /  /p; s/^domain /  /p' "$W/out"
echo "audio files on this server: $((r - gone)) of $r"
[ $gone = 0 ] || echo "the others come from the other node within ten minutes, if it still has them"
if [ $mode = plan ]; then
    echo "$n call records are missing. Nothing was changed; put them back with --apply"
    exit 0
fi
B=$BACKUPS/$(date +%Y%m%d-%H%M%S)-call-record-restore
install -d -m 700 "$B" && cp "$W/uuids" "$B/uuids"
echo "put back: $n call records, $r with a recording"

# the numbers in the portal and in the e-mail are counted once a night: count again now
for job in recording-export-status cdr-export-status; do
    if [ -n "${RESTORE_PSQL:-}" ]; then continue; fi
    (cd / && runuser -u www-data -- php "$API/jobs/$job.php" > "$W/job" 2>&1) || echo "$job.php failed; it runs again tonight"
done
echo "undo:     sudo bash $(realpath "$0") --undo $B"
