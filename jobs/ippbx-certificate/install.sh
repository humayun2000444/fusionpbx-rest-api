#!/bin/bash
#
# A Let's Encrypt certificate for ippbx.alaapcloud.gov.bd that renews itself
# (see README.md). nginx keeps reading the same two files, so no site changes.
#
#   install.sh --check   show the state and what would be installed; changes nothing
#   install.sh           do it (safe to run again)
#
#   1. certbot from the Ubuntu archive. Only if that adds packages and neither
#      upgrades nor removes any; needrestart is told not to restart services
#   2. a trial with Let's Encrypt's test server, then the real certificate
#   3. cert-deploy.sh copies it to /etc/nginx/ssl/alaapcloud and reloads nginx,
#      now and after every renewal
#   4. checks what each port serves, and rehearses a renewal
#
# certbot registers with Let's Encrypt without an e-mail address and accepts its
# terms of service.
#
# Undo with rollback.sh.
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
NAME=ippbx.alaapcloud.gov.bd
DST=/etc/nginx/ssl/alaapcloud
PORTS=(443 7443 4321 3050)
HOOK=/usr/local/sbin/ippbx-cert-deploy
SERVED=/var/www/dehydrated       # what nginx answers /.well-known/acme-challenge/ from
WEBROOT=/var/www/acme            # certbot writes to $WEBROOT/.well-known/acme-challenge/

check=0
case "${1:-}" in
    --check) check=1 ;;
    "") ;;
    *) sed -n '2,20p' "$0"; exit 2 ;;
esac
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }

enddate() { openssl x509 -in "$1" -noout -enddate | cut -d= -f2; }
print_of() { openssl x509 -noout -fingerprint -sha256 2>/dev/null | cut -d= -f2; }
served_on() { timeout 8 openssl s_client -connect "$ip:$1" -servername "$NAME" </dev/null 2>/dev/null | print_of; }

# --- is this the right server, and is it healthy? -----------------------------
ip=$(getent ahostsv4 "$NAME" | awk 'NR == 1 { print $1 }')
[ -n "$ip" ] || { echo "ABORT: $NAME does not resolve"; exit 1; }
ip -4 -o addr show | grep -qF " $ip/" || { echo "ABORT: $NAME is $ip, which is not this server"; exit 1; }
[ -f "$DST/fullchain.crt" ] && [ -f "$DST/privkey.key" ] || { echo "ABORT: no certificate in $DST"; exit 1; }
nginx -t -q 2>/dev/null || { echo "ABORT: nginx does not accept its configuration as it is now (nginx -t)"; exit 1; }
echo "server:   $(hostname) ($ip)"
echo "now:      $DST valid until $(enddate "$DST/fullchain.crt")"

have=$(dpkg-query -W -f='${Status}' certbot 2>/dev/null || true)
if [ "$have" = "install ok installed" ]; then
    echo "certbot:  $(certbot --version 2>&1)"
else
    plan=$(apt-get -s install --no-install-recommends certbot | grep -E '^(Inst|Remv) ' || true)
    [ -n "$plan" ] || { echo "ABORT: apt cannot install certbot"; exit 1; }
    # "Inst name [old] (new ...)" is an upgrade
    if grep -qE '^Remv |^Inst [^ ]+ \[' <<< "$plan"; then
        echo "ABORT: installing certbot would also upgrade or remove packages:"; echo "$plan"; exit 1
    fi
    echo "certbot:  not installed; adds $(awk '{ print $2 }' <<< "$plan" | tr '\n' ' ')"
fi
if [ -e "/etc/letsencrypt/renewal/$NAME.conf" ]; then
    echo "renewal:  set up already"
else
    echo "renewal:  none"
fi

if [ "$check" = 1 ]; then
    code=$(curl -s -m 8 -A acme-check -o /dev/null -w '%{http_code}' "http://$NAME/.well-known/acme-challenge/not-there" || true)
    echo "http:     a challenge file that is not there gives $code (404 is right; 301 or 403 would stop validation)"
    now=$(print_of < "$DST/fullchain.crt")
    for p in "${PORTS[@]}"; do
        if [ "$(served_on "$p")" = "$now" ]; then echo "port:     $p serves this certificate"; else echo "port:     $p serves something else, or nothing"; fi
    done
    echo "--check:  nothing was changed"
    exit 0
fi

ts=$(date +%Y%m%d-%H%M%S)
B=/var/backups/fusionpbx-patches/$ts-ippbx-certificate
install -d -m 700 "$B"
cp -a "$DST" "$B/nginx-ssl"
echo "backup:   $B"

