#!/bin/bash
#
# A trusted certificate (Let's Encrypt) for SIP over TLS that renews itself (see
# README.md). CCL: on .109 first, then on .105. BTCL: --name ippbx.alaapcloud.gov.bd
#
#   install.sh [--name HOST]           do it (safe to run again)
#   install.sh [--name HOST] --check   show the state and what would be done;
#                                      changes nothing
#
# HOST is the server name phones use, pbx.cosmocom.net when not given.
# On the node that has the address of HOST (CCL: .109, or .105 after a failover):
#   1. certbot from the Ubuntu archive. Only if that adds packages and neither
#      upgrades nor removes any; needrestart is told not to restart services
#   2. CCL: nginx answers Let's Encrypt on port 80 itself, only for
#      /.well-known/acme-challenge/. Before, it sent them on to https, so port 443
#      would have to be open from abroad too. nginx reloads, it does not restart
#   3. a trial with Let's Encrypt's test server, then the real certificate
# On both nodes:
#   4. /usr/local/sbin/sip-tls-cert and its timer (at night)
#   5. FreeSWITCH gets the certificate now: only the profile internal-tls
#      restarts, and only when there is no call on it
#
# certbot registers with Let's Encrypt without an e-mail address and accepts its
# terms of service. The certificate of nginx is not changed.
#
# Undo with rollback.sh.
set -euo pipefail
# "| grep -q" stops reading at the first match; with pipefail that is an error when the
# other side has more to say (ss on fs_master: 1,586 lines). So: grep ... >/dev/null

HERE=$(cd "$(dirname "$(readlink -f "$0")")" && pwd)
CCL=pbx.cosmocom.net
NAME=$CCL
LINEAGE=sip-tls                  # certbot's name for this certificate
CONFIG=/etc/default/sip-tls-cert
DST=/etc/freeswitch/tls/internal-tls
SHARED=/etc/nginx/ssl/sip-tls
TOOL=/usr/local/sbin/sip-tls-cert
SERVED=/var/www/dehydrated       # what nginx answers /.well-known/acme-challenge/ from
WEBROOT=/var/www/acme            # certbot writes to $WEBROOT/.well-known/acme-challenge/
VHOST=/etc/nginx/sites-available/react-app-ssl.conf   # has the port 80 server of $NAME

check=0
while [ $# -gt 0 ]; do
    case "$1" in
        --check) check=1 ;;
        --name) shift; NAME=${1:-} ;;
        *) sed -n '2,26p' "$0"; exit 2 ;;
    esac
    shift
done
[[ "$NAME" =~ ^[a-z0-9-]+(\.[a-z0-9-]+)+$ ]] || { echo "bad --name '$NAME'"; exit 2; }
# only on CCL somebody else has to read the published pair: the sync to .105
if [ "$NAME" = "$CCL" ]; then GROUP=telcobright; else GROUP=root; fi
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }

# --- which node is this? ----------------------------------------------------------
[ -f "$DST/agent.pem" ] || { echo "ABORT: no $DST here. Install the TLS profile first (jobs/sip-tls)"; exit 1; }
ip=$(getent ahostsv4 "$NAME" | awk 'NR == 1 { print $1 }')
[ -n "$ip" ] || { echo "ABORT: $NAME does not resolve"; exit 1; }
if ip -4 -o addr show | grep -F " $ip/" >/dev/null; then role=main; else role=standby; fi
[ "$role" = main ] || [ "$NAME" = "$CCL" ] || { echo "ABORT: $NAME is $ip, which is not this server"; exit 1; }
echo "server:   $(ip -4 route get 1.1.1.1 | sed -nE 's/.* src ([0-9.]+).*/\1/p') ($([ $role = main ] && echo "has $NAME: the certificate is issued and renewed here" || echo "standby: gets the certificate from the other node"))"
echo "now:      valid until $(openssl x509 -in "$DST/agent.pem" -noout -enddate | cut -d= -f2), issued by $(openssl x509 -in "$DST/agent.pem" -noout -issuer | sed 's/^issuer=//')"

