#!/bin/bash
#
# SIP over TLS for phones, as a separate profile "internal-tls" on port 5061
# (see README.md). The profiles phones use today (internal 5060, external 5080,
# webrtc) are not changed, not restarted, and no call or registration drops.
#
#   install.sh --host pbx.example.com [--ip 1.2.3.4]        self-signed certificate (for testing)
#   install.sh --host pbx.example.com --cert FILE --key FILE a real certificate (fullchain + key)
#   install.sh ... --check     show what it would do, change nothing
#   install.sh ... --new-cert  replace an existing certificate in the profile's directory
#   install.sh ... --port N    another TLS port (default 5061)
#
#   1. the certificate   -> /etc/freeswitch/tls/internal-tls/{agent.pem,cafile.pem}
#   2. the profile       -> profile.php apply (a copy of internal; on a replica
#                           database it arrives by replication, nothing is written)
#   3. the sofia.conf cache cleared, then "sofia profile internal-tls start"
#      (only where FreeSWITCH is running; a cold standby starts it with FreeSWITCH)
#
# Undo with rollback.sh. Test with check.sh.
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
PHP=${PHP:-php}
CONF=${FS_CONF_DIR:-/etc/freeswitch}
PROFILE=internal-tls
FS_CLI=${FS_CLI:-fs_cli}

host=; ip=; cert=; key=; port=5061; check=0; newcert=0
usage() { sed -n '2,20p' "$0"; exit 2; }
while [ $# -gt 0 ]; do
    case "$1" in
        --host) shift; host=${1:-} ;;
        --ip) shift; ip=${1:-} ;;
        --cert) shift; cert=${1:-} ;;
        --key) shift; key=${1:-} ;;
        --port) shift; port=${1:-} ;;
        --check) check=1 ;;
        --new-cert) newcert=1 ;;
        *) usage ;;
    esac
    shift
done