# --- 1. certbot ---------------------------------------------------------------
if [ "$have" != "install ok installed" ]; then
    had_marker=0; [ -e /run/needrestart/unpacked ] && had_marker=1
    NEEDRESTART_SUSPEND=1 DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends \
        -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold certbot </dev/null > "$B/apt.log" 2>&1 \
        || { tail -20 "$B/apt.log"; echo "ABORT: certbot was not installed (log: $B/apt.log)"; exit 1; }
    # needrestart leaves this note for the next apt run when it is suspended
    [ "$had_marker" = 1 ] || rm -f /run/needrestart/unpacked
    echo "certbot:  installed, $(certbot --version 2>&1)"
fi
install -o root -g root -m 755 "$HERE/cert-deploy.sh" "$HOOK"

# --- 2. the certificate -------------------------------------------------------
# nginx answers the challenge from $SERVED with "alias", which leaves the
# /.well-known/acme-challenge part out of the file name. certbot always writes
# below that path, so the last directory of its web root points to $SERVED.
install -d -m 755 "$SERVED" "$WEBROOT" "$WEBROOT/.well-known"
link=$WEBROOT/.well-known/acme-challenge
if [ ! -e "$link" ] && [ ! -L "$link" ]; then
    ln -s "$SERVED" "$link"
fi
[ "$(readlink -f "$link")" = "$SERVED" ] || { echo "ABORT: $link is not a link to $SERVED"; exit 1; }

want=$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n')
trap 'rm -f /var/www/dehydrated/ippbx-install-probe' EXIT
echo "$want" > "$link/ippbx-install-probe"
chmod 644 /var/www/dehydrated/ippbx-install-probe
got=$(curl -s -m 8 -A acme-check "http://$NAME/.well-known/acme-challenge/ippbx-install-probe" || true)
rm -f /var/www/dehydrated/ippbx-install-probe
[ "$got" = "$want" ] || { echo "ABORT: nginx does not serve the challenge files over http"; exit 1; }
echo "http:     nginx serves the challenge files"

issue() {
    certbot certonly --non-interactive --agree-tos --register-unsafely-without-email \
        --webroot -w "$WEBROOT" -d "$NAME" --cert-name "$NAME" \
        --key-type ecdsa --elliptic-curve secp256r1 --deploy-hook "$HOOK" "$@"
}
if [ ! -e "/etc/letsencrypt/renewal/$NAME.conf" ]; then
    issue --dry-run > "$B/trial.log" 2>&1 || { tail -25 "$B/trial.log"; echo "ABORT: the trial failed, nginx was not touched (log: $B/trial.log)"; exit 1; }
    echo "trial:    Let's Encrypt's test server reached and validated this server"
    issue > "$B/issue.log" 2>&1 || { tail -25 "$B/issue.log"; echo "ABORT: no certificate (log: $B/issue.log)"; exit 1; }
fi
# also for a second run, when the certificate is there but nginx has the old one
RENEWED_LINEAGE=/etc/letsencrypt/live/$NAME "$HOOK"

# --- 3. what the ports serve now ------------------------------------------------
want=$(print_of < "/etc/letsencrypt/live/$NAME/fullchain.pem")
bad=0
for p in "${PORTS[@]}"; do
    ok=0
    for _ in 1 2 3 4 5 6 7 8; do
        [ "$(served_on "$p")" = "$want" ] && { ok=1; break; }
        sleep 1
    done
    if [ "$ok" = 1 ]; then echo "port:     $p serves the new certificate"; else echo "port:     $p does NOT serve the new certificate"; bad=1; fi
done

# --- 4. will it renew? ------------------------------------------------------------
if certbot renew --dry-run --cert-name "$NAME" --no-random-sleep-on-renew > "$B/renew-trial.log" 2>&1; then
    echo "renewal:  rehearsed without errors"
else
    tail -25 "$B/renew-trial.log"; echo "renewal:  the rehearsal FAILED (log: $B/renew-trial.log)"; bad=1
fi
if systemctl is-enabled --quiet certbot.timer && systemctl is-active --quiet certbot.timer; then
    echo "timer:    certbot.timer is on, next run $(systemctl show certbot.timer -p NextElapseUSecRealtime --value)"
else
    echo "timer:    certbot.timer is NOT running"; bad=1
fi

[ "$bad" = 0 ] || { echo "FINISHED WITH PROBLEMS, see above. Undo: bash $HERE/rollback.sh $B"; exit 1; }
echo "Done. Valid until $(enddate "$DST/fullchain.crt"); certbot renews it about 30 days before that."
echo "Undo: bash $HERE/rollback.sh $B"
