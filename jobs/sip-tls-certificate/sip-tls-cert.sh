#!/bin/bash
#
# The certificate phones see on the SIP TLS port (profile internal-tls, 5061).
# install.sh puts this at /usr/local/sbin/sip-tls-cert (see README.md). The switch
# (fs_master, fs_slave) uses it too, see ../switch-sip-tls.
#
#   sip-tls-cert status        what is published, installed and served; changes nothing
#   sip-tls-cert publish       certbot runs this after issuing or renewing: checks the new
#                              pair and puts it in /etc/nginx/ssl/sip-tls, from where
#                              fusionpbx-sync takes it to the other node (CCL)
#   sip-tls-cert apply         gives FreeSWITCH the published pair if it has another one.
#                              Waits for a next run while there are calls on the profile
#   sip-tls-cert apply --now   the same, calls or not
#
# FreeSWITCH reads a certificate only when a profile starts, so "apply" restarts
# internal-tls: phones on TLS reconnect, calls on TLS end. Other profiles are not
# touched. If phones would not trust what it serves afterwards, the previous
# files go back.
set -euo pipefail
# "| grep -q" stops reading at the first match; with pipefail that is an error when the
# other side has more to say (ss on fs_master: 1,586 lines). So: grep ... >/dev/null

# written by install.sh: SIP_TLS_NAME and SIP_TLS_GROUP of this server; on the switch
# also where things are
CONFIG=${SIP_TLS_CONFIG:-/etc/default/sip-tls-cert}
[ ! -r "$CONFIG" ] || . "$CONFIG"

LINEAGE=sip-tls          # certbot's name for it; nginx may have its own for the same host
NAME=${SIP_TLS_NAME:-pbx.cosmocom.net}
PROFILE=internal-tls
SHARED=${SIP_TLS_SHARED:-/etc/nginx/ssl/sip-tls}
CERT=${SIP_TLS_CERT:-$SHARED/fullchain.pem}   # the pair to use, normally the published one
KEY=${SIP_TLS_KEY:-$SHARED/privkey.pem}
GROUP=${SIP_TLS_GROUP:-telcobright}          # on CCL the sync reads /etc/nginx as this user
DST=${SIP_TLS_DST:-/etc/freeswitch/tls/$PROFILE}
LOCK=${SIP_TLS_LOCK:-/run/lock/sip-tls-cert.lock}
FS_CLI=${FS_CLI:-fs_cli}

say() { echo "sip-tls-cert: $*"; logger -t sip-tls-cert -- "$*" 2>/dev/null || true; }
fail() { say "ERROR: $*"; exit 1; }

ends() { openssl x509 -in "$1" -noout -enddate | cut -d= -f2; }
print_of() { openssl x509 -noout -fingerprint -sha256 2>/dev/null | cut -d= -f2; }

# where the profile listens; empty when FreeSWITCH or the profile is not running
bind_of() {
    "$FS_CLI" -x "sofia status profile $PROFILE" 2>/dev/null \
        | awk '/^TLS-BIND-URL/ { print $2; exit }' | sed -E 's/^sips?:[^@]*@//; s/;.*//' || true
}
# fs_slave listens on the floating address while fs_master has it. A connection from
# there would end at the other server and show that one's certificate.
here() { ip -4 -o addr show | grep -F " ${1%:*}/" >/dev/null; }
served_on() { timeout 6 openssl s_client -connect "$1" -servername "$NAME" </dev/null 2>/dev/null | print_of || true; }
# the way a phone that checks certificates sees it: name, dates and the whole chain
trusted_on() {
    timeout 6 openssl s_client -connect "$1" -servername "$NAME" -verify_hostname "$NAME" </dev/null 2>/dev/null \
        | grep 'Verify return code: 0 ' >/dev/null
}
calls_on() { "$FS_CLI" -x "show channels as delim |" 2>/dev/null | grep -c "|sofia/$PROFILE/" || true; }

