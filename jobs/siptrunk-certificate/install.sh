#!/bin/bash
#
# Lets certbot renew the certificate of siptrunk.alaapcloud.gov.bd (see README.md).
# The certificate itself and nginx stay as they are.
#
#   install.sh --check   show the state; changes nothing
#   install.sh           do it (safe to run again)
#
#   1. writes /etc/letsencrypt/renewal/siptrunk.alaapcloud.gov.bd.conf, from
#      which certbot knows this certificate and how to renew it
#   2. rehearses a renewal with Let's Encrypt's test server, nginx reload
#      included. If that fails, the file from step 1 is taken away again
#
# Uses the certbot and the Let's Encrypt account of jobs/ippbx-certificate.
# Undo with rollback.sh.
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
NAME=siptrunk.alaapcloud.gov.bd
PORTS=(443 5174)
LE=/etc/letsencrypt
LIVE=$LE/live/$NAME              # nginx reads the certificate from here
CONF=$LE/renewal/$NAME.conf
ACCOUNTS=$LE/accounts/acme-v02.api.letsencrypt.org/directory
WEBROOT=/var/www/acme            # nginx site acme-siptrunk answers the challenge from here

check=0
case "${1:-}" in
    --check) check=1 ;;
    "") ;;
    *) sed -n '2,17p' "$0"; exit 2 ;;
esac
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
die() { echo "ABORT: $*"; exit 1; }

# --- is this the right server, and is it healthy? -----------------------------
ip=$(getent ahostsv4 "$NAME" | awk 'NR == 1 { print $1 }')
[ -n "$ip" ] || die "$NAME does not resolve"
ip -4 -o addr show | grep -qF " $ip/" || die "$NAME is $ip, which is not this server"
nginx -t -q 2>/dev/null || die "nginx does not accept its configuration as it is now (nginx -t)"
command -v certbot >/dev/null || die "certbot is not installed; run jobs/ippbx-certificate/install.sh first"
mapfile -t accounts < <(ls "$ACCOUNTS" 2>/dev/null)
[ "${#accounts[@]}" = 1 ] || die "${#accounts[@]} Let's Encrypt accounts in $ACCOUNTS, expected 1"

# The certificate as certbot stores it: four links to files of the same number.
# certbot refuses to renew anything else.
num=
for f in cert privkey chain fullchain; do
    t=$(readlink "$LIVE/$f.pem") || die "$LIVE/$f.pem is not a link"
    [[ $t =~ ^\.\./\.\./archive/$NAME/$f([0-9]+)\.pem$ ]] || die "$LIVE/$f.pem points to $t"
    n=${BASH_REMATCH[1]}
    [ -f "$LIVE/$t" ] || die "$LIVE/$t is missing"
    [ "$n" = "${num:=$n}" ] || die "the files in $LIVE are not all of the same number"
done
enddate() { openssl x509 -in "$LIVE/fullchain.pem" -noout -enddate | cut -d= -f2; }
print_of() { openssl x509 -noout -fingerprint -sha256 2>/dev/null | cut -d= -f2; }
served_on() { timeout 8 openssl s_client -connect "$ip:$1" -servername "$NAME" </dev/null 2>/dev/null | print_of; }
openssl x509 -in "$LIVE/fullchain.pem" -noout -checkend 0 >/dev/null || die "the certificate has already ended: $(enddate)"
echo "server:   $(hostname) ($ip), $(certbot --version 2>&1)"
echo "now:      certificate valid until $(enddate)"
if [ -e "$CONF" ]; then echo "renewal:  set up already"; else echo "renewal:  none"; fi

ports() {      # does every port serve the certificate in $LIVE?
    local want p bad=0
    want=$(print_of < "$LIVE/fullchain.pem")
    for p in "${PORTS[@]}"; do
        if [ "$(served_on "$p")" = "$want" ]; then echo "port:     $p serves it"
        else echo "port:     $p does NOT serve it"; bad=1; fi
    done
    return $bad
}
fetch() { curl -s -m 8 -A acme-check "$@" || true; }
url=http://$NAME/.well-known/acme-challenge
if [ "$check" = 1 ]; then
    ports || true
    echo "http:     a challenge file that is not there gives $(fetch -o /dev/null -w '%{http_code}' "$url/not-there") (404 is right)"
    echo "--check:  nothing was changed"
    exit 0
