#!/bin/bash
#
# Undo install.sh: the original dial setting and the scripts from before. Phones
# on TLS then need the manual setting per extension again (../sip-tls/README.md).
#
#   rollback.sh BACKUP_DIR     the directory install.sh printed as "backup:"
#
# CCL: on .109 first, then on .105. No call drops.
set -euo pipefail

HERE=$(cd "$(dirname "$(readlink -f "$0")")" && pwd)
JOBS=$(dirname "$HERE")
PHP=${PHP:-php}
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
B=${1:-}
[ -n "$B" ] && [ -f "$B/scripts" ] || { echo "usage: rollback.sh /var/backups/fusionpbx-patches/<time>-sip-tls-srtp"; exit 2; }
. "$HERE/flush.sh"
"$PHP" "$HERE/dial-string.php" rollback
flush_dial_cache
while read -r job dir; do
    [ -n "$job" ] || continue
    bash "$JOBS/$job/rollback.sh" "$dir"
done < "$B/scripts"
echo "Done."
