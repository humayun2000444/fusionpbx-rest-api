#!/bin/bash
# Test of restore.sh with a private PostgreSQL in /tmp and invented call records.
# Not as root. Needs the PostgreSQL server programs (initdb).
set -u; export LC_ALL=C.UTF-8 TZ=UTC
HERE=$(cd "$(dirname "$0")" && pwd)
BIN=$(ls -d /usr/lib/postgresql/*/bin | sort -V | tail -1)
T=$(mktemp -d /tmp/restore-test.XXXXXX)
trap '"$BIN/pg_ctl" -D "$T/db" -m immediate stop > /dev/null 2>&1; rm -rf "$T"' EXIT
fail=0; n=0
ok() { n=$((n + 1)); if [ "$2" = "$3" ]; then echo "PASS  $1"; else echo "FAIL  $1: got '$2', want '$3'"; fail=1; fi; }
"$BIN/initdb" -D "$T/db" -A trust -E UTF8 --no-sync > /dev/null 2>&1
"$BIN/pg_ctl" -D "$T/db" -o "-c listen_addresses='' -k $T -c fsync=off" -l "$T/log" -w start > /dev/null || { cat "$T/log"; exit 1; }
sql() { psql -h "$T" -d postgres -X -qAt -v ON_ERROR_STOP=1 "$@"; }
dump() { pg_dump -h "$T" -Fc -f "$1" postgres; }

sql <<SQL
create table v_domains (domain_uuid uuid primary key, domain_name text);
insert into v_domains select md5('d' || i)::uuid, 'pbx' || i || '.example' from generate_series(1, 3) i;
create table v_xml_cdr (xml_cdr_uuid uuid primary key, domain_uuid uuid, caller_id_name text, start_stamp timestamptz, leg char(1),
  duration numeric, missed_call boolean, record_path text, record_name text, call_flow jsonb, exported_at timestamptz);
-- 19 to 30 September, 4 calls a day: two customers, and one who leaves; every second call is recorded
insert into v_xml_cdr
select md5(d || '-' || i)::uuid, md5('d' || (case when i = 4 then 3 when i = 3 then 2 else 1 end))::uuid,
  (array[E'tab\there', E'two\nlines', E'back\\\\slash \\\\. \\\\N', 'বাংলা "quoted" ''x'''])[i],
  timestamptz '2026-09-19 00:00:05+00' + d * interval '1 day' + i * interval '5 hours', 'a', d * 10.5, i = 2,
  case when i in (1, 3) then '$T/rec' end, case when i in (1, 3) then d || '-' || i || '.wav' when i = 2 then '' end,
  case when i = 1 then '{"a": [1, "\\\\."], "b": null}'::jsonb end, null
from generate_series(0, 11) d, generate_series(1, 4) i;
SQL
mkdir "$T/rec"; for d in $(seq 0 11); do echo audio > "$T/rec/$d-1.wav"; echo audio > "$T/rec/$d-3.wav"; done
dump "$T/dump"
all() { sql -c "select md5(coalesce(string_agg(c::text, '|' order by xml_cdr_uuid), '')) || ' ' || count(*) from v_xml_cdr c where $1"; }
want=$(all "start_stamp < '2026-09-24' and domain_uuid <> md5('d3')::uuid")

# what happened since: the cleanup took 19 to 23 September, a customer deleted a call of
# the 26th by hand, another customer left, new calls came in
sql <<'SQL'
delete from v_xml_cdr where start_stamp < '2026-09-24';
delete from v_xml_cdr where xml_cdr_uuid = md5('7-1')::uuid;
delete from v_xml_cdr where domain_uuid = md5('d3')::uuid; delete from v_domains where domain_uuid = md5('d3')::uuid;
insert into v_xml_cdr (xml_cdr_uuid, domain_uuid, start_stamp) select md5('new' || i)::uuid, md5('d1')::uuid, '2026-10-02' from generate_series(1, 5) i;
SQL
now=$(all true)
printf '#!/bin/bash\n# knows --set-aside\necho "would delete 9 call recordings from before $(cat %s/keep), 1.0 GB, x to y"\n' "$T" > "$T/new"
printf '#!/bin/bash\necho ran >> %s/ran\n' "$T" > "$T/old"; chmod 755 "$T/new" "$T/old"; echo 2026-08-28 > "$T/keep"
printf '#!/bin/bash\necho t\n' > "$T/standby"; chmod 755 "$T/standby"
run() { RESTORE_PSQL="${P:-psql -h $T -d postgres}" RESTORE_CLEANUP=${C:-$T/new} RESTORE_BACKUPS=$T/backups DUMP=${D:-$T/dump} bash "$HERE/restore.sh" "$@" > "$T/out" 2>&1; }

echo "--- refuses"
C=$T/old run --apply; ok "the old cleanup is installed: exit 1" $? 1
ok "and it is not started (it would delete)" "$(ls "$T/ran" 2> /dev/null)" ""
P=$T/standby run --apply; ok "on the standby: exit 1" "$?$(grep -c 'Run it on the primary' "$T/out")" 11
P=false run --apply; ok "database down: exit 1" $? 1
D=$T/nothing run --apply; ok "no dump: exit 1" $? 1
head -c $(($(stat -c %s "$T/dump") - 700)) "$T/dump" > "$T/cut"; D=$T/cut run --apply; ok "a dump that is cut short: exit 1" $? 1
sql -c "alter table v_xml_cdr add column extra text"; dump "$T/other"; sql -c "alter table v_xml_cdr drop column extra"
D=$T/other run --apply; ok "a dump with other columns: exit 1" $? 1
run --aply; ok "a typing error: exit 2" $? 2
ok "nothing was changed by all that" "$(all true)" "$now"

echo "--- plan"
run; ok "exit 0" $? 0
ok "counts: 5 days, 3 calls a day, 2 of them recorded" "$(grep -c '^15 call records are missing. Nothing was changed' "$T/out")$(grep -c '2026-09-23  3 call records, 2 with a recording' "$T/out")" 11
ok "audio" "$(grep -c 'audio files on this server: 10 of 10' "$T/out")" 1
ok "changes nothing" "$(all true)" "$now"

echo "--- apply"
rm "$T/rec/0-1.wav"; run --apply; ok "exit 0" $? 0
ok "says so" "$(grep -c '^put back: 15 call records, 10 with a recording' "$T/out")" 1
ok "names missing audio" "$(grep -c 'audio files on this server: 9 of 10' "$T/out")" 1
ok "every column as it was: tabs, line ends, backslashes, Bangla, JSON" "$(all "start_stamp < '2026-09-24'")" "$want"
ok "what was there is unchanged" "$(all "start_stamp >= '2026-09-24'")" "$now"
ok "deleted by hand: stays deleted" "$(all "xml_cdr_uuid = md5('7-1')::uuid" | cut -d' ' -f2)" 0
ok "customer who left: not brought back" "$(all "domain_uuid = md5('d3')::uuid" | cut -d' ' -f2)" 0
done=$(all true); u=$(sed -n 's/^undo:.* --undo //p' "$T/out")
run --apply; ok "a second time: nothing is missing" "$?$(grep -c '^nothing is missing' "$T/out")" 01
ok "and nothing changed" "$(all true)" "$done"

echo "--- undo"
run --undo "$u"; ok "exit 0" "$?$(grep -c '^taken out again: 15 call records' "$T/out")" 01
ok "exactly as before" "$(all true)" "$now"
run --undo "$T/nowhere"; ok "a wrong folder: exit 1" $? 1

echo "--- after 1 January the cleanup keeps less"
echo 2026-09-22 > "$T/keep"; run --apply; ok "only what the cleanup would keep" "$?$(grep -c '^put back: 6 call records' "$T/out")" 01
run --undo "$(sed -n 's/^undo:.* --undo //p' "$T/out")"
echo 2026-09-28 > "$T/keep"; run --apply; ok "nothing any more" "$?$(grep -c '^nothing is missing' "$T/out")" 01
ok "unchanged" "$(all true)" "$now"
echo; [ $fail = 0 ] && echo "all $n passed" || { echo "SOME FAILED"; exit 1; }
