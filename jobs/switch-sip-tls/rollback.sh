#!/bin/bash
#
# Take SIP over TLS off the switch again. On fs_master first, then on fs_slave.
#
#   rollback.sh BACKUP_DIR     the directory install.sh printed as "backup:"
#
# Phones and calls on 5061 are cut off; 5060 is not touched. The dial settings are
# taken out where they are, so changes made in the portal since then stay.
set -euo pipefail
# "| grep -q" stops reading at the first match; with pipefail that is an error when the
# other side has more to say (ss on fs_master: 1,586 lines). So: grep ... >/dev/null

HERE=$(cd "$(dirname "$(readlink -f "$0")")" && pwd)
NAME=${SIP_TLS_NAME:-iptsp.cosmocom.net}
FS=${FS_BASE:-/usr/local/freeswitch}
export FS_CLI=${FS_CLI:-$FS/bin/fs_cli} FS_CONF=${FS_CONF:-$FS/conf}
export SIP_TLS_DST=${SIP_TLS_DST:-/etc/sip-tls/internal-tls}
export PYTHONDONTWRITEBYTECODE=1
PROFILE=internal-tls
LINEAGE=sip-tls
SHARED=/etc/nginx/ssl/sip-tls
VHOST=/etc/nginx/sites-available/default
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
B=${1:-}
[ -n "$B" ] && [ -d "$B/conf" ] || { echo "usage: rollback.sh /var/backups/switch-sip-tls/<time>"; exit 2; }
ip=$(getent ahostsv4 "$NAME" | awk 'NR == 1 { print $1 }')
if ip -4 -o addr show | grep -F " $ip/" >/dev/null; then role=main; else role=standby; fi

# the renewal and the timer first, or their next run would start things again
if [ -e "/etc/letsencrypt/renewal/$LINEAGE.conf" ]; then
    mv "/etc/letsencrypt/renewal/$LINEAGE.conf" "$B/renewal-$LINEAGE.conf"
    echo "renewal:  stopped (its settings are now in $B)"
fi
systemctl disable --now --quiet sip-tls-cert.timer 2>/dev/null || true
rm -f /etc/systemd/system/sip-tls-cert.timer /etc/systemd/system/sip-tls-cert.service /usr/local/sbin/sip-tls-cert /etc/default/sip-tls-cert
systemctl daemon-reload

if [ "$role" = main ]; then
    python3 "$HERE/conf.py" rollback
    rm -f "$SHARED/fullchain.pem" "$SHARED/privkey.pem"
    rmdir "$SHARED" 2>/dev/null || true
    if [ -f "$B/nginx-before.conf" ] && [ -f "$B/nginx-after.conf" ]; then
        if cmp -s "$B/nginx-after.conf" "$VHOST"; then
            cat "$B/nginx-before.conf" > "$VHOST"
            if nginx -t 2>/dev/null; then nginx -s reload 2>/dev/null; echo "nginx:    as before"
            else cat "$B/nginx-after.conf" > "$VHOST"; echo "nginx:    left as it is, it refused the old file"; fi
        else
            echo "nginx:    $VHOST was changed since, left as it is (harmless)"
        fi
    fi
else
    for t in fs-conf-sync nginx-conf-sync; do systemctl start "$t.service" || true; done
    if python3 "$HERE/conf.py" status >/dev/null; then
        echo "files:    still there. Run rollback.sh on the other server too; the sync takes them away here"
    else
        echo "files:    as on the other server"
    fi
fi
"$FS_CLI" -x reloadxml >/dev/null
for i in $(seq 1 30); do
    ss -Hltn | grep -F " $ip:5061 " >/dev/null || break
    # FreeSWITCH refuses a stop in the first 10 s of a profile's life
    if [ $((i % 6)) = 1 ]; then "$FS_CLI" -x "sofia profile $PROFILE stop" >/dev/null || true; fi
    sleep 1
done
if ss -Hltn | grep -F " $ip:5061 " >/dev/null; then echo "profile:  $PROFILE still listens on 5061"; exit 1; fi
rm -f "$SIP_TLS_DST/agent.pem" "$SIP_TLS_DST/cafile.pem"
rmdir "$SIP_TLS_DST" "$(dirname "$SIP_TLS_DST")" 2>/dev/null || true
echo "profile:  $PROFILE stopped, port 5061 is closed"
echo "Done.$([ $role = main ] && echo " Next: the same on the other server, with its own backup directory.")"
