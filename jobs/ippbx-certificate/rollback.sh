#!/bin/bash
#
# Put the certificate from before install.sh back and stop the renewal.
#
#   rollback.sh BACKUP_DIR     the directory install.sh printed as "backup:"
#
# The certificate from before ends 2027-01-10. A rollback after that would break
# every web phone, so it is refused.
#
# certbot stays installed; it has nothing left to renew.
set -euo pipefail

NAME=ippbx.alaapcloud.gov.bd
DST=/etc/nginx/ssl/alaapcloud
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
B=${1:-}
[ -n "$B" ] && [ -f "$B/nginx-ssl/fullchain.crt" ] && [ -f "$B/nginx-ssl/privkey.key" ] \
    || { echo "usage: rollback.sh /var/backups/fusionpbx-patches/<time>-ippbx-certificate"; exit 2; }
openssl x509 -in "$B/nginx-ssl/fullchain.crt" -noout -checkend 86400 >/dev/null \
    || { echo "ABORT: the old certificate has ended or ends within a day: $(openssl x509 -in "$B/nginx-ssl/fullchain.crt" -noout -enddate)"; exit 1; }

# the renewal first, or its next run would put the new certificate back
if [ -e "/etc/letsencrypt/renewal/$NAME.conf" ]; then
    mv "/etc/letsencrypt/renewal/$NAME.conf" "$B/renewal-$NAME.conf"
    echo "renewal:  stopped (its settings are now in $B)"
fi
install -m 600 "$B/nginx-ssl/privkey.key" "$DST/.privkey.key.new"
install -m 644 "$B/nginx-ssl/fullchain.crt" "$DST/.fullchain.crt.new"
mv -f "$DST/.privkey.key.new" "$DST/privkey.key"
mv -f "$DST/.fullchain.crt.new" "$DST/fullchain.crt"
nginx -t -q
systemctl reload nginx
echo "nginx:    back on the certificate valid until $(openssl x509 -in "$DST/fullchain.crt" -noout -enddate | cut -d= -f2)"
