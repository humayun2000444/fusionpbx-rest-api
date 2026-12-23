#!/bin/bash
#
# Recordings sync and cleanup for the two CCL PBX nodes (see README.md).
# Run it on both nodes, in any order.
#
#   install.sh --check   show what would change, and what the first sync and the
#                        first cleanup will do on this node; changes nothing
#   install.sh           do it
#
# On a node that has never been cleaned up (.105), the old recordings are set
# aside first, so the first cleanup loses nothing.
#
# Undo with rollback.sh.
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
BIN=/usr/local/bin
CRON=/etc/cron.d/recordings-cleanup
check=0
case "${1:-}" in
    --check) check=1 ;;
    "") ;;
    *) sed -n '2,14p' "$0"; exit 2 ;;
esac
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
node=$(ip -4 -o addr show | grep -oE '103\.95\.96\.(105|109)/' | head -1 | tr -d / || true)
[ -n "$node" ] || { echo "ABORT: this is neither .105 nor .109"; exit 1; }
echo "node:     $node"

for f in recordings-sync.sh cleanup-old-recordings.sh; do
    if [ ! -e "$BIN/$f" ]; then echo "script:   $f is new here"
    elif cmp -s "$HERE/$f" "$BIN/$f"; then echo "script:   $f is up to date"
    else echo "script:   $f is replaced"; fi
done

# One nightly cleanup, not two: .109 has it in root's crontab already.
add_cron=0
if crontab -l 2>/dev/null | grep -vE '^\s*#' | grep -q cleanup-old-recordings.sh; then
    echo "cron:     cleanup is in root's crontab: $(crontab -l | grep -vE '^\s*#' | grep cleanup-old-recordings.sh)"
elif [ -e "$CRON" ]; then
    echo "cron:     cleanup is in $CRON"
else
    add_cron=1; echo "cron:     cleanup does not run here yet; $CRON is added (00:00 daily)"
fi
systemctl is-active --quiet recordings-sync.timer && echo "timer:    recordings-sync.timer is on" \
    || echo "WARNING:  recordings-sync.timer is not running"

echo "sync:     the first run will copy"
bash "$HERE/recordings-sync.sh" --dry-run | sed 's/^/          /' || true
echo "cleanup:  the first run (next 00:00 $(date +%Z)) will do this:"
bash "$HERE/cleanup-old-recordings.sh" --dry-run | sed 's/^/          /' || true
if [ "$add_cron" = 1 ]; then
    echo "          Many of these recordings exist on this node only, so they are not lost: they"
    echo "          stay in /var/backups/old-recordings-<time> until somebody deletes that folder"
fi

[ "$check" = 0 ] || { echo "--check:  nothing was changed"; exit 0; }

B=/var/backups/fusionpbx-patches/$(date +%Y%m%d-%H%M%S)-recordings-sync
install -d -m 700 "$B"
for f in recordings-sync.sh cleanup-old-recordings.sh; do
    [ -e "$BIN/$f" ] && cp -p "$BIN/$f" "$B/"
done
echo "backup:   $B"
if [ "$add_cron" = 1 ]; then
    hold=/var/backups/old-recordings-$(date +%Y%m%d-%H%M%S)
    out=$(bash "$HERE/cleanup-old-recordings.sh" --set-aside "$hold") \
        || { echo "ABORT: $out"; echo "Nothing was installed and nothing was deleted."; exit 1; }
    echo "old ones: $out"
    [ ! -d "$hold" ] || echo "$hold" > "$B/set-aside"
fi
install -o root -g root -m 750 "$HERE/recordings-sync.sh" "$BIN/recordings-sync.sh"
install -o root -g root -m 755 "$HERE/cleanup-old-recordings.sh" "$BIN/cleanup-old-recordings.sh"
if [ "$add_cron" = 1 ]; then
    touch "$B/cron-added"
    printf '# installed by rest_api jobs/recordings-sync\n0 0 * * * root %s\n' "$BIN/cleanup-old-recordings.sh" > "$CRON"
    chmod 644 "$CRON"
fi
echo "Done. The next sync starts within 10 minutes: tail -f /var/log/recordings-sync.log"
echo "Undo: bash $HERE/rollback.sh $B"
