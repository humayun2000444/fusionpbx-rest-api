#!/bin/bash
#
# SIP over TLS (port 5061) with encrypted audio on the CCL switch, for phones and
# trunks that register at iptsp.cosmocom.net (see README.md).
# On fs_master first, then on fs_slave.
#
#   install.sh --check             show the state and what would be done; changes nothing
#   install.sh                     do it, with a certificate of its own from Let's
#                                  Encrypt that renews itself. Needs port 80 of the
#                                  switch address open from all countries
#   install.sh --web-certificate   do it with the certificate the web site uses now
#                                  (*.cosmocom.net). Later, run install.sh without this
#                                  option to change to the other one
#
# On the server that has the switch address (normally fs_master):
#   1. the certificate. For Let's Encrypt: certbot from the Debian archive, only if
#      that upgrades and removes nothing, and nginx answers
#      /.well-known/acme-challenge/ on port 80 (reload, no restart)
#   2. the profile internal-tls and the dial settings (conf.py)
#   3. reloadxml, and only the new profile starts
# On the other server: fs-conf-sync and nginx-conf-sync bring the files; this starts
# the profile, because a failover starts nothing.
# On both: /usr/local/sbin/sip-tls-cert and its timer give FreeSWITCH a renewed
# certificate at night.
#
# The profile internal (port 5060), its phones and calls, the trunks to the
# operators and RouteSphere are not restarted. Undo with rollback.sh.
set -euo pipefail
# "| grep -q" stops reading at the first match; with pipefail that is an error when the
# other side has more to say (ss on fs_master: 1,586 lines). So: grep ... >/dev/null

HERE=$(cd "$(dirname "$(readlink -f "$0")")" && pwd)
NAME=${SIP_TLS_NAME:-iptsp.cosmocom.net}
FS=${FS_BASE:-/usr/local/freeswitch}
export FS_CLI=${FS_CLI:-$FS/bin/fs_cli} FS_CONF=${FS_CONF:-$FS/conf}
export SIP_TLS_DST=${SIP_TLS_DST:-/etc/sip-tls/internal-tls}
export PYTHONDONTWRITEBYTECODE=1
FS_USER=${FS_USER:-freeswitch}
GROUP=${SIP_TLS_GROUP:-telcobright}           # fs_slave reads /etc/nginx as this user
PROFILE=internal-tls
PORT=5061
LINEAGE=sip-tls
CONFIG=/etc/default/sip-tls-cert
TOOL=/usr/local/sbin/sip-tls-cert
SHARED=/etc/nginx/ssl/sip-tls
WEB_CERT=${WEB_CERT:-/etc/nginx/ssl/STAR_cosmocom_net.crt}
WEB_KEY=${WEB_KEY:-/etc/nginx/ssl/cosmocom.net_privatekey.key}
WEBROOT=/var/www/acme
VHOST=/etc/nginx/sites-available/default      # has the port 80 server of $NAME
SYNC="fs-conf-sync nginx-conf-sync"

check=0 web=0
while [ $# -gt 0 ]; do
    case "$1" in
        --check) check=1 ;;
        --web-certificate) web=1 ;;
        *) sed -n '2,29p' "$0"; exit 2 ;;
    esac
    shift
done
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
abort() { echo "ABORT:    $*"; exit 1; }
cli() { timeout 10 "$FS_CLI" -x "$1" 2>/dev/null || true; }
running() { cli "sofia status" | awk -v p="$1" '$1 == p && $2 == "profile" { print $4 }'; }
until_of() { openssl x509 -in "$1" -noout -enddate | cut -d= -f2; }

