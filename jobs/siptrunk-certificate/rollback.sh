#!/bin/bash
#
# Stop the renewal that install.sh set up. The certificate and nginx stay as they
# are; the certificate then ends without a successor.
#
#   rollback.sh BACKUP_DIR     the directory install.sh printed as "backup:"
set -euo pipefail

CONF=/etc/letsencrypt/renewal/siptrunk.alaapcloud.gov.bd.conf
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
B=${1:-}
[ -n "$B" ] && [ -f "$B/new.conf" ] \
    || { echo "usage: rollback.sh /var/backups/fusionpbx-patches/<time>-siptrunk-certificate"; exit 2; }
[ -e "$CONF" ] || { echo "nothing to do: $CONF is not there"; exit 0; }
mv "$CONF" "$B/renewal.conf.removed"
echo "renewal:  stopped (the settings are now in $B)"
