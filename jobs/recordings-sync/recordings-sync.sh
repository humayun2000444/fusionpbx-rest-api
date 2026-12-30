#!/bin/bash
#==============================================================================
# recordings-sync.sh - keep recordings present on BOTH PBX nodes.
#
#   Runs on BOTH nodes regardless of role, every 10 minutes
#   (recordings-sync.timer). It works out which machine it is on and pulls from
#   the other:
#
#     - files that are missing here;
#     - call recordings that are LONGER over there. FreeSWITCH writes a
#       recording during the call, so a copy taken meanwhile is cut short. The
#       next run finds the other node's file longer and copies it again.
#
#   A file is never replaced by a shorter one. Do not simplify this to
#   "rsync --update": a cut-short copy can carry the same second as the finished
#   recording, and --update then puts it in place of the complete one. (There
#   were 3 such pairs on 2026-12-23.)
#
#   "Longer wins" is for call recordings (<domain>/archive/...) only. Uploaded
#   audio is copied when it is missing and otherwise left alone: a greeting that
#   was replaced by a shorter one must not come back from the other node.
#
#   Call recordings that cleanup-old-recordings.sh deletes are left out; copying
#   them back from a node that still has them would undo it.
#
#   NEVER add --delete: after a failover the peer legitimately holds recordings
#   this node has not seen, and --delete would erase the archive on one side.
#
#   Folders that exist keep their owner and mode. Taking those over from the
#   peer left folders that only root could read.
#
#   PostgreSQL replicates the recording METADATA; only the audio needs this.
#
#   recordings-sync.sh --dry-run   show what it would copy, copy nothing
#==============================================================================
set -uo pipefail
export LC_ALL=C
A=103.95.96.105; B=103.95.96.109
DIR=${SYNC_DIR:-/var/lib/freeswitch/recordings}
SDIR=${SYNC_SOUNDS:-/usr/share/freeswitch/sounds}
LOG=${SYNC_LOG:-/var/log/recordings-sync.log}
WORK=${SYNC_WORK:-/run/recordings-sync}       # lists and errors of the last run
LOCK=${SYNC_LOCK:-/var/lock/recordings-sync.lock}
KEY=/home/telcobright/.ssh/id_recordings
SKEY=/home/telcobright/.ssh/id_sounds
OWNER=www-data        # FreeSWITCH runs as this user and must be able to write in new folders
KEEP_DAYS=95          # as in cleanup-old-recordings.sh
BWLIMIT=20m           # bytes/s: leaves room on the link for calls
# shellcheck source=/dev/null
[ -r /etc/default/recordings ] && . /etc/default/recordings

dry=0
[ "${1:-}" = "--dry-run" ] && { dry=1; WORK=$WORK.dry-run; }

log() {
    if [ "$dry" = 1 ]; then echo "$*"; else echo "$(date '+%F %T') $*" >> "$LOG"; fi
}

PEER=${SYNC_PEER:-}
if [ -z "$PEER" ]; then
    if   ip -4 addr show | grep -q "inet ${A}/"; then PEER=$B
    elif ip -4 addr show | grep -q "inet ${B}/"; then PEER=$A
    else log "not a PBX node - abort"; exit 2; fi
fi
ssh_with() {   # the ssh command for a key; tests put their own in its place
    if [ -n "${SYNC_RSH:-}" ]; then echo "$SYNC_RSH $1"; return; fi
    echo "ssh -i $1 -o StrictHostKeyChecking=no -o BatchMode=yes -o ConnectTimeout=15 -o UserKnownHostsFile=/dev/null -o LogLevel=ERROR"
}

if [ "$dry" = 0 ]; then
    exec 9>"$LOCK"
    flock -n 9 || { log "previous run still going, skipping"; exit 0; }
fi
install -d -m 700 "$WORK" || exit 1
bad=0

#-- 1. what is different over there? ------------------------------------------
# A line per file: what differs | size | time | name. Reads only names, sizes and
# times. 23 = some folders over there could not be read, 24 = a file vanished
# meanwhile: the rest of the list is still good.
rsync -rtn8 --out-format='%i|%l|%M|%n' -e "$(ssh_with "$KEY")" \
      "telcobright@${PEER}:/" "$DIR/" > "$WORK/compare" 2> "$WORK/compare.err"
