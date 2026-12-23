#!/bin/bash
#
# Tests for fusionpbx-backup, with a pg_dump that fails on command. Not root, no
# database. Works in /tmp/dbbackup-test only.
#
#   bash test.sh        exits 0 when every case passes
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
[ "$(id -u)" != 0 ] || { echo "do not run this as root"; exit 2; }
fail=0; n=0
ok() { n=$((n + 1)); if [ "$2" = "$3" ]; then echo "PASS  $1"; else echo "FAIL  $1: got '$2', want '$3'"; fail=1; fi; }
rm -rf /tmp/dbbackup-test; mkdir -p /tmp/dbbackup-test/bin && cd /tmp/dbbackup-test || exit 1
printf 'database.0.host = 127.0.0.1\ndatabase.0.username = fusionpbx\ndatabase.0.password = s3cret$x"y  \n' > conf
# fails as often as ./failures says, half way through, like a cancelled dump
cat > bin/pg_dump <<'X'
#!/bin/bash
cd /tmp/dbbackup-test; echo "$PGPASSWORD" > seen-password; echo x >> calls
out=; while [ $# -gt 0 ]; do [ "$1" = -f ] && out=$2; shift; done
left=$(cat failures)
if [ "$left" -gt 0 ]; then echo $((left - 1)) > failures; echo half > "$out"
    echo "pg_dump: error: Dumping the contents of table \"v_xml_cdr_json\" failed: canceling statement due to conflict with recovery" >&2; exit 1; fi
echo "complete dump" > "$out"
X
printf '#!/bin/bash\ngrep -q complete "${@: -1}"\n' > bin/pg_restore; printf '#!/bin/sh\nexit 0\n' > bin/logger; chmod +x bin/*
run() { PATH=/tmp/dbbackup-test/bin:$PATH BACKUP_DIR=$PWD/b FUSIONPBX_CONF=$PWD/conf BACKUP_PAUSE=0 BACKUP_FILES=$PWD/files bash "${1:-$HERE/fusionpbx-backup}" > out 2>&1; }
today=b/postgresql/fusionpbx_pgsql_$(date +%F).sql
reset() { rm -rf /tmp/dbbackup-test/b; mkdir -p b/postgresql files; echo "$1" > failures; : > calls
    for d in 1 2 3 9 10; do f=b/postgresql/fusionpbx_pgsql_$(date -d "-$d days" +%F).sql; echo "complete dump" > "$f"; touch -d "-$d days" "$f"; done
    : > "b/postgresql/fusionpbx_pgsql_$(date -d '-4 days' +%F).sql"; echo page > files/index.php; }

reset 0; run; ok "exit 0" $? 0
ok "password from the configuration, odd characters and all" "$(cat seen-password)" 's3cret$x"y'
ok "today's dump is there" "$(cat "$today")" "complete dump"
ok "old and empty dumps are gone, 3 recent ones stay" "$(ls b/postgresql/*.sql | wc -l)" 4
ok "no .tgz unless asked" "$(ls b/*.tgz 2>/dev/null | wc -l)" 0
reset 1; run; ok "cancelled once, then fine: exit 0" $? 0
ok "tried twice" "$(wc -l < calls)" 2
ok "the complete dump, not the half one" "$(cat "$today")" "complete dump"
reset 9; run; ok "always cancelled: exit 1" $? 1
ok "tried 3 times" "$(wc -l < calls)" 3
ok "says why" "$(grep -c 'try 3 of 3 failed.*conflict with recovery' out)" 1
ok "no half dump under a good name" "$([ -e "$today" ] && echo there || echo no)$(ls b/postgresql/*.part 2>/dev/null | wc -l)" no0
ok "every older dump is kept" "$(find b/postgresql -name '*.sql' -size +0 | wc -l)" 5
sed 's/^package=.*/package=true/' "$HERE/fusionpbx-backup" > packing
reset 0; echo o > b/backup_old.tgz; touch -d '-5 days' b/backup_old.tgz; run packing; ok "with files: exit 0" $? 0
ok "the .tgz has the dump and the files" "$(tar -tzf "b/backup_$(date +%F).tgz" | grep -cE 'index.php|fusionpbx_pgsql_')" 2
ok "the old .tgz is gone" "$([ -e b/backup_old.tgz ] && echo there || echo no)" no
reset 9; run packing; ok "no dump, but the files are still packed: exit 1" "$?$(tar -tzf "b/backup_$(date +%F).tgz" | grep -c index.php)" 11
cd / && rm -rf /tmp/dbbackup-test
echo; [ $fail = 0 ] && echo "all $n passed" || echo "SOME FAILED"
exit $fail
