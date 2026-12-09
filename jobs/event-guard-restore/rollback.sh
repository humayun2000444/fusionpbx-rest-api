#!/bin/bash
# Remove the Event Guard block keeper. Rules it added stay; Event Guard's own
# Unblock removes those as usual.
set -u
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
systemctl disable event-guard-restore.service 2>/dev/null
rm -f /etc/systemd/system/event-guard-restore.service /usr/local/sbin/event-guard-restore.sh /etc/cron.d/event-guard-restore
systemctl daemon-reload
echo "removed (snapshot kept in /var/lib/event-guard-restore)"
