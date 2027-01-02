#!/bin/bash
#
# Put back the boss-secretary script that install.sh replaced, or take ours away
# when there was none.
#
#   rollback.sh /var/backups/fusionpbx-patches/<timestamp>-boss-secretary
#   rollback.sh            uses the newest such backup
set -euo pipefail
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }

B=${1:-$(ls -d /var/backups/fusionpbx-patches/*-boss-secretary 2>/dev/null | sort | tail -1 || true)}
[ -n "$B" ] && [ -f "$B/source-path" ] || { echo "no backup found (${B:-none})"; exit 2; }
LIVE=$(cat "$B/source-path")

# somebody can have changed it since then: what is there now is kept
KEPT=$B/before-rollback.lua
if [ -f "$LIVE" ] && [ ! -e "$KEPT" ]; then cp -a "$LIVE" "$KEPT"; echo "what was there: $KEPT"; fi

if [ -f "$B/boss-secretary-busy-check.lua" ]; then
    TMP=$(dirname "$LIVE")/.boss-secretary-busy-check.lua.old
    cp -a "$B/boss-secretary-busy-check.lua" "$TMP"
    mv -f "$TMP" "$LIVE"
    echo "restored $LIVE from $B (md5 $(md5sum < "$LIVE" | cut -d' ' -f1))"
else
    rm -f "$LIVE"
    echo "removed $LIVE (there was none before $B)"
fi