rc=$?
case $rc in
    0|24) ;;
    23) log "part of $PEER could not be read ($(grep -c 'failed: ' "$WORK/compare.err") errors), first: $(grep -m1 'failed: ' "$WORK/compare.err")"; bad=1 ;;
    *)  log "FAILED rc=$rc from $PEER: $(tail -1 "$WORK/compare.err")"; exit 1 ;;
esac

#-- 2. which of those do we want? ---------------------------------------------
# the same date as in cleanup-old-recordings.sh, written the way rsync writes %M
today=${SYNC_TODAY:-$(date +%F)}
cutoff=$(date -d "${today%-*}-01 $KEEP_DAYS days ago" +%Y/%m/%d)
missing=0; longer=0; bytes=0
while IFS='|' read -r what size time name; do
    [[ $what == '>f'* && -n $name ]] || continue               # files only
    [[ ${name##*/} == .* ]] && continue                        # rsync's temporary file over there
    if [[ $name == */archive/* ]]; then
        [[ $time < $cutoff ]] && continue                      # deleted, or about to be
        if [ -e "$DIR/$name" ]; then
            mine=$(stat -c %s -- "$DIR/$name") || continue
            [ "$size" -gt "$mine" ] || continue
            longer=$((longer + 1)); bytes=$((bytes + size - mine))
        else
            missing=$((missing + 1)); bytes=$((bytes + size))
        fi
    else
        [ -e "$DIR/$name" ] && continue
        missing=$((missing + 1)); bytes=$((bytes + size))
    fi
    printf '%s\n' "$name"
done < "$WORK/compare" > "$WORK/list"

#-- 3. copy them ---------------------------------------------------------------
amount=$(numfmt --to=si --format=%.1f "$bytes")B
free() { df -h "$DIR" | awk 'NR == 2 { print $4 }'; }
if [ "$dry" = 1 ]; then
    echo "from $PEER: $missing missing file(s), $longer call recording(s) cut short here, $amount"
    echo "the list: $WORK/list"
elif [ ! -s "$WORK/list" ]; then
    log "up to date with $PEER  free=$(free)"
else
    # New folders first, made by the user FreeSWITCH runs as: after a failover it
    # records into today's folder.
    sed -n 's#/[^/]*$##p' "$WORK/list" | sort -u | while IFS= read -r d; do
        [ -d "$DIR/$d" ] || printf '%s\0' "$d"
    done > "$WORK/folders"
    if [ -s "$WORK/folders" ]; then
        as_owner=(); [ "$(id -u)" = 0 ] && as_owner=(runuser -u "$OWNER" --)
        "${as_owner[@]+"${as_owner[@]}"}" sh -c 'umask 027; cd "$1" && xargs -0 mkdir -p --' sh "$DIR" \
            < "$WORK/folders" 2> "$WORK/folders.err" \
            || { log "could not make every folder: $(head -1 "$WORK/folders.err")"; bad=1; }
    fi
    rsync -a --files-from="$WORK/list" --no-implied-dirs --bwlimit="$BWLIMIT" -e "$(ssh_with "$KEY")" \
          "telcobright@${PEER}:/" "$DIR/" > "$WORK/copy" 2> "$WORK/copy.err"
    rc=$?
    if [ $rc -eq 0 ] || [ $rc -eq 24 ]; then
        log "from $PEER: $missing new, $longer completed, $amount  free=$(free)"
    else
        log "FAILED rc=$rc copying $missing new and $longer cut-short file(s) from $PEER: $(tail -1 "$WORK/copy.err")"; bad=1
    fi
fi

#-- 4. sounds/prompts ----------------------------------------------------------
# Custom IVR prompts and audio uploaded via FusionPBX land under
# /usr/share/freeswitch/sounds as well. They are written once: copy what is
# missing, touch nothing else, NEVER add --delete. Separate restricted key. This
# runs even when part of the recordings could not be read.
opt=(-a --ignore-existing --out-format=%n)
[ "$dry" = 1 ] && opt+=(-n)
rsync "${opt[@]}" -e "$(ssh_with "$SKEY")" "telcobright@${PEER}:/" "$SDIR/" > "$WORK/sounds" 2> "$WORK/sounds.err"
rc=$?
n=$(grep -vc '/$' "$WORK/sounds")
if [ $rc -ne 0 ]; then
    log "sounds FAILED rc=$rc from $PEER: $(tail -1 "$WORK/sounds.err")"; bad=1
elif [ "$n" -gt 0 ] || [ "$dry" = 1 ]; then
    log "sounds: $n new file(s) from $PEER"
fi
exit $bad