why=
pair_ok() {   # fullchain key
    local a b
    a=$(openssl x509 -in "$1" -noout -pubkey 2>/dev/null) || { why="cannot read $1"; return 1; }
    b=$(openssl pkey -in "$2" -pubout 2>/dev/null) || { why="cannot read $2"; return 1; }
    [ "$a" = "$b" ] || { why="key and certificate do not belong together"; return 1; }
    openssl x509 -in "$1" -noout -checkhost "$NAME" | grep "does match" >/dev/null || { why="the certificate is not for $NAME"; return 1; }
    openssl x509 -in "$1" -noout -checkend 86400 >/dev/null || { why="the certificate ends within a day"; return 1; }
    openssl verify -purpose sslserver -untrusted "$1" "$1" >/dev/null 2>&1 \
        || { why="the certificate does not lead to an authority this server trusts"; return 1; }
}

publish() {
    local src=${RENEWED_LINEAGE:-/etc/letsencrypt/live/$LINEAGE} t
    [ "$(basename "$src")" = "$LINEAGE" ] || return 0        # another certificate, not ours
    pair_ok "$src/fullchain.pem" "$src/privkey.pem" || fail "$src: $why; not published"
    install -d -o root -g "$GROUP" -m 750 "$SHARED"
    # not inside the synced directory: a half-written file must not travel
    t=$(mktemp -d "$(dirname "$(dirname "$SHARED")")/.sip-tls.XXXXXX")
    install -o root -g "$GROUP" -m 640 "$src/privkey.pem" "$t/privkey.pem"
    install -o root -g "$GROUP" -m 640 "$src/fullchain.pem" "$t/fullchain.pem"
    mv -f "$t/privkey.pem" "$t/fullchain.pem" "$SHARED/"
    rmdir "$t"
    say "published, valid until $(ends "$SHARED/fullchain.pem"); FreeSWITCH gets it at the next 'apply' (at night)"
}

put() {   # agent.pem cafile.pem -> $DST
    local owner f
    owner=$(stat -c %U:%G "$DST")
    for f in "$1" "$2"; do
        cp "$f" "$DST/.$(basename "$f").new"
        chown "$owner" "$DST/.$(basename "$f").new"
        chmod 640 "$DST/.$(basename "$f").new"
    done
    mv -f "$DST/.agent.pem.new" "$DST/agent.pem"
    mv -f "$DST/.cafile.pem.new" "$DST/cafile.pem"
}

restart_until_served() {   # fingerprint
    local i b
    b=$(bind_of)
    if [ -n "$b" ] && ! here "$b"; then restart_until_listening "$b"; return; fi
    "$FS_CLI" -x "sofia profile $PROFILE restart" >/dev/null 2>&1 || true
    for i in $(seq 1 45); do
        sleep 1
        b=$(bind_of)
        if [ -n "$b" ] && [ "$(served_on "$b")" = "$1" ]; then return 0; fi
        # FreeSWITCH refuses a restart in the first 10 s of a profile's life
        if [ $((i % 15)) = 0 ]; then
            if [ -n "$b" ]; then "$FS_CLI" -x "sofia profile $PROFILE restart" >/dev/null 2>&1 || true
            else "$FS_CLI" -x "sofia profile $PROFILE start" >/dev/null 2>&1 || true; fi
        fi
    done
    return 1
}

restart_until_listening() {   # address:port
    local i
    listens() { ss -Hltn | grep -F " $1 " >/dev/null; }
    # FreeSWITCH refuses a stop in the first 10 s of a profile's life
    for i in $(seq 1 30); do
        listens "$1" || break
        if [ $((i % 6)) = 1 ]; then "$FS_CLI" -x "sofia profile $PROFILE stop" >/dev/null 2>&1 || true; fi
        sleep 1
    done
    if listens "$1"; then return 1; fi
    sleep 2          # a start while the old one is still going would give two of them
    for i in $(seq 1 30); do
        if [ $((i % 15)) = 1 ]; then "$FS_CLI" -x "sofia profile $PROFILE start" >/dev/null 2>&1 || true; fi
        sleep 1
        if listens "$1" && [ -n "$(bind_of)" ]; then return 0; fi
    done
    return 1
}

