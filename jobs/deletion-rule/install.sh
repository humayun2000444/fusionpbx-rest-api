#!/bin/bash
#
# Make the portal and the e-mails say what this server does with old recordings:
# delete them every night, 90 days after the call. For BTCL. See README.md.
#
#   install.sh --check       show what it would do; changes nothing
#   install.sh               do it
#   install.sh --emails-on   do it, and let the e-mails to customers out again
#   install.sh --undo DIR    back to how it was (it prints DIR)
#
# Needs the new rest_api: run deploy/sync-rest-api.sh --apply first.
set -uo pipefail
export LC_ALL=C PAGER=cat
CLEANUP=${RULE_CLEANUP:-/usr/local/bin/cleanup-old-recordings.sh}
CRON=${RULE_CRON:-/etc/cron.d /var/spool/cron/crontabs}
API=${RULE_API:-/var/www/fusionpbx/app/rest_api}
BACKUPS=${RULE_BACKUPS:-/var/backups/fusionpbx-patches}
BTCL=https://ippbx.alaapcloud.gov.bd       # portal and API of the BTCL PBX, this server

mode=install; emails=0; dir=
case "${1:-}" in
    "") ;;
    --check) mode=check; [ "${2:-}" = --emails-on ] && emails=1 ;;
    --emails-on) emails=1; [ "${2:-}" = --check ] && mode=check ;;
    --undo) mode=undo; dir=${2:-} ;;
    *) sed -n '3,12p' "$0"; exit 2 ;;
esac
die() { echo "$*"; echo "Nothing was changed."; exit 1; }

if [ -n "${RULE_PSQL:-}" ]; then         # tests bring their own database
    pg() { $RULE_PSQL -X -qAt -v ON_ERROR_STOP=1 "$@"; }
    php_job() { php "$API/jobs/$1"; }
