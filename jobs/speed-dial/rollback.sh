#!/bin/bash
#
# Put back the speed dial script that install.sh replaced, or take ours away
# when there was none.
#
#   rollback.sh /var/backups/fusionpbx-patches/<timestamp>-speed-dial
#   rollback.sh            uses the newest such backup
set -euo pipefail
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }

B=${1:-$(ls -d /var/backups/fusionpbx-patches/*-speed-dial 2>/dev/null | sort | tail -1 || true)}
[ -n "$B" ] && [ -f "$B/source-path" ] || { echo "no backup found (${B:-none})"; exit 2; }
LIVE=$(cat "$B/source-path")

if [ -f "$B/speed-dial-lookup.lua" ]; then
    TMP=$(dirname "$LIVE")/.speed-dial-lookup.lua.old
    cp -a "$B/speed-dial-lookup.lua" "$TMP"
    mv -f "$TMP" "$LIVE"
    echo "restored $LIVE from $B (md5 $(md5sum < "$LIVE" | cut -d' ' -f1))"
else
    rm -f "$LIVE"
    echo "removed $LIVE (there was none before $B)"
fi