# --- the state ------------------------------------------------------------------------
ip=$(getent ahostsv4 "$NAME" | awk 'NR == 1 { print $1 }')
[ -n "$ip" ] || abort "$NAME does not resolve"
if ip -4 -o addr show | grep -F " $ip/" >/dev/null; then role=main; else role=standby; fi
echo "server:   $(hostname -I | awk '{ print $1 }'), $([ $role = main ] && echo "has $ip ($NAME) now" || echo "standby: $ip ($NAME) is on the other server")"
[ -f "$FS_CONF/sip_profiles/internal.xml" ] || abort "this is not a switch: no $FS_CONF/sip_profiles/internal.xml"
id "$FS_USER" >/dev/null 2>&1 || abort "there is no user $FS_USER"
[ "$(running internal)" = RUNNING ] || abort "FreeSWITCH does not answer, or its profile internal is not running"
[ "$role" = main ] || [ "$(sysctl -n net.ipv4.ip_nonlocal_bind)" = 1 ] || abort "ip_nonlocal_bind is off, the profile could not listen here"
regs=$(cli "show registrations count" | awk 'NF { print $1; exit }')
echo "now:      internal is running, ${regs:-?} registrations, $(cli "show channels count" | awk 'NF { print $1; exit }') channels; $PROFILE: $(running $PROFILE | grep . || echo "not there")"
if [ -z "$(running $PROFILE)" ] && ss -Hltn | grep -E "[.:*\]]$PORT " >/dev/null; then abort "something else listens on port $PORT: $(ss -Hltnp | grep -E "[.:*\]]$PORT ")"; fi

synced=1
if [ "$role" = standby ]; then
    for t in $SYNC; do
        systemctl is-active --quiet "$t.timer" || { echo "sync:     $t.timer is not running here"; synced=0; }
    done
    [ "$synced" = 1 ] || abort "this server does not follow the other one, so it would get only half of the change"
fi

renewal=/etc/letsencrypt/renewal/$LINEAGE.conf
have=
if [ "$web" = 0 ] && [ "$role" = main ]; then
    have=$(dpkg-query -W -f='${Status}' certbot 2>/dev/null || true)
    if [ "$have" != "install ok installed" ]; then
        plan=$(apt-get -s install --no-install-recommends certbot 2>/dev/null | grep -E '^(Inst|Remv) ' || true)
        [ -n "$plan" ] || abort "apt cannot install certbot"
        # "Inst name [old] (new ...)" is an upgrade
        if grep -qE '^Remv |^Inst [^ ]+ \[' <<< "$plan"; then
            echo "$plan"; abort "installing certbot would also upgrade or remove packages"
        fi
        echo "certbot:  not installed; adds $(awk '{ print $2 }' <<< "$plan" | tr '\n' ' ')"
    fi
fi
web_ok() {
    [ -r "$WEB_CERT" ] && [ -r "$WEB_KEY" ] \
        && openssl x509 -in "$WEB_CERT" -noout -checkhost "$NAME" | grep "does match" >/dev/null
}

if [ "$check" = 1 ]; then
    if web_ok; then echo "web cert: $WEB_CERT is for $NAME too, valid until $(until_of "$WEB_CERT")"; fi
    if [ -f "$SHARED/fullchain.pem" ]; then echo "own cert: $SHARED, valid until $(until_of "$SHARED/fullchain.pem")"; else echo "own cert: none yet"; fi
    if [ "$role" = main ]; then
        python3 "$HERE/conf.py" plan
    else
        python3 "$HERE/conf.py" status || echo "          (normal when install.sh has not run on the other server yet)"
    fi
    echo "--check:  nothing was changed"
    exit 0
fi

# --- on the standby: the files from the other server --------------------------------------
if [ "$role" = standby ]; then
    if ! python3 "$HERE/conf.py" status >/dev/null || { [ "$web" = 0 ] && [ ! -f "$SHARED/fullchain.pem" ]; }; then
        echo "sync:     fetching the files from the other server"
        for t in $SYNC; do systemctl start "$t.service" || true; done
    fi
    python3 "$HERE/conf.py" status || abort "the files have not arrived. Run install.sh on the other server first"
    if [ "$web" = 0 ] && [ ! -f "$SHARED/fullchain.pem" ]; then
        abort "there is no certificate in $SHARED. Use the same option as on the other server"
    fi
else
    python3 "$HERE/conf.py" plan >/dev/null || { python3 "$HERE/conf.py" plan; exit 1; }
fi
[ "$web" = 0 ] || web_ok || abort "$WEB_CERT cannot be used for $NAME"

