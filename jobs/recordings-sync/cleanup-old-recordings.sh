#!/bin/bash
#
# Delete old call recordings, and the call records of the same age.
#
# Runs at midnight UTC on BOTH CCL nodes. (It used to run on .109 only: the
# recordings it deleted there came back from .105 within ten minutes.)
#
# It runs every night but has work only on the 1st of a month: then it deletes
# what is more than KEEP_DAYS days old on that day. This is the date that the
# portal and the monthly e-mail give the customer: "Recordings from before 28
# September are scheduled for removal on 1 January, please download them before".
# jobs/recording-export-status.php and cdr-export-status.php compute the same
# date. Do not go back to deleting each night whatever has passed 90 days: that
# took recordings away up to two weeks before the day the customer was told.
#
# Only <domain>/archive/... is touched. Uploaded audio (greetings,
# announcements) lies next to that folder and is never deleted.
#
#   cleanup-old-recordings.sh --dry-run            count, delete nothing
#   cleanup-old-recordings.sh --set-aside FOLDER   delete nothing, but give every
#                                                  recording it would delete a
#                                                  second name (a hard link) in FOLDER
set -uo pipefail
DIR=${CLEAN_DIR:-/var/lib/freeswitch/recordings}
LOG=${CLEAN_LOG:-/var/log/recordings-cleanup.log}
KEEP_DAYS=95          # as in recordings-sync.sh and recording-export-status.php
# shellcheck source=/dev/null
[ -r "${CLEAN_CONF:-/etc/default/recordings}" ] && . "${CLEAN_CONF:-/etc/default/recordings}"

dry=0; aside=
case "${1:-}" in
    "") ;;
    --dry-run) dry=1 ;;
    --set-aside) aside=${2:-}; [[ $aside == /* ]] || { echo "--set-aside needs a full path"; exit 2; } ;;
    *) sed -n '3,24p' "$0"; exit 2 ;;
esac
log() {
    if [ "$dry" = 1 ] || [ -n "$aside" ]; then echo "$*"; else echo "$(date '+%F %T') $*" >> "$LOG"; fi
}

if ! [[ $KEEP_DAYS =~ ^[0-9]+$ ]] || [ "$KEEP_DAYS" -lt 90 ]; then
    log "KEEP_DAYS=$KEEP_DAYS: nothing deleted. Customers are told that recordings are kept at least 90 days"
    exit 2
fi
today=${CLEAN_TODAY:-$(date +%F)}
cutoff=$(date -d "${today%-*}-01 $KEEP_DAYS days ago" +%F)
# An empty or wrong date would delete everything.
if ! [[ $cutoff =~ ^20[0-9]{2}-[0-9]{2}-[0-9]{2}$ ]] || [[ $cutoff > $(date -d "$today 90 days ago" +%F) ]]; then
    log "cannot work out the date (got '$cutoff'); nothing deleted"
    exit 2
fi

#-- recordings ------------------------------------------------------------------
cd "$DIR" || { log "no folder $DIR"; exit 1; }
shopt -s nullglob
archives=(./*/archive)
old() { [ ${#archives[@]} -eq 0 ] || find "${archives[@]}" -type f ! -newermt "$cutoff" "$@"; }

if [ -n "$aside" ]; then
    read -r n gb < <(old -printf '%s\n' | awk '{ n++; s += $1 } END { printf "%d %.1f\n", n, s / 1e9 }')
    [ "$n" -gt 0 ] || { echo "no call recordings from before $cutoff"; exit 0; }
    [ ! -e "$aside" ] || { echo "$aside exists already"; exit 1; }
    install -d -m 700 "$aside" || exit 1
    # -l fails if FOLDER is on another disk; it never copies
    old -print0 | xargs -0 cp -l --parents -t "$aside" --
    rc=$?; m=$(find "$aside" -type f -printf x | wc -c)
    if [ $rc -ne 0 ] || [ "$n" != "$m" ]; then
        rm -rf -- "$aside"            # only second names; the recordings themselves are untouched
        echo "could link only $m of $n recordings into $aside"; exit 1
    fi
    echo "$n call recordings from before $cutoff, $gb GB, are in $aside as well now (this takes no extra space)"
    exit 0
fi

action=(-delete); [ "$dry" = 1 ] && action=()
old -printf '%s %TY-%Tm-%Td\n' "${action[@]+"${action[@]}"}" \
    | awk -v verb="$([ "$dry" = 1 ] && echo "would delete" || echo deleted)" -v cutoff="$cutoff" '
        { n++; s += $1; if (first == "" || $2 < first) first = $2; if ($2 > last) last = $2 }
        END { if (n) printf "%s %d call recordings from before %s, %.1f GB, %s to %s\n", verb, n, cutoff, s / 1e9, first, last
              else print "no call recordings from before " cutoff }' \
    | while IFS= read -r line; do log "$line"; done
# Folders that have been empty for a day. (Not younger ones: FreeSWITCH makes
# today's folder a moment before it writes the first file.)
[ "$dry" = 1 ] || [ ${#archives[@]} -eq 0 ] || find "${archives[@]}" -mindepth 1 -type d -empty -mtime +0 -delete

#-- call records ------------------------------------------------------------------
# Only on the primary; the standby gets the deletion by replication.
pg() {
    local as=(); [ "$(id -u)" = 0 ] && as=(runuser -u postgres --)
    (cd / && "${as[@]+"${as[@]}"}" psql -X -d fusionpbx -Atc "$1" 2>&1)
}
case "$(pg 'select pg_is_in_recovery()')" in
    t) log "standby: the call records are deleted on the primary" ;;
    f) if [ "$dry" = 1 ]; then
           log "would delete $(pg "SELECT count(*) FROM v_xml_cdr WHERE start_stamp < '$cutoff'") call records from before $cutoff"
       else
           log "call records from before $cutoff: $(pg "DELETE FROM v_xml_cdr WHERE start_stamp < '$cutoff'" | tail -1)"
       fi ;;
    *) log "cannot ask the database whether this is the primary; call records not touched"; exit 1 ;;
esac