[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
[ -n "$host" ] || { echo "--host is required (the name phones use, e.g. pbx.cosmocom.net)"; exit 2; }
[[ "$host" =~ ^[A-Za-z0-9.-]+$ ]] || { echo "bad --host $host"; exit 2; }
[ -z "$ip" ] || [[ "$ip" =~ ^[0-9.]+$ ]] || { echo "bad --ip $ip"; exit 2; }
[[ "$port" =~ ^[0-9]+$ ]] || { echo "bad --port $port"; exit 2; }
if [ -n "$cert$key" ]; then
    [ -f "$cert" ] && [ -f "$key" ] || { echo "--cert and --key must both be files"; exit 2; }
fi
[ -d "$CONF" ] || { echo "no FreeSWITCH conf dir $CONF (set FS_CONF_DIR?)"; exit 2; }

CERT_DIR=$CONF/tls/$PROFILE
P() { FUSIONPBX_ROOT=${FUSIONPBX_ROOT:-} "$PHP" "$HERE/profile.php" "$@" --port "$port" --cert-dir "$CERT_DIR"; }
fs_up() { "$FS_CLI" -x status >/dev/null 2>&1; }

# the user FreeSWITCH reads its files as (www-data on FusionPBX)
fs_user=$(ps -o user= -C freeswitch 2>/dev/null | head -1 || true)
[ -n "$fs_user" ] || fs_user=$(stat -c %U "$CONF")
fs_group=$(id -gn "$fs_user")

echo "host:     $(hostname)   FreeSWITCH: $(fs_up && echo running || echo 'not running')   database: $(P role)"

# --- 1. the certificate --------------------------------------------------------
cert_action=keep
if [ -n "$cert" ]; then
    cert_action=install-given
elif [ ! -f "$CERT_DIR/agent.pem" ]; then
    cert_action=self-signed
elif [ "$newcert" = 1 ]; then
    cert_action=self-signed
fi
if [ -f "$CERT_DIR/agent.pem" ]; then
    echo "cert now: $(openssl x509 -in "$CERT_DIR/agent.pem" -noout -subject -enddate 2>/dev/null | tr '\n' ' ')"
fi
echo "cert:     $CERT_DIR -> $cert_action"

# --- the firewall: report only ----------------------------------------------------
fw_ok() {
    iptables -S INPUT 2>/dev/null | awk -v p="$port" '
        /^-P INPUT ACCEPT/ { ok = 1 }
        /-j ACCEPT/ && /-p tcp/ && !/-s / {
            for (i = 1; i <= NF; i++) if ($i == "--dport" || $i == "--dports") {
                n = split($(i + 1), parts, ",")
                for (j = 1; j <= n; j++) { m = split(parts[j], r, ":"); lo = r[1]; hi = (m > 1 ? r[2] : r[1]); if (p + 0 >= lo + 0 && p + 0 <= hi + 0) ok = 1 }
            }
        }
        END { exit ok ? 0 : 1 }'
}
if fw_ok; then
    echo "firewall: tcp $port is allowed"
else
    echo "firewall: tcp $port is NOT allowed by an INPUT rule. Phones cannot reach it until it is, e.g.:"
    echo "          iptables -I INPUT -p tcp --dport $port -j ACCEPT && netfilter-persistent save"
fi

if [ "$check" = 1 ]; then
    echo; echo "--check: profile:"
    P plan
    exit 0
fi

ts=$(date +%Y%m%d-%H%M%S)
B=/var/backups/fusionpbx-patches/$ts-sip-tls
mkdir -p "$B" && chmod 700 "$B"
echo "backup:   $B"

if [ "$cert_action" != keep ]; then
    T=$(mktemp -d); chmod 700 "$T"
    trap 'rm -rf "$T"' EXIT
    if [ "$cert_action" = self-signed ]; then
        san="DNS:$host"; [ -n "$ip" ] && san="$san,IP:$ip"
        openssl req -x509 -newkey rsa:2048 -nodes -sha256 -days 825 -subj "/CN=$host" \
            -addext "subjectAltName=$san" -addext "extendedKeyUsage=serverAuth" \
            -keyout "$T/key.pem" -out "$T/cert.pem" 2>/dev/null
        cp "$T/cert.pem" "$T/cafile.pem"
    else
        # the key must belong to the certificate
        a=$(openssl x509 -in "$cert" -noout -pubkey | sha256sum); b=$(openssl pkey -in "$key" -pubout | sha256sum)
        [ "$a" = "$b" ] || { echo "ABORT: --key does not belong to --cert"; exit 1; }
        cp "$cert" "$T/cert.pem"; cp "$key" "$T/key.pem"; cp "$cert" "$T/cafile.pem"
    fi
    cat "$T/cert.pem" "$T/key.pem" > "$T/agent.pem"
    [ -d "$CERT_DIR" ] && cp -a "$CERT_DIR" "$B/cert-dir"
    install -d -o "$fs_user" -g "$fs_group" -m 750 "$CERT_DIR"
    install -o "$fs_user" -g "$fs_group" -m 640 "$T/agent.pem" "$CERT_DIR/.agent.pem.new"
    install -o "$fs_user" -g "$fs_group" -m 640 "$T/cafile.pem" "$CERT_DIR/.cafile.pem.new"
    mv -f "$CERT_DIR/.agent.pem.new" "$CERT_DIR/agent.pem"
    mv -f "$CERT_DIR/.cafile.pem.new" "$CERT_DIR/cafile.pem"
    echo "cert:     installed: $(openssl x509 -in "$CERT_DIR/agent.pem" -noout -subject -enddate | tr '\n' ' ')"
fi

# --- 2. the profile ------------------------------------------------------------
P apply

# the cache file too: the FusionPBX cache class cannot clear it while FreeSWITCH is down
cache_dir=$(awk -F' *= *' '$1 == "cache.location" { print $2 }' /etc/fusionpbx/config.conf 2>/dev/null || true)
cache_method=$(awk -F' *= *' '$1 == "cache.method" { print $2 }' /etc/fusionpbx/config.conf 2>/dev/null || true)
if [ "${cache_method:-file}" = file ]; then
    sw=$(fs_up && "$FS_CLI" -x switchname 2>/dev/null | tr -d '\r\n' || true); [ -n "$sw" ] || sw=$(hostname)
    rm -f "${cache_dir:-/var/cache/fusionpbx}/configuration.sofia.conf.$sw"
fi

# --- 3. start it ----------------------------------------------------------------
if ! fs_up; then
    echo "start:    FreeSWITCH is not running here; the profile starts with it"
    exit 0
fi
if "$FS_CLI" -x "sofia status profile $PROFILE" 2>/dev/null | grep -q "^Name"; then
    if [ "$cert_action" != keep ]; then
        echo "start:    $PROFILE is running; restarting it for the new certificate (drops TLS calls only)"
        "$FS_CLI" -x "sofia profile $PROFILE restart" >/dev/null
    else
        echo "start:    $PROFILE already running"
    fi
else
    "$FS_CLI" -x "sofia profile $PROFILE start" >/dev/null
fi
for i in 1 2 3 4 5 6 7 8 9 10; do
    "$FS_CLI" -x "sofia status profile $PROFILE" 2>/dev/null | grep -q "^TLS-BIND-URL" && break
    sleep 1
done
"$FS_CLI" -x "sofia status profile $PROFILE" | grep -E "^(Name|BIND-URL|TLS-BIND-URL)" || {
    echo "WARNING: $PROFILE did not start. Look at the FreeSWITCH log:"
    grep -h "$PROFILE" /var/log/freeswitch/freeswitch.log 2>/dev/null | tail -8
    exit 1
}
bind=$("$FS_CLI" -x "sofia status profile $PROFILE" | awk '/^TLS-BIND-URL/ { print $2 }' | sed -E 's/^sips?:[^@]*@//; s/;.*//')
echo "listen:   $(ss -ltn | awk -v p=":$port" '$4 ~ p"$" { print $4 }' | tr '\n' ' ')"
echo "TLS test: openssl s_client -connect $bind"
timeout 6 openssl s_client -connect "$bind" -servername "$host" </dev/null 2>/dev/null \
    | grep -E "^(subject=|issuer=)|Protocol *:|Cipher *:|New, TLS" | head -5 || true

echo
echo "Done. Next (README.md, 'Test'):"
echo "  - the test extension: Settings -> param dial-var-rtp_secure_media = mandatory (SRTP on calls to it)"
echo "  - the softphone: server $host:$port, transport TLS, media encryption SRTP"
echo "  - while testing: bash $HERE/check.sh"
echo "Undo: bash $HERE/rollback.sh"
