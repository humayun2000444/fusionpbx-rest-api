#!/bin/bash
#
# Give FreeSWITCH the certificate from before install.sh back and stop the
# renewal. On CCL: on the node that renews (.109) first, then on the other.
#
#   rollback.sh BACKUP_DIR     the directory install.sh printed as "backup:"
#
# Phones on TLS reconnect; those that check certificates will complain again if
# the old one was self-signed. certbot stays installed; it has nothing left to
# renew.
set -euo pipefail

LINEAGE=sip-tls
DST=/etc/freeswitch/tls/internal-tls
SHARED=/etc/nginx/ssl/sip-tls
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
B=${1:-}
[ -n "$B" ] && [ -f "$B/cert-dir/agent.pem" ] \
    || { echo "usage: rollback.sh /var/backups/fusionpbx-patches/<time>-sip-tls-certificate"; exit 2; }
openssl x509 -in "$B/cert-dir/agent.pem" -noout -checkend 86400 >/dev/null \
    || { echo "ABORT: the old certificate has ended: $(openssl x509 -in "$B/cert-dir/agent.pem" -noout -enddate)"; exit 1; }

# the renewal and the timer first, or their next run would put the new one back
if [ -e "/etc/letsencrypt/renewal/$LINEAGE.conf" ]; then
    mv "/etc/letsencrypt/renewal/$LINEAGE.conf" "$B/renewal-$LINEAGE.conf"
    echo "renewal:  stopped (its settings are now in $B)"
fi
systemctl disable --now --quiet sip-tls-cert.timer 2>/dev/null || true
rm -f /etc/systemd/system/sip-tls-cert.timer /etc/systemd/system/sip-tls-cert.service /usr/local/sbin/sip-tls-cert /etc/default/sip-tls-cert
systemctl daemon-reload
rm -f "$SHARED/fullchain.pem" "$SHARED/privkey.pem"
rmdir "$SHARED" 2>/dev/null || true
echo "timer:    removed"

# nginx, unless somebody changed the file since
VHOST=/etc/nginx/sites-available/react-app-ssl.conf
if [ -f "$B/nginx-before.conf" ] && [ -f "$B/nginx-after.conf" ]; then
    if cmp -s "$B/nginx-after.conf" "$VHOST"; then
        cat "$B/nginx-before.conf" > "$VHOST"
        if nginx -t 2>/dev/null; then nginx -s reload 2>/dev/null; echo "nginx:    as before"
        else cat "$B/nginx-after.conf" > "$VHOST"; echo "nginx:    left as it is, it refused the old file"; fi
    else
        echo "nginx:    $VHOST was changed since, left as it is (harmless)"
    fi
fi

for f in agent.pem cafile.pem; do
    cp -p "$B/cert-dir/$f" "$DST/.$f.new"
    mv -f "$DST/.$f.new" "$DST/$f"
done
echo "cert:     back to the one valid until $(openssl x509 -in "$DST/agent.pem" -noout -enddate | cut -d= -f2)"
bind=$(fs_cli -x "sofia status profile internal-tls" 2>/dev/null | awk '/^TLS-BIND-URL/ { print $2; exit }' | sed -E 's/^sips?:[^@]*@//; s/;.*//' || true)
[ -n "$bind" ] || { echo "Done. internal-tls is not running here; it uses this certificate when it starts."; exit 0; }
print_of() { openssl x509 -noout -fingerprint -sha256 2>/dev/null; }
want=$(print_of < "$DST/agent.pem")
fs_cli -x "sofia profile internal-tls restart" >/dev/null
for i in $(seq 1 45); do
    sleep 1
    got=$(timeout 6 openssl s_client -connect "$bind" </dev/null 2>/dev/null | print_of || true)
    [ "$got" = "$want" ] && { echo "Done. Phones get this certificate on $bind now."; exit 0; }
    # FreeSWITCH refuses a restart in the first 10 s of a profile's life
    [ $((i % 15)) = 0 ] && fs_cli -x "sofia profile internal-tls restart" >/dev/null
done
echo "internal-tls does not serve it yet: look at fs_cli -x 'sofia status profile internal-tls'"
exit 1