ts=$(date +%Y%m%d-%H%M%S)
B=/var/backups/switch-sip-tls/$ts
install -d -m 700 /var/backups/switch-sip-tls "$B"
for f in sip_profiles/internal.xml sip_profiles/$PROFILE.xml directory/default.xml dialplan/defaultHelper.xml dialplan/default.xml; do
    if [ -f "$FS_CONF/$f" ]; then install -d "$B/conf/$(dirname "$f")"; cp -p "$FS_CONF/$f" "$B/conf/$f"; fi
done
[ ! -d "$SIP_TLS_DST" ] || cp -a "$SIP_TLS_DST" "$B/cert-dir"
[ ! -f "$CONFIG" ] || cp -p "$CONFIG" "$B/sip-tls-cert.default"
echo "backup:   $B"
finished=0
trap '[ "$finished" = 1 ] || { echo; echo "STOPPED before the end. Phones on 5060 are not affected."; echo "Run it again, or undo with: bash $HERE/rollback.sh $B"; }' EXIT
install -o root -g root -m 755 "$HERE/../sip-tls-certificate/sip-tls-cert.sh" "$TOOL"

# --- 1. the certificate -------------------------------------------------------------------
write_config() {   # certificate key
    printf '%s\n' "# jobs/switch-sip-tls/install.sh" "SIP_TLS_NAME=$NAME" "SIP_TLS_GROUP=$GROUP" \
        "SIP_TLS_DST=$SIP_TLS_DST" "SIP_TLS_CERT=$1" "SIP_TLS_KEY=$2" "FS_CLI=$FS_CLI" > "$CONFIG"
    chmod 644 "$CONFIG"
}
if [ "$web" = 1 ]; then
    write_config "$WEB_CERT" "$WEB_KEY"
    echo "cert:     the one of the web site, valid until $(until_of "$WEB_CERT")"
elif [ "$role" = main ] && [ ! -e "$renewal" ]; then
    if [ "$have" != "install ok installed" ]; then
        NEEDRESTART_SUSPEND=1 DEBIAN_FRONTEND=noninteractive apt-get install -y -q --no-install-recommends \
            -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold certbot </dev/null > "$B/apt.log" 2>&1 \
            || { tail -20 "$B/apt.log"; abort "certbot was not installed (log: $B/apt.log)"; }
        echo "certbot:  installed, $(certbot --version 2>&1)"
    fi
    install -d -m 755 "$WEBROOT" "$WEBROOT/.well-known" "$WEBROOT/.well-known/acme-challenge"
    if ! grep -q 'acme-challenge' "$VHOST"; then
        cp -p "$VHOST" "$B/nginx-before.conf"
        python3 -I - "$VHOST" "$NAME" "$WEBROOT" > "$B/nginx-after.conf" <<'PY' || abort "$VHOST does not look as expected, nginx was not changed"
import re, sys
path, name, root = sys.argv[1:]
text = open(path).read()
old = re.compile(r'(\n[ \t]*listen 80 default_server;\n(?:[ \t]*(?:listen [^\n]*)?\n)*[ \t]*server_name ' + re.escape(name) + r';\n)')
if len(old.findall(text)) != 1:
    sys.exit(1)