else
    [ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
    pg() { (cd / && runuser -u postgres -- psql -X -qAt -v ON_ERROR_STOP=1 -d fusionpbx "$@"); }
    php_job() { (cd / && runuser -u www-data -- php "$API/jobs/$1"); }
fi
recount() {        # the numbers the portal shows are counted once a night; count them now
    php_job recording-export-status.php > /dev/null || echo "counting failed; it runs again tonight"
    echo "portal:   $(pg -c "select coalesce(sum(pending_count), 0) || ' recordings of ' || count(*) filter (where pending_count > 0) || ' customers not downloaded yet, gone by ' || coalesce(max(purge_date)::text, '-') from v_recording_export_status s join v_domains d using (domain_uuid)" </dev/null)"
}

if [ $mode = undo ]; then
    [ -s "$dir/undo.sql" ] || die "no undo.sql in '$dir'"
    pg -f - < "$dir/undo.sql" || die "failed"
    echo "back to how it was"; recount; exit 0
fi

setting() { pg -c "select $2 from v_default_settings where default_setting_category = 'recordings' and default_setting_subcategory = '$1' order by default_setting_enabled desc limit 1" </dev/null; }
# CCL is another organisation: its customers must not read this text, and its
# e-mails must not go through BTCL.
portal=$(setting portal_url default_setting_value) || die "the database does not answer"
[[ $portal == "$BTCL"* ]] || die "This is for BTCL only; the portal of this server is '$portal'."

#-- what does the cleanup on this server really do? ----------------------------
[ -f "$API/lib/retention_rule.php" ] || die "First bring rest_api up to date: deploy/sync-rest-api.sh <folder> --apply"
grep -q -- '--set-aside' "$CLEANUP" 2>/dev/null \
    && die "This server deletes on the 1st of the month ($CLEANUP). The portal says so without any setting."
grep -q -- '-mtime +90 ' "$CLEANUP" 2>/dev/null && grep -q "INTERVAL '90 days'" "$CLEANUP" \
    || die "$CLEANUP does not delete after 90 days, as far as this script can tell. Look at it first."
# shellcheck disable=SC2086
grep -rqE "^[0-9]+ [0-9]+ \* \* \* (root )?$CLEANUP" $CRON 2>/dev/null || die "$CLEANUP does not run every night"
echo "cleanup:  every night, after 90 days ($CLEANUP)"

#-- the settings ----------------------------------------------------------------
rule=$(setting deletion_rule "case when default_setting_enabled then default_setting_value else '' end") || die "the database does not answer"
id=$(setting deletion_rule default_setting_uuid)
if [ "$rule" = daily ]; then echo "setting:  recordings / deletion_rule is daily already"
else echo "setting:  recordings / deletion_rule = daily (now: ${rule:-not set, which means the 1st of the month})"; fi

url=$(setting rtc_base_url default_setting_value); new=$url
if [ $emails = 1 ]; then
    # The address was https://vbs.alaapcloud.gov.bd:4000/FREESWITCHREST. That server
    # shows the certificate of another site on this port since 3 December 2026, and
    # its nginx answers 403 to this path on every port. The portal reaches the same
    # service through this server.
    new=$BTCL/FREESWITCHREST
    # "{}" with the key: 400 means the key is good and the empty mail was refused.
    code=$(pg -c "select 'header = \"system-access-key: ' || default_setting_value || '\"' from v_default_settings where default_setting_category = 'recordings' and default_setting_subcategory = 'system_access_key' and default_setting_enabled limit 1" </dev/null \
        | curl -s -m 15 -o /dev/null -w '%{http_code}' -K - -H 'Content-Type: application/json' -d '{}' "$new/api/v1/email/send")
    [ "$code" = 400 ] || die "the e-mail service at $new answers $code instead of 400, so e-mails would not go out"
    if [ "$new" = "$url" ]; then echo "e-mails:  the address is good already: $url"
    else echo "e-mails:  recordings / rtc_base_url = $new (now: $url)"; fi
fi
if [ $mode = check ]; then echo "--check:  nothing was changed"; exit 0; fi
if [ "$rule" = daily ] && [ "$new" = "$url" ]; then recount; exit 0; fi

B=$BACKUPS/$(date +%Y%m%d-%H%M%S)-deletion-rule
install -d -m 700 "$B" || die "cannot make $B"
q() { printf "'%s'" "${1//\'/\'\'}"; }
{
    echo "begin;"
    if [ "$rule" != daily ] && [ -n "$id" ]; then
        echo "update v_default_settings set default_setting_value = 'daily', default_setting_enabled = true where default_setting_uuid = '$id';"
        pg -c "select format('update v_default_settings set default_setting_value = %L, default_setting_enabled = %L where default_setting_uuid = %L;', default_setting_value, default_setting_enabled, default_setting_uuid) from v_default_settings where default_setting_uuid = '$id'" </dev/null >> "$B/undo.sql"
    elif [ "$rule" != daily ]; then
        id=$(cat /proc/sys/kernel/random/uuid)
        echo "insert into v_default_settings (default_setting_uuid, default_setting_category, default_setting_subcategory, default_setting_name, default_setting_value, default_setting_enabled, default_setting_description, insert_date)
              values ('$id', 'recordings', 'deletion_rule', 'text', 'daily', true, 'What the cleanup on this server does with old recordings, for the portal and the e-mails: daily = every night after 90 days, monthly = on the 1st.', now());"
        echo "delete from v_default_settings where default_setting_uuid = '$id';" >> "$B/undo.sql"
    fi
    if [ "$new" != "$url" ]; then
        echo "update v_default_settings set default_setting_value = $(q "$new") where default_setting_category = 'recordings' and default_setting_subcategory = 'rtc_base_url' and default_setting_value = $(q "$url");"
        echo "update v_default_settings set default_setting_value = $(q "$url") where default_setting_category = 'recordings' and default_setting_subcategory = 'rtc_base_url' and default_setting_value = $(q "$new");" >> "$B/undo.sql"
    fi
    echo "commit;"
} > "$B/do.sql"
pg -f - < "$B/do.sql" || die "the database refused it"
echo "done"; recount
echo "undo:     sudo bash $(realpath "$0") --undo $B"
