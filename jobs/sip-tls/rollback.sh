#!/bin/bash
#
# Remove the SIP over TLS profile: stop "internal-tls" in FreeSWITCH (phones
# registered over TLS are unregistered, TLS calls end; nothing else is
# touched), delete the profile rows, clear the sofia.conf cache, and move the
# certificate directory into the backup (not deleted).
#
#   rollback.sh            do it
#   rollback.sh --keep-cert  leave the certificate in place
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
PHP=${PHP:-php}
CONF=${FS_CONF_DIR:-/etc/freeswitch}
PROFILE=internal-tls
FS_CLI=${FS_CLI:-fs_cli}
CERT_DIR=$CONF/tls/$PROFILE
keep=0
[ "${1:-}" = "--keep-cert" ] && keep=1

[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
fs_up() { "$FS_CLI" -x status >/dev/null 2>&1; }

if fs_up && "$FS_CLI" -x "sofia status profile $PROFILE" 2>/dev/null | grep -q "^Name"; then
    "$FS_CLI" -x "sofia profile $PROFILE stop" >/dev/null
    echo "stopped:  $PROFILE"
else
    echo "stopped:  $PROFILE was not running here"
fi

FUSIONPBX_ROOT=${FUSIONPBX_ROOT:-} "$PHP" "$HERE/profile.php" rollback

cache_dir=$(awk -F' *= *' '$1 == "cache.location" { print $2 }' /etc/fusionpbx/config.conf 2>/dev/null || true)
sw=$(fs_up && "$FS_CLI" -x switchname 2>/dev/null | tr -d '\r\n' || true); [ -n "$sw" ] || sw=$(hostname)
rm -f "${cache_dir:-/var/cache/fusionpbx}/configuration.sofia.conf.$sw"

if [ "$keep" = 0 ] && [ -d "$CERT_DIR" ]; then
    ts=$(date +%Y%m%d-%H%M%S)
    B=/var/backups/fusionpbx-patches/$ts-sip-tls-rollback
    mkdir -p "$B" && chmod 700 "$B"
    mv "$CERT_DIR" "$B/cert-dir"
    echo "cert:     moved to $B/cert-dir"
fi
echo "Done. Phones that used TLS must go back to $(hostname -f 2>/dev/null || hostname):5060 (UDP)."