fi
ports || die "nginx serves another certificate than the one in $LIVE"

B=/var/backups/fusionpbx-patches/$(date +%Y%m%d-%H%M%S)-siptrunk-certificate
install -d -m 700 "$B"
echo "backup:   $B"

# --- does nginx answer the challenge? -------------------------------------------
probe=$WEBROOT/.well-known/acme-challenge/siptrunk-install-probe
want=$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n')
trap 'rm -f "$probe"' EXIT
echo "$want" > "$probe"; chmod 644 "$probe"
got=$(fetch "$url/siptrunk-install-probe")
rm -f "$probe"
[ "$got" = "$want" ] || die "nginx does not serve the challenge files over http"
echo "http:     nginx serves the challenge files"

# --- 1. the renewal settings ------------------------------------------------------
added=0
if [ ! -e "$CONF" ]; then
    cat > "$B/new.conf" <<X
# Written by rest_api jobs/siptrunk-certificate. The server was rebuilt on
# 2026-12-04 with this certificate, but without certbot's settings for it.
# renew_before_expiry = 30 days
version = $(certbot --version 2>&1 | awk '{ print $2 }')
archive_dir = $LE/archive/$NAME
cert = $LIVE/cert.pem
privkey = $LIVE/privkey.pem
chain = $LIVE/chain.pem
fullchain = $LIVE/fullchain.pem

# Options used in the renewal process
[renewalparams]
account = ${accounts[0]}
key_type = ecdsa
elliptic_curve = secp256r1
renew_hook = nginx -t -q && systemctl reload nginx
authenticator = webroot
webroot_path = $WEBROOT,
server = https://acme-v02.api.letsencrypt.org/directory
[[webroot_map]]
$NAME = $WEBROOT
X
    install -o root -g root -m 600 "$B/new.conf" "$CONF"
    added=1
    echo "renewal:  $CONF written"
fi

# --- 2. will it renew? --------------------------------------------------------------
before=$(readlink "$LIVE/fullchain.pem"; print_of < "$LIVE/fullchain.pem")
ok=0
for try in 1 2; do       # twice: BTCL's name servers do not always answer
    if certbot renew --dry-run --run-deploy-hooks --cert-name "$NAME" --no-random-sleep-on-renew > "$B/rehearsal-$try.log" 2>&1; then
        ok=1; break
    fi
    [ "$try" = 2 ] || sleep 20
done
if [ "$ok" = 0 ]; then
    tail -25 "$B/rehearsal-2.log"
    if [ "$added" = 1 ]; then mv "$CONF" "$B/renewal.conf.failed"; echo "renewal:  the settings were taken away again"; fi
    die "the rehearsal failed (logs in $B). The certificate and nginx are as before"
fi
echo "renewal:  rehearsed without errors, nginx reload included"
[ "$(readlink "$LIVE/fullchain.pem"; print_of < "$LIVE/fullchain.pem")" = "$before" ] || die "the rehearsal changed $LIVE"

bad=0
ports || bad=1
if systemctl is-enabled --quiet certbot.timer && systemctl is-active --quiet certbot.timer; then
    echo "timer:    certbot.timer is on, next run $(systemctl show certbot.timer -p NextElapseUSecRealtime --value)"
else
    echo "timer:    certbot.timer is NOT running"; bad=1
fi
[ "$bad" = 0 ] || { echo "FINISHED WITH PROBLEMS, see above. Undo: bash $HERE/rollback.sh $B"; exit 1; }
echo "Done. certbot renews it from $(date -d "$(enddate) 30 days ago" +%F) on."
echo "Undo: bash $HERE/rollback.sh $B"
