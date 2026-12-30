#!/bin/bash
# Test of the two deletion rules: the nightly counts, what the portal gets, the
# e-mails, and install.sh. With a private PostgreSQL and a make-believe gateway
# in /tmp, and invented calls. Not as root. Needs PHP with pdo_pgsql and curl,
# and the PostgreSQL server programs (initdb).
set -u; export LC_ALL=C.UTF-8 TZ=Asia/Dhaka
HERE=$(cd "$(dirname "$0")" && pwd); REPO=$(cd "$HERE/../.." && pwd)
BIN=$(ls -d /usr/lib/postgresql/*/bin | sort -V | tail -1)
T=$(mktemp -d /tmp/rule-test.XXXXXX); gw=
trap '[ -n "$gw" ] && kill $gw 2> /dev/null; "$BIN/pg_ctl" -D "$T/db" -m immediate stop > /dev/null 2>&1; rm -rf "$T"' EXIT
fail=0; n=0
ok() { n=$((n + 1)); if [ "$2" = "$3" ]; then echo "PASS  $1"; else echo "FAIL  $1: got '$2', want '$3'"; fail=1; fi; }
has() { ok "$1" "$(grep -cF -- "$2" "$3" | sed 's/^[1-9][0-9]*$/yes/; s/^0$/no/')" "${4:-yes}"; }

"$BIN/initdb" -D "$T/db" -A trust -E UTF8 --no-sync > /dev/null 2>&1
"$BIN/pg_ctl" -D "$T/db" -o "-c listen_addresses='' -k $T -c fsync=off -c timezone=Asia/Dhaka" -l "$T/log" -w start > /dev/null || { cat "$T/log"; exit 1; }
sql() { psql -h "$T" -d postgres -X -qAt -v ON_ERROR_STOP=1 "$@" 2>> "$T/sql.err"; }

#-- a small FusionPBX -----------------------------------------------------------
W=$T/fusionpbx; API=$W/app/rest_api; mkdir -p "$W/resources" "$API"
cp -r "$REPO/actions" "$REPO/jobs" "$REPO/lib" "$API/"
cat > "$W/resources/require.php" <<'PHP'
<?php
class database {
    private $db;
    function __construct() { $this->db = new PDO('pgsql:host=' . getenv('TEST_DB') . ';dbname=postgres'); }
    private function run($sql, $p) { $s = $this->db->prepare($sql); $s->execute($p ?: null); return $s; }
    function select($sql, $p = null, $type = 'all') { $s = $this->run($sql, $p); return $type === 'row' ? $s->fetch(PDO::FETCH_ASSOC) : $s->fetchAll(PDO::FETCH_ASSOC); }
    function execute($sql, $p = null) { return $this->run($sql, $p)->rowCount(); }
}
PHP
cat > "$T/gateway.php" <<'PHP'
<?php
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH); $in = file_get_contents('php://input'); $d = getenv('GW');
if (str_ends_with($p, '/api/v1/email/send')) {
    if (($_SERVER['HTTP_SYSTEM_ACCESS_KEY'] ?? '') !== 'testkey') { http_response_code(403); exit; }
    $m = json_decode($in, true);
    if (empty($m['to'])) { http_response_code(400); exit; }
    file_put_contents("$d/" . $m['to'] . '.subject', $m['subject']); file_put_contents("$d/" . $m['to'] . '.html', $m['body']);
}
if (str_ends_with($p, '/partner/domain-partner-map')) {
    foreach (array('a', 'b', 'c', 'd') as $x) { $r["pbx-$x.example"] = array('email' => "$x@example.com"); }
    echo json_encode($r); exit;
}
echo '[]';
PHP
sql <<'SQL'
create table v_domains (domain_uuid uuid primary key, domain_name text);
insert into v_domains select md5(x)::uuid, 'pbx-' || x || '.example' from unnest(array['a', 'b', 'c', 'd']) x;
create table v_default_settings (default_setting_uuid uuid primary key, default_setting_category text, default_setting_subcategory text,
  default_setting_name text, default_setting_value text, default_setting_order numeric, default_setting_enabled boolean, default_setting_description text, insert_date timestamptz);
create table v_xml_cdr (xml_cdr_uuid uuid primary key default gen_random_uuid(), domain_uuid uuid, caller_id_name text, caller_id_number text, caller_destination text,
  destination_number text, record_name text, record_path text, record_transcription text, duration numeric, start_stamp timestamptz, direction text, extension_uuid uuid);
SQL
for m in 20260918-export-pipeline 20260920-export-status 20260920-notify 20260923-cdr-retention; do sql -f "$REPO/migrations/$m.sql" > /dev/null; done
# It is 18 December 2026. a: one recorded call at noon every day; b: only new ones; c: three;
# d: like a, but everything is downloaded. And calls without a recording.
export RETENTION_TODAY=2026-12-18 TEST_DB=$T PGUSER; PGUSER=$(id -un)
sql <<'SQL'
insert into v_xml_cdr (domain_uuid, record_name, record_path, duration, start_stamp, exported_at)
select md5(x)::uuid, 'r.wav', '/r', 60, d + interval '12 hours', case when x = 'd' then now() end
from generate_series(timestamptz '2026-08-01', '2026-12-17', '1 day') d, unnest(array['a', 'b', 'c', 'd']) x
where x in ('a', 'd') or (x = 'b' and d >= '2026-12-01') or (x = 'c' and d >= '2026-12-15');
insert into v_xml_cdr (domain_uuid, duration, start_stamp) select md5('a')::uuid, 5, d + interval '13 hours' from generate_series(timestamptz '2026-08-01', '2026-12-17', '1 day') d;
SQL
port=$((20000 + RANDOM % 20000)); mkdir "$T/gw"
GW=$T/gw php -S 127.0.0.1:$port "$T/gateway.php" > /dev/null 2>&1 & gw=$!
for _ in $(seq 50); do (exec 3<> /dev/tcp/127.0.0.1/$port) 2> /dev/null && break; sleep 0.1; done
rule() { sql -c "delete from v_default_settings where default_setting_subcategory = 'deletion_rule'"; [ -z "$1" ] || sql -c "insert into v_default_settings values (gen_random_uuid(), 'recordings', 'deletion_rule', 'text', '$1', null, ${2:-true})"; }
count() { php "$API/jobs/recording-export-status.php" > "$T/job1" 2>&1; php "$API/jobs/cdr-export-status.php" > "$T/job2" 2>&1; }
row() { sql -F ' ' -c "select retention_days, purge_date, cutoff_date, at_risk_count, pending_count, total_count, coalesce(pending_oldest::text, '-') from v_recording_export_status where domain_uuid = md5('$1')::uuid"; }
mails() { rm -f "$T"/gw/*; sql -c "truncate v_recording_notice_log"; RTC_BASE_URL=http://127.0.0.1:$port/X PORTAL_URL=https://portal.example SYSTEM_ACCESS_KEY=testkey php "$API/jobs/recording-retention-notify.php" "$@" > "$T/mail.out" 2>&1; }
profile() { php -r 'require $argv[1] . "/../../resources/require.php"; require $argv[1] . "/actions/recording-export-profile.php"; echo json_encode(do_action((object) array("domain_uuid" => $argv[2])));' "$API" "$(sql -c "select md5('$1')::uuid")" > "$T/profile"; }

echo "--- monthly (CCL): the 1st, 95 days"
rule ""; sql -c "delete from v_xml_cdr where start_stamp < '2026-08-28'"; count      # as after the cleanup of 1 December
ok "counts for 1 January" "$(row a)" "95 2027-01-01 2026-09-28 31 31 112 2026-08-28"
ok "call records: the same dates" "$(sql -F ' ' -c "select retention_days, purge_date, cutoff_date, at_risk_count, total_count from v_cdr_export_status where domain_uuid = md5('a')::uuid")" "95 2027-01-01 2026-09-28 62 224"
profile a; has "portal: the rule" '"rule":"monthly"' "$T/profile"
mails; ok "e-mails: everybody with 10 or more" "$(ls "$T/gw" | grep -c subject)" 3
ok "subject" "$(cat "$T/gw/a@example.com.subject")" "31 call recordings to download before 1 January 2027"
has "names the date" 'are scheduled for removal on <strong>1 January 2027</strong>' "$T/gw/a@example.com.html"
has "offers more time" 'Questions, or need more time? Just reply' "$T/gw/a@example.com.html"

echo "--- daily (BTCL): every night, 90 days"
rule daily; sql -c "delete from v_xml_cdr where start_stamp < timestamptz '2026-12-18' - interval '90 days'"; count
ok "counts for the next 31 days" "$(row a)" "90 2027-01-18 2026-10-20 31 31 90 2026-09-19"
ok "all downloaded: at risk, not pending" "$(row d)" "90 2027-01-18 2026-10-20 31 0 90 -"
ok "nothing old" "$(row b)" "90 2027-01-18 2026-10-20 0 0 17 -"
ok "call records: the same dates" "$(sql -F ' ' -c "select retention_days, purge_date, cutoff_date, at_risk_count, total_count from v_cdr_export_status where domain_uuid = md5('a')::uuid")" "90 2027-01-18 2026-10-20 62 180"
ok "31 nights of the real cleanup delete just that" "$(sql -c "select count(*) from v_xml_cdr where domain_uuid = md5('a')::uuid and record_name <> '' and start_stamp < timestamptz '2027-01-18 00:00:01' - interval '90 days'")" 31
profile a; has "portal: the rule" '"rule":"daily"' "$T/profile"; has "portal: 90 days" '"days":90,"keepDays":90,"purgeDate":"2027-01-18","cutoffDate":"2026-10-20"' "$T/profile"
mails; ok "e-mails: the same day of the month, the same customers" "$(ls "$T/gw" | grep -c subject)" 3
f=$T/gw/a@example.com
ok "subject" "$(cat "$f.subject")" "31 call recordings will be deleted in the next 31 days"
has "the rule" 'Every recording is deleted <strong>90 days</strong> after the call.' "$f.html"
has "until when" 'In the next <strong>31 days</strong> that will be the recordings made before <strong>20 October 2026</strong>.' "$f.html"
has "the alert" 'They will be deleted in the next <strong>31 days</strong>, the oldest first.' "$f.html"
has "does not name the 1st" '1 January' "$f.html" no; has "does not offer more time" 'more time' "$f.html" no; has "no token left" '{{' "$f.html" no
has "nothing old: says so" 'Nothing is due in the next 31 days.' "$T/gw/b@example.com.html"
has "all downloaded: no alert" 'Action needed' "$T/gw/d@example.com.html" no
ok "remembered under the 1st" "$(sql -F ' ' -c "select purge_date, milestone, count(*) from v_recording_notice_log group by 1, 2")" "2027-01-01 14 3"
RTC_BASE_URL=http://127.0.0.1:$port/X PORTAL_URL=https://portal.example SYSTEM_ACCESS_KEY=testkey php "$API/jobs/recording-retention-notify.php" > "$T/mail.out" 2>&1; has "a second run sends nothing" 'sent=0 already-sent=3' "$T/mail.out"
mails --dry-run --show-body; has "plain text" 'Every recording is deleted 90 days after the call. In the next 31 days' "$T/mail.out"; has "plain text: does not offer to hold them" 'will hold them' "$T/mail.out" no
RETENTION_TODAY=2026-12-20 mails; ok "20 December: no e-mail" "$(ls "$T/gw" | wc -l)" 0
export RETENTION_TODAY=2026-12-29; count; mails; ok "29 December: only who has something to download" "$(cd "$T/gw" && ls ./*.subject)" "./a@example.com.subject"
ok "subject" "$(cat "$f.subject")" "Action needed: 42 call recordings will be deleted in the next 31 days"
sql -c "delete from v_xml_cdr where start_stamp < timestamptz '2026-12-29' - interval '90 days'"; count; ok "after the cleanup of that night" "$(row a | cut -d' ' -f4,7)" "31 2026-09-30"
export RETENTION_TODAY=2026-12-18

echo "--- purge-cdr.php does not look ahead"
unset RETENTION_TODAY; sql -c "insert into v_xml_cdr (domain_uuid, duration, start_stamp, exported_at) select md5('b')::uuid, 1, now() - i * interval '1 day', now() from unnest(array[70, 80, 89, 91, 100]) i"
count; php "$API/jobs/purge-cdr.php" > "$T/purge" 2>&1; has "daily: from 90 days on" "cutoff $(date -d '90 days ago' +%F) " "$T/purge"
rule ""; count; php "$API/jobs/purge-cdr.php" > "$T/purge" 2>&1; has "monthly: from 95 days on" "cutoff $(date -d '95 days ago' +%F) " "$T/purge"
export RETENTION_TODAY=2026-12-18

echo "--- install.sh"
mkdir "$T/cron" "$T/bin"; C=$T/cleanup.sh
printf '%s\n' '#!/bin/bash' 'find /x/*/archive -type f -mtime +90 -delete 2>/dev/null' "psql -c \"DELETE FROM v_xml_cdr WHERE start_stamp < NOW() - INTERVAL '90 days'\"" > "$C"; cp "$C" "$T/btcl.sh"
echo "0 0 * * * root $C" > "$T/cron/cleanup-recordings"
cat > "$T/bin/curl" <<'SH'
#!/bin/bash
cat > "$CURL_IN"; echo "$*" > "$CURL_IN.args"; grep -q 'system-access-key: testkey' "$CURL_IN" && printf 400 || printf 403
SH
chmod 755 "$T/bin/curl"
inst() { PATH=$T/bin:$PATH CURL_IN=$T/curl.in RULE_PSQL="psql -h $T -d postgres" RULE_CLEANUP=$C RULE_CRON=$T/cron RULE_API=${A:-$API} RULE_BACKUPS=$T/backups bash "$HERE/install.sh" "$@" > "$T/inst" 2>&1; }
settings() { sql -c "select md5(coalesce(string_agg(s::text, '|' order by default_setting_uuid), '')) from v_default_settings s"; }
undo() { sed -n 's/^undo:.* --undo //p' "$T/inst"; }
sql -c "insert into v_default_settings (default_setting_uuid, default_setting_category, default_setting_subcategory, default_setting_name, default_setting_value, default_setting_enabled) values (gen_random_uuid(), 'recordings', 'rtc_base_url', 'text', 'https://gw.example:4000/X', true), (gen_random_uuid(), 'recordings', 'portal_url', 'text', 'https://selfcare.example', true), (gen_random_uuid(), 'recordings', 'system_access_key', 'text', 'testkey', true)"
rule ""; count; s=$(settings)
inst --emails-on; ok "another organisation's server: exit 1, nothing changed" "$?$(grep -c 'for BTCL only' "$T/inst")$(settings)" "11$s"
sql -c "update v_default_settings set default_setting_value = 'https://ippbx.alaapcloud.gov.bd:5174' where default_setting_subcategory = 'portal_url'"; s=$(settings)
A=$T/none inst; ok "rest_api is not up to date: exit 1" $? 1
echo "# --set-aside" >> "$C"; inst; ok "a server that deletes on the 1st: exit 1" "$?$(grep -c 'deletes on the 1st' "$T/inst")" 11
sed 's/90/120/' "$T/btcl.sh" > "$C"; inst; ok "a cleanup after 120 days: exit 1" $? 1
cp "$T/btcl.sh" "$C"; echo "0 0 1 * * root $C" > "$T/cron/cleanup-recordings"; inst; ok "a cleanup that does not run every night: exit 1" $? 1
echo "0 0 * * * root $C" > "$T/cron/cleanup-recordings"; inst --check; ok "--check: exit 0" $? 0
inst --chekc; ok "a typing error: exit 2" $? 2
ok "nothing was changed by all that" "$(settings)" "$s"
inst; ok "install: exit 0" $? 0; u=$(undo)
ok "the setting" "$(sql -F ' ' -c "select default_setting_name, default_setting_value, default_setting_enabled from v_default_settings where default_setting_subcategory = 'deletion_rule'")" "text daily t"
ok "counted again at once" "$(row a | cut -d' ' -f1,2)" "90 2027-01-18"
ok "e-mail address untouched" "$(sql -c "select default_setting_value from v_default_settings where default_setting_subcategory = 'rtc_base_url'")" "https://gw.example:4000/X"
s2=$(settings); inst; ok "a second time: daily already, nothing changed" "$?$(grep -c 'is daily already' "$T/inst")$(settings)" "01$s2"
inst --emails-on; ok "--emails-on: exit 0" $? 0
ok "the PBX's own address" "$(sql -c "select default_setting_value from v_default_settings where default_setting_subcategory = 'rtc_base_url'")" "https://ippbx.alaapcloud.gov.bd/FREESWITCHREST"
has "it was tried first, without an e-mail" '-d {} https://ippbx.alaapcloud.gov.bd/FREESWITCHREST/api/v1/email/send' "$T/curl.in.args"
has "the key is not in the command line" testkey "$T/curl.in.args" no; has "nor in the output" testkey "$T/inst" no
inst --undo "$(undo)"; ok "undo of that: the old address" "$?$(settings)" "0$s2"
inst --undo "$u"; ok "undo of the rule: as at the start" "$?$(settings)" "0$s"; ok "counted again" "$(row a | cut -d' ' -f1,2)" "95 2027-01-01"
sql -c "update v_default_settings set default_setting_value = 'old key' where default_setting_subcategory = 'system_access_key'"; s=$(settings)
inst --emails-on; ok "the service refuses the key: exit 1, nothing changed" "$?$(grep -c 'answers 403 instead of 400' "$T/inst")$(settings)" "11$s"
rule monthly false; s=$(settings); inst; ok "setting there but switched off: now daily" "$?$(sql -F ' ' -c "select default_setting_value, default_setting_enabled from v_default_settings where default_setting_subcategory = 'deletion_rule'")" "0daily t"
inst --undo "$(undo)"; ok "undo: switched off again" "$(settings)" "$s"
ok "no error from the database" "$(grep -v '^psql:.*NOTICE' "$T/sql.err" | head -3)" ""
echo; [ $fail = 0 ] && echo "all $n passed" || { echo "SOME FAILED"; exit 1; }
