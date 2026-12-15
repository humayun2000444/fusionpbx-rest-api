#!/bin/bash
#
# Undo install.sh: remove the global dialplan "busy_announcement" first (so no
# call runs the script any more), then the script. Extension Settings named
# busy_announcement are left as they are; without the dialplan they do nothing.
# The default message in sounds/custom is left too (nothing plays it), and so
# is the Default Setting busy_announcement/outside_callers (php setting.php
# remove deletes it).
#
# To go back to the previous script only (keep the feature), copy index.lua
# from the backup install.sh made (/var/backups/fusionpbx-patches/<time>-busy-announcement/).
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
S=${SCRIPTS_DIR:-/usr/share/freeswitch/scripts}
PHP=${PHP:-php}
LIVE_LUA=$S/app/busy_announcement/index.lua

[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }

FUSIONPBX_ROOT=${FUSIONPBX_ROOT:-} "$PHP" "$HERE/dialplan.php" rollback

if [ -f "$LIVE_LUA" ]; then
    ts=$(date +%Y%m%d-%H%M%S)
    B=/var/backups/fusionpbx-patches/$ts-busy-announcement-rollback
    mkdir -p "$B" && chmod 700 "$B"
    cp -a "$LIVE_LUA" "$B/index.lua"
    rm -f "$LIVE_LUA"
    rmdir "$(dirname "$LIVE_LUA")" 2>/dev/null || true
    echo "script removed (copy in $B)"
else
    echo "script not installed"
fi
