#!/bin/bash
#
# Put the sync and cleanup scripts from before install.sh back on this node.
#
#   rollback.sh BACKUP_DIR     the directory install.sh printed as "backup:"
#
# Recordings that were copied or completed meanwhile stay. Recordings the
# cleanup has deleted do not come back into the PBX; those that install.sh set
# aside stay in their folder.
set -euo pipefail

BIN=/usr/local/bin
CRON=/etc/cron.d/recordings-cleanup
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
B=${1:-}
[ -n "$B" ] && [ -f "$B/recordings-sync.sh" ] \
    || { echo "usage: rollback.sh /var/backups/fusionpbx-patches/<time>-recordings-sync"; exit 2; }

install -o root -g root -m 750 "$B/recordings-sync.sh" "$BIN/recordings-sync.sh"
if [ -f "$B/cleanup-old-recordings.sh" ]; then
    install -o root -g root -m 755 "$B/cleanup-old-recordings.sh" "$BIN/cleanup-old-recordings.sh"
else
    # it was not on this node before
    mv "$BIN/cleanup-old-recordings.sh" "$B/cleanup-old-recordings.sh.removed"
fi
if [ -e "$B/cron-added" ] && [ -e "$CRON" ]; then mv "$CRON" "$B/recordings-cleanup.cron.removed"; fi
echo "Done: the scripts from $B are back."
if [ -f "$B/set-aside" ] && [ -d "$(cat "$B/set-aside")" ]; then
    echo "The old recordings that were set aside are still in $(cat "$B/set-aside")"
fi