work=
apply() {
    local now=0 want have bind served= calls
    [ "${1:-}" = "--now" ] && now=1
    exec 9>"$LOCK"
    flock -w 90 9 || fail "another run is still busy"
    [ -d "$DST" ] || { say "there is no $PROFILE on this server"; return 0; }
    [ -f "$CERT" ] || { say "there is no $CERT yet"; return 0; }
    pair_ok "$CERT" "$KEY" || fail "$CERT: $why; FreeSWITCH keeps what it has"

    want=$(print_of < "$CERT")
    have=
    [ ! -f "$DST/agent.pem" ] || have=$(print_of < "$DST/agent.pem" || true)
    bind=$(bind_of)
    if [ -n "$bind" ]; then
        if here "$bind"; then served=$(served_on "$bind"); else served=$have; fi
    fi
    if [ "$have" = "$want" ] && { [ -z "$bind" ] || [ "$served" = "$want" ]; }; then
        # renewed about 30 days before the end, so this means the renewal is broken
        openssl x509 -in "$DST/agent.pem" -noout -checkend $((14 * 86400)) >/dev/null \
            || fail "the certificate ends on $(ends "$DST/agent.pem") and no newer one arrived"
        say "up to date, valid until $(ends "$DST/agent.pem")"
        return 0
    fi

    if [ -n "$bind" ] && [ "$now" = 0 ] && [ -n "$have" ]; then
        calls=$(calls_on)
        if [ "${calls:-0}" -gt 0 ] && openssl x509 -in "$DST/agent.pem" -noout -checkend $((3 * 86400)) >/dev/null; then
            say "$calls call(s) on TLS now; the new certificate waits for the next run"
            return 0
        fi
    fi

    work=$(mktemp -d)
    trap 'rm -rf "$work"' EXIT
    mkdir "$work/old" "$work/new"
    [ -z "$have" ] || cp "$DST/agent.pem" "$DST/cafile.pem" "$work/old/"
    { cat "$CERT"; echo; cat "$KEY"; } > "$work/new/agent.pem"
    # FreeSWITCH sends only the first certificate of agent.pem. OpenSSL adds the
    # ones between it and the root from cafile.pem; without them phones say
    # "issuer untrusted".
    awk '/BEGIN CERTIFICATE/ { n++ } n > 1' "$CERT" > "$work/new/cafile.pem"
    [ -s "$work/new/cafile.pem" ] || cp "$CERT" "$work/new/cafile.pem"
    put "$work/new/agent.pem" "$work/new/cafile.pem"

    if [ -z "$bind" ]; then
        say "in place, valid until $(ends "$DST/agent.pem"); $PROFILE is not running here and uses it when it starts"
        return 0
    fi
    if restart_until_served "$want"; then
        if ! here "$bind"; then
            say "$PROFILE uses the certificate valid until $(ends "$DST/agent.pem"); phones get it when this server takes over"
            return 0
        fi
    else
        bind=
    fi
    if [ -n "$bind" ] && trusted_on "$(bind_of)"; then
        say "phones now get the certificate valid until $(ends "$DST/agent.pem")"
        return 0
    fi
    [ -n "$have" ] || fail "the certificate did not work: look at 'sofia status profile $PROFILE' and the FreeSWITCH log"
    put "$work/old/agent.pem" "$work/old/cafile.pem"
    if restart_until_served "$have"; then
        fail "phones would not have trusted the new certificate; the previous one is back"
    fi
    fail "the new certificate did not work and $PROFILE does not serve the previous one either: look at 'sofia status profile $PROFILE' and the FreeSWITCH log"
}

status() {
    local b f
    for f in "$CERT" "$DST/agent.pem"; do
        if [ -r "$f" ]; then
            echo "$f: $(openssl x509 -in "$f" -noout -issuer | sed 's/^issuer=//'), until $(ends "$f"), $(print_of < "$f" | cut -c1-23)"
        else
            echo "$f: not there"
        fi
    done
    b=$(bind_of)
    [ -n "$b" ] || { echo "served: $PROFILE is not running here"; return 0; }
    here "$b" || { echo "listening on $b; that address is on the other server now, phones go there"; return 0; }
    echo "served on $b: $(served_on "$b" | cut -c1-23), $(trusted_on "$b" && echo "trusted" || echo "NOT trusted (self-signed, or the chain is incomplete)"); calls on it: $(calls_on)"
}

case "${1:-}" in
    status) status ;;
    publish) publish ;;
    apply) apply "${2:-}" ;;
    *) sed -n '2,20p' "$0"; exit 2 ;;
esac
