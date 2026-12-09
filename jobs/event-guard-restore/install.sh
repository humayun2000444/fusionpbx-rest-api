#!/bin/bash
# Install the Event Guard block keeper.  See README.md.
#   install.sh    install, enable, take the first snapshot of the current blocks,
#                 and show what a restore would add now (changes no rule)
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
systemctl cat event_guard >/dev/null 2>&1 || { echo "no event_guard.service on this box"; exit 2; }
bash -n "$HERE/event-guard-restore.sh"
install -m 755 "$HERE/event-guard-restore.sh" /usr/local/sbin/event-guard-restore.sh
install -m 644 "$HERE/event-guard-restore.service" /etc/systemd/system/event-guard-restore.service
install -m 644 "$HERE/event-guard-restore.cron" /etc/cron.d/event-guard-restore
systemctl daemon-reload
systemctl enable event-guard-restore.service
# First snapshot now (the box is already up, so mark this boot as restored).
touch /run/event-guard-restore.done
/usr/local/sbin/event-guard-restore.sh --save
echo "installed; snapshot holds $(wc -l < /var/lib/event-guard-restore/blocks) block(s)."
/usr/local/sbin/event-guard-restore.sh --check
