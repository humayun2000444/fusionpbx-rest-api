#!/bin/bash
#
# Put the daily scripts from before install.sh back, and take the standby
# setting out again. Dumps made meanwhile stay.
#
#   rollback.sh BACKUP_DIR     the directory install.sh printed as "backup:"
set -euo pipefail
cd /
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
B=${1:-}
[ -n "$B" ] && [ -f "$B/fusionpbx-backup" ] && [ -f "$B/fusionpbx-maintenance" ] && [ -f "$B/confd" ] \
    || { echo "usage: rollback.sh /var/backups/fusionpbx-patches/<time>-db-backup"; exit 2; }
install -o root -g root -m 755 "$B/fusionpbx-backup" /etc/cron.daily/fusionpbx-backup
install -o root -g root -m 755 "$B/fusionpbx-maintenance" /etc/cron.daily/fusionpbx-maintenance
conf=$(cat "$B/confd")/standby-dump.conf
if [ -e "$conf" ]; then
    mv "$conf" "$B/standby-dump.conf.removed"
    if [ "$(runuser -u postgres -- psql -X -Atc 'select pg_is_in_recovery()')" = t ]; then
        runuser -u postgres -- psql -X -Atc 'select pg_reload_conf()' > /dev/null
    fi
fi
echo "Done: the daily scripts from $B are back."
