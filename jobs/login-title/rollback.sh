#!/bin/bash
# Put back the login plugin file saved by install.sh.
#   rollback.sh                 newest backup
#   rollback.sh <backup dir>    that one
set -euo pipefail
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }

B=${1:-$(ls -d /var/backups/fusionpbx-patches/*-login-title 2>/dev/null | sort | tail -1)}
[ -n "$B" ] && [ -f "$B/database.php" ] && [ -f "$B/source-path" ] || { echo "no login-title backup found"; exit 1; }
LIVE=$(cat "$B/source-path")
cp -a "$B/database.php" "$LIVE"
echo "restored $LIVE from $B (md5 $(md5sum < "$LIVE" | cut -d' ' -f1))"
