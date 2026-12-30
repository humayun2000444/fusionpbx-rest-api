#!/bin/bash
#
# Remove the call-waiting tone: the dialplan first (calls stop reaching the
# script at once), then the script. The audio files in sounds/custom are left
# in place (harmless; delete them by hand if wanted).
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
S=${SCRIPTS_DIR:-/usr/share/freeswitch/scripts}
PHP=${PHP:-php}
LIVE_LUA=$S/app/call_waiting_tone/index.lua

[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }

FUSIONPBX_ROOT=${FUSIONPBX_ROOT:-} "$PHP" "$HERE/dialplan.php" rollback

if [ -f "$LIVE_LUA" ]; then
    ts=$(date +%Y%m%d-%H%M%S)
    B=/var/backups/fusionpbx-patches/$ts-call-waiting-tone-rollback
    mkdir -p "$B" && chmod 700 "$B"
    cp -a "$LIVE_LUA" "$B/index.lua"
    rm -f "$LIVE_LUA"
    rmdir "$(dirname "$LIVE_LUA")" 2>/dev/null || true
    echo "script removed (copy in $B)"
else
    echo "script not installed"
fi