new = '''
	# Let's Encrypt, for the certificate of SIP over TLS (switch-sip-tls)
	location ^~ /.well-known/acme-challenge/ {
		default_type text/plain;
		root ''' + root + ''';
	}
'''
sys.stdout.write(old.sub(lambda m: m.group(1) + new, text))
PY
        cat "$B/nginx-after.conf" > "$VHOST"
        if ! nginx -t > "$B/nginx-test.log" 2>&1; then
            cat "$B/nginx-before.conf" > "$VHOST"
            tail -5 "$B/nginx-test.log"; abort "nginx refused the change, the file is as before"
        fi
        nginx -s reload 2>/dev/null
        sleep 2
    fi
    want=$(od -An -N8 -tx1 /dev/urandom | tr -d ' \n')
    probe=$WEBROOT/.well-known/acme-challenge/sip-tls-probe
    echo "$want" > "$probe"; chmod 644 "$probe"
    got=$(curl -s -m 10 -A acme-check "http://$NAME/.well-known/acme-challenge/sip-tls-probe" || true)
    rm -f "$probe"
    [ "$got" = "$want" ] || abort "nginx does not serve the challenge files on port 80"
    echo "nginx:    answers Let's Encrypt on port 80"
    # RSA: every desk phone can do it
    issue() {
        certbot certonly --non-interactive --agree-tos --register-unsafely-without-email \
            --webroot -w "$WEBROOT" -d "$NAME" --cert-name "$LINEAGE" \
            --key-type rsa --rsa-key-size 2048 --deploy-hook "$TOOL publish" "$@"
    }
    if ! issue --dry-run > "$B/trial.log" 2>&1; then
        tail -15 "$B/trial.log"
        echo "ABORT:    Let's Encrypt could not check this server. If it says timeout, port 80 of $ip is"
        echo "          not open from abroad: ask the network team. FreeSWITCH was not touched."
        echo "          To start now with the certificate of the web site: install.sh --web-certificate"
        exit 1
    fi
    echo "trial:    Let's Encrypt's test server reached and validated this server"
    write_config "$SHARED/fullchain.pem" "$SHARED/privkey.pem"      # certbot's hook reads it
    if ! issue > "$B/issue.log" 2>&1; then
        if [ -f "$B/sip-tls-cert.default" ]; then cat "$B/sip-tls-cert.default" > "$CONFIG"; else rm -f "$CONFIG"; fi
        tail -25 "$B/issue.log"; abort "no certificate (log: $B/issue.log)"
    fi
fi
if [ "$web" = 0 ]; then
    write_config "$SHARED/fullchain.pem" "$SHARED/privkey.pem"
    if [ "$role" = main ]; then RENEWED_LINEAGE=/etc/letsencrypt/live/$LINEAGE "$TOOL" publish; fi
fi
install -d -o root -g root -m 755 "$(dirname "$SIP_TLS_DST")"
install -d -o root -g "$FS_USER" -m 750 "$SIP_TLS_DST"
"$TOOL" apply

# --- 2. and 3. FreeSWITCH -------------------------------------------------------------------
if [ "$role" = main ]; then python3 "$HERE/conf.py" apply; fi
cli reloadxml >/dev/null
for i in $(seq 1 30); do
    if ss -Hltn | grep -F " $ip:$PORT " >/dev/null; then break; fi
    if [ $((i % 10)) = 1 ]; then cli "sofia profile $PROFILE start" >/dev/null; fi
    sleep 1
done
ss -Hltn | grep -F " $ip:$PORT " >/dev/null || { cli "sofia status"; abort "$PROFILE does not listen on $ip:$PORT, see $FS/log/freeswitch.log"; }
echo "profile:  $PROFILE listens on $ip:$PORT"

install -o root -g root -m 644 "$HERE/../sip-tls-certificate/sip-tls-cert.service" "$HERE/../sip-tls-certificate/sip-tls-cert.timer" /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now --quiet sip-tls-cert.timer

# --- the check --------------------------------------------------------------------------------
bad=0
[ "$(running internal)" = RUNNING ] || { echo "internal: NOT running"; bad=1; }
echo "internal: $(running internal), $(cli "show registrations count" | awk 'NF { print $1; exit }') registrations (before: ${regs:-?})"
python3 "$HERE/conf.py" status || bad=1
python3 "$HERE/conf.py" verify || bad=1
if [ "$role" = main ]; then
    "$TOOL" status | tee "$B/status.txt"
    grep -q ', trusted;' "$B/status.txt" || { echo "cert:     phones would NOT trust it"; bad=1; }
    if [ "$web" = 0 ]; then
        if certbot renew --dry-run --cert-name "$LINEAGE" --no-random-sleep-on-renew > "$B/renew-trial.log" 2>&1; then
            echo "renewal:  rehearsed without errors"
        else
            tail -25 "$B/renew-trial.log"; echo "renewal:  the rehearsal FAILED"; bad=1
        fi
        systemctl is-active --quiet certbot.timer || { echo "renewal:  certbot.timer is NOT running"; bad=1; }
    fi
else
    "$TOOL" status
fi
finished=1
echo
[ "$bad" = 0 ] || { echo "FINISHED WITH PROBLEMS, see above. Undo: bash $HERE/rollback.sh $B"; exit 1; }
echo "Done.$([ $role = main ] && echo " Next: the same command on the other server.")"
echo "Undo: bash $HERE/rollback.sh $B"
