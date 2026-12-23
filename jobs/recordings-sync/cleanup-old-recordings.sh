#!/bin/bash
#
# Delete call recordings older than KEEP_DAYS days, and the call records of the
# same age.
#
# Runs at midnight UTC on BOTH CCL nodes. It used to run on .109 only: the
# recordings it deleted there came back from .105 within ten minutes, every day.
#
# Only <domain>/archive/... is touched. Uploaded audio (greetings,
# announcements) lies next to that folder and is never deleted.
#
#   cleanup-old-recordings.sh --dry-run   count, delete nothing
set -uo pipefail
cd /
DIR=${CLEAN_DIR:-/var/lib/freeswitch/recordings}
LOG=${CLEAN_LOG:-/var/log/recordings-cleanup.log}
KEEP_DAYS=90          # the same number as in recordings-sync.sh
# shellcheck source=/dev/null
[ -r "${CLEAN_CONF:-/etc/default/recordings}" ] && . "${CLEAN_CONF:-/etc/default/recordings}"

dry=0
[ "${1:-}" = "--dry-run" ] && dry=1
log() {
    if [ "$dry" = 1 ]; then echo "$*"; else echo "$(date '+%F %T') $*" >> "$LOG"; fi
}

if ! [[ $KEEP_DAYS =~ ^[0-9]+$ ]] || [ "$KEEP_DAYS" -lt 90 ]; then
    log "KEEP_DAYS=$KEEP_DAYS: nothing deleted. Customers are told that recordings are kept at least 90 days"
    exit 2
fi

#-- recordings ------------------------------------------------------------------
shopt -s nullglob
archives=("$DIR"/*/archive)
if [ ${#archives[@]} -eq 0 ]; then
    log "no archive folders in $DIR"
else
    action=(-delete); [ "$dry" = 1 ] && action=()
    find "${archives[@]}" -type f -mtime +"$KEEP_DAYS" -printf '%s %TY-%Tm-%Td\n' "${action[@]+"${action[@]}"}" \
        | awk -v verb="$([ "$dry" = 1 ] && echo "would delete" || echo deleted)" '
            { n++; s += $1; if (first == "" || $2 < first) first = $2; if ($2 > last) last = $2 }
            END { if (n) printf "%s %d call recordings, %.1f GB, from %s to %s\n", verb, n, s / 1e9, first, last
                  else print verb " no call recordings" }' \
        | while IFS= read -r line; do log "$line"; done
    # Folders that have been empty for a day. (Not younger ones: FreeSWITCH makes
    # today's folder a moment before it writes the first file.)
    [ "$dry" = 1 ] || find "${archives[@]}" -mindepth 1 -type d -empty -mtime +0 -delete
fi

#-- call records ------------------------------------------------------------------
# Only on the primary; the standby gets the deletion by replication.
pg() {
    local as=(); [ "$(id -u)" = 0 ] && as=(runuser -u postgres --)
    "${as[@]+"${as[@]}"}" psql -X -d fusionpbx -Atc "$1" 2>&1
}
case "$(pg 'select pg_is_in_recovery()')" in
    t) log "standby: the call records are deleted on the primary" ;;
    f) if [ "$dry" = 1 ]; then
           log "would delete $(pg "SELECT count(*) FROM v_xml_cdr WHERE start_stamp < NOW() - INTERVAL '$KEEP_DAYS days'") call records"
       else
           log "call records: $(pg "DELETE FROM v_xml_cdr WHERE start_stamp < NOW() - INTERVAL '$KEEP_DAYS days'" | tail -1)"
       fi ;;
    *) log "cannot ask the database whether this is the primary; call records not touched"; exit 1 ;;
esac
