#!/bin/bash
#
# Put back the scripts that one run of install.sh replaced, and take away those
# that were not there before it.
#
#   rollback.sh /var/backups/fusionpbx-patches/<timestamp>-call-scripts
#   rollback.sh            uses the newest such backup
set -euo pipefail
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }

B=${1:-$(ls -d "${BACKUP_DIR:-/var/backups/fusionpbx-patches}"/*-call-scripts 2>/dev/null | sort | tail -1 || true)}
[ -n "$B" ] && [ -f "$B/source-path" ] || { echo "no backup found (${B:-none})"; exit 2; }
S=$(cat "$B/source-path")

while IFS= read -r n; do
    # somebody can have changed it since then: what is there now is kept
    kept=$B/$n.before-rollback
    if [ -f "$S/$n" ] && [ ! -e "$kept" ]; then cp -a "$S/$n" "$kept"; echo "what was there: $kept"; fi
    if [ -f "$B/$n" ]; then
        cp -a "$B/$n" "$S/.$n.old"
        mv -f "$S/.$n.old" "$S/$n"
        echo "restored $S/$n"
    else
        rm -f "$S/$n"
        echo "removed $S/$n (there was none before $B)"
    fi
done < "$B/installed"