have=$(dpkg-query -W -f='${Status}' certbot 2>/dev/null || true)
if [ "$role" = main ]; then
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
    if [ -e "/etc/letsencrypt/renewal/$LINEAGE.conf" ]; then echo "renewal:  set up already"; else echo "renewal:  none"; fi
fi

if [ "$check" = 1 ]; then
    if [ "$role" = main ]; then
        code=$(curl -s -m 10 -A acme-check -o /dev/null -w '%{http_code}' "http://$NAME/.well-known/acme-challenge/not-there" || true)
        case "$code" in
            404) echo "http:     port 80 answers the challenge itself" ;;
            301) echo "http:     port 80 sends the challenge on to https; the installer changes that" ;;
            *)   echo "http:     port 80 gives $code for the challenge (404 or 301 expected)" ;;
        esac
    fi
    if [ -f "$SHARED/fullchain.pem" ]; then
        echo "shared:   $SHARED has one valid until $(openssl x509 -in "$SHARED/fullchain.pem" -noout -enddate | cut -d= -f2)"
    else
        echo "shared:   nothing in $SHARED yet"
    fi
    echo "--check:  nothing was changed"
    exit 0
fi

ts=$(date +%Y%m%d-%H%M%S)
B=/var/backups/fusionpbx-patches/$ts-sip-tls-certificate
install -d -m 700 "$B"
cp -a "$DST" "$B/cert-dir"
echo "backup:   $B"
printf '# jobs/sip-tls-certificate/install.sh\nSIP_TLS_NAME=%s\nSIP_TLS_GROUP=%s\n' "$NAME" "$GROUP" > "$CONFIG"
chmod 644 "$CONFIG"

if [ "$role" = main ]; then
    # --- 1. certbot -----------------------------------------------------------------
    if [ "$have" != "install ok installed" ]; then
        had_marker=0; [ -e /run/needrestart/unpacked ] && had_marker=1
        NEEDRESTART_SUSPEND=1 DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends \
            -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold certbot </dev/null > "$B/apt.log" 2>&1 \
            || { tail -20 "$B/apt.log"; echo "ABORT: certbot was not installed (log: $B/apt.log)"; exit 1; }
        # needrestart leaves this note for the next apt run when it is suspended
        [ "$had_marker" = 1 ] || rm -f /run/needrestart/unpacked
        echo "certbot:  installed, $(certbot --version 2>&1)"
    fi
    install -o root -g root -m 755 "$HERE/sip-tls-cert.sh" "$TOOL"

    # --- 2. the certificate -----------------------------------------------------------
    # nginx answers the challenge from $SERVED with "alias", which leaves the
    # /.well-known/acme-challenge part out of the file name. certbot always writes
    # below that path, so the last directory of its web root points to $SERVED.
    install -d -m 755 "$SERVED" "$WEBROOT" "$WEBROOT/.well-known"
    link=$WEBROOT/.well-known/acme-challenge
    if [ ! -e "$link" ] && [ ! -L "$link" ]; then ln -s "$SERVED" "$link"; fi
    [ "$(readlink -f "$link")" = "$SERVED" ] || { echo "ABORT: $link is not a link to $SERVED"; exit 1; }

    want=$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n')
    trap 'rm -f "$SERVED/sip-tls-probe"' EXIT
    echo "$want" > "$SERVED/sip-tls-probe"
    chmod 644 "$SERVED/sip-tls-probe"
    # no -L: it must not need port 443
    probe() { curl -s -m 10 -A acme-check "http://$NAME/.well-known/acme-challenge/sip-tls-probe" || true; }
    if [ "$(probe)" != "$want" ] && [ "$NAME" = "$CCL" ] && ! grep -q 'acme-challenge' "$VHOST"; then
        cp -p "$VHOST" "$B/nginx-before.conf"
        python3 -I - "$VHOST" "$NAME" "$SERVED" > "$B/nginx-after.conf" <<'PY' || { echo "ABORT: $VHOST does not look as expected, nginx was not changed"; exit 1; }
import re, sys
path, name, served = sys.argv[1:]
text = open(path).read()
old = re.compile(r'(\n[ \t]*listen 80;\n[ \t]*server_name ' + re.escape(name) + r';\n)[ \t]*return 301 https://\$host\$request_uri;\n')
if len(old.findall(text)) != 1:
    sys.exit(1)
