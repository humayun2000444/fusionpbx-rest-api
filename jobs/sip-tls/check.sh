#!/bin/bash
#
# The TLS test as it stands right now: is the profile listening, who is
# registered over TLS, and for every call on it whether signalling is TLS and
# the audio is encrypted (SRTP). Read-only.
#
#   check.sh           once
#   check.sh --watch   every 3 s (Ctrl-C to stop)
set -uo pipefail

PROFILE=internal-tls
FS_CLI=${FS_CLI:-fs_cli}
LOG=${FS_LOG:-/var/log/freeswitch/freeswitch.log}

[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }

var() { local v; v=$("$FS_CLI" -x "uuid_getvar $1 $2" 2>/dev/null | tr -d '\r'); [ "$v" = "_undef_" ] && v=; echo "$v"; }

show() {
    echo "== $(date '+%F %T')  profile $PROFILE"
    st=$("$FS_CLI" -x "sofia status profile $PROFILE" 2>/dev/null)
    if ! grep -q "^Name" <<<"$st"; then
        echo "  NOT RUNNING (install.sh starts it)"
        return
    fi
    grep -E "^(TLS-BIND-URL|CALLS-IN|FAILED-CALLS-IN|CALLS-OUT|FAILED-CALLS-OUT|REGISTRATIONS)" <<<"$st" | sed 's/^/  /'

    echo "== registered over TLS"
    "$FS_CLI" -x "sofia status profile $PROFILE reg" 2>/dev/null | awk '
        /^User:/   { u = $2 }
        /^Agent:/  { $1 = ""; a = substr($0, 2) }
        /^Status:/ { $1 = ""; s = substr($0, 2) }
        /^IP:/     { ip = $2 }
        /^Port:/   { printf "  %-40s from %s:%s  %s  [%s]\n", u, ip, $2, a, s; n++ }
        END        { if (!n) print "  nobody" }'

    echo "== calls on TLS now"
    found=0
    while IFS='|' read -r uuid name cid dest codec; do
        found=1
        proto=$(var "$uuid" sip_via_protocol); [ -n "$proto" ] || proto="tls (TLS-only profile)"
        srtp=$(var "$uuid" rtp_secure_media_confirmed); [ -n "$srtp" ] || srtp=false
        suite=$(var "$uuid" rtp_has_crypto)
        other=$(var "$uuid" bridge_uuid); [ -n "$other" ] || other=$(var "$uuid" signal_bond)
        echo "  $name   caller $cid -> $dest"
        echo "     signalling: $proto   audio encrypted (SRTP): $srtp ${suite:+($suite)}   codec: $codec${other:+   other leg: $other}"
    done < <("$FS_CLI" -x "show channels as delim |" 2>/dev/null \
                | awk -F'|' -v p="sofia/$PROFILE/" '$1 ~ /^[0-9a-f-]{36}$/ && index($5, p) == 1 { print $1 "|" $5 "|" $8 "|" $10 "|" $15 }')
    [ "$found" = 1 ] || echo "  none"

    echo "== recent TLS warnings/errors in the log"
    grep -aE "$PROFILE|tls|TLS" "$LOG" 2>/dev/null | grep -aE "\[(ERR|WARNING|CRIT)\]" | tail -5 | cut -c1-220 | sed 's/^/  /'
    true
}

if [ "${1:-}" = "--watch" ]; then
    while true; do clear; show; sleep 3; done
else
    show
fi