new = '''
    # Let's Encrypt, for the certificate of SIP over TLS (sip-tls-certificate)
    location ^~ /.well-known/acme-challenge/ {
        default_type text/plain;
        alias ''' + served + '''/;
    }

    location / {
        return 301 https://$host$request_uri;
    }
'''
sys.stdout.write(old.sub(lambda m: m.group(1) + new, text))
PY
        cat "$B/nginx-after.conf" > "$VHOST"
        if ! nginx -t > "$B/nginx-test.log" 2>&1; then
            cat "$B/nginx-before.conf" > "$VHOST"
            tail -5 "$B/nginx-test.log"; echo "ABORT: nginx refused the change, the file is as before"; exit 1
        fi
        nginx -s reload 2>/dev/null
        echo "nginx:    port 80 answers the challenge itself now"
        sleep 2
    fi
    [ "$(probe)" = "$want" ] || { echo "ABORT: nginx does not serve the challenge files on port 80"; exit 1; }
    rm -f "$SERVED/sip-tls-probe"
    echo "http:     port 80 serves the challenge files"

    issue() {
        # RSA: every desk phone can do it
        certbot certonly --non-interactive --agree-tos --register-unsafely-without-email \
            --webroot -w "$WEBROOT" -d "$NAME" --cert-name "$LINEAGE" \
            --key-type rsa --rsa-key-size 2048 --deploy-hook "$TOOL publish" "$@"
    }
    if [ ! -e "/etc/letsencrypt/renewal/$LINEAGE.conf" ]; then
        issue --dry-run > "$B/trial.log" 2>&1 || { tail -25 "$B/trial.log"; echo "ABORT: the trial failed, FreeSWITCH was not touched (log: $B/trial.log)"; exit 1; }
        echo "trial:    Let's Encrypt's test server reached and validated this server"
        issue > "$B/issue.log" 2>&1 || { tail -25 "$B/issue.log"; echo "ABORT: no certificate (log: $B/issue.log)"; exit 1; }
    fi
    RENEWED_LINEAGE=/etc/letsencrypt/live/$LINEAGE "$TOOL" publish
else
    install -o root -g root -m 755 "$HERE/sip-tls-cert.sh" "$TOOL"
    if [ ! -f "$SHARED/fullchain.pem" ] && systemctl is-active --quiet fusionpbx-sync.timer; then
        echo "sync:     fetching it from the other node"
        systemctl start fusionpbx-sync.service || true
    fi
    [ -f "$SHARED/fullchain.pem" ] || echo "sync:     nothing has arrived. Run install.sh on the other node first; the sync brings it within 10 minutes and the timer installs it at night"
fi

# --- 3. the timer --------------------------------------------------------------------
install -o root -g root -m 644 "$HERE/sip-tls-cert.service" "$HERE/sip-tls-cert.timer" /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now --quiet sip-tls-cert.timer
echo "timer:    on, next run $(systemctl show sip-tls-cert.timer -p NextElapseUSecRealtime --value)"

# --- 4. FreeSWITCH ---------------------------------------------------------------------
bad=0
"$TOOL" apply || bad=1

if [ "$role" = main ]; then
    if certbot renew --dry-run --cert-name "$LINEAGE" --no-random-sleep-on-renew > "$B/renew-trial.log" 2>&1; then
        echo "renewal:  rehearsed without errors"
    else
        tail -25 "$B/renew-trial.log"; echo "renewal:  the rehearsal FAILED (log: $B/renew-trial.log)"; bad=1
    fi
    systemctl is-active --quiet certbot.timer || { echo "renewal:  certbot.timer is NOT running"; bad=1; }
fi

echo
"$TOOL" status
[ "$bad" = 0 ] || { echo "FINISHED WITH PROBLEMS, see above. Undo: bash $HERE/rollback.sh $B"; exit 1; }
echo "Done.$([ "$NAME" = "$CCL" ] && [ $role = main ] && echo " Next: the same on the other node.")"
echo "Undo: bash $HERE/rollback.sh $B"
