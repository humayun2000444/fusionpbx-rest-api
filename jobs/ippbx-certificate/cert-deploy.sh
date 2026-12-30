#!/bin/bash
#
# Puts a new ippbx.alaapcloud.gov.bd certificate where nginx reads it and
# reloads nginx. certbot runs this each time it has issued or renewed it
# (install.sh puts it at /usr/local/sbin/ippbx-cert-deploy).
#
# A reload keeps open connections: web phones stay connected to the old nginx
# workers until they hang up.
set -euo pipefail

NAME=${CERT_NAME:-ippbx.alaapcloud.gov.bd}
DST=${CERT_DST:-/etc/nginx/ssl/alaapcloud}
SRC=${RENEWED_LINEAGE:-/etc/letsencrypt/live/$NAME}

say() { echo "ippbx-cert-deploy: $*"; logger -t ippbx-cert-deploy -- "$*" 2>/dev/null || true; }
fail() { say "ERROR: $*"; exit 1; }

[ "$(basename "$SRC")" = "$NAME" ] || exit 0          # another certificate, not ours

# nginx does not start at all with a key that belongs to another certificate, so
# the pair is checked before it gets there.
cert_pub=$(openssl x509 -in "$SRC/fullchain.pem" -noout -pubkey 2>/dev/null) || fail "cannot read $SRC/fullchain.pem"
key_pub=$(openssl pkey -in "$SRC/privkey.pem" -pubout 2>/dev/null) || fail "cannot read $SRC/privkey.pem"
[ "$cert_pub" = "$key_pub" ] || fail "key and certificate in $SRC do not match; nginx keeps the old pair"
openssl x509 -in "$SRC/fullchain.pem" -noout -checkhost "$NAME" | grep -q "does match" \
    || fail "the certificate in $SRC is not for $NAME; nginx keeps the old pair"
openssl x509 -in "$SRC/fullchain.pem" -noout -checkend 86400 >/dev/null \
    || fail "the certificate in $SRC ends within a day; nginx keeps the old pair"

if cmp -s "$SRC/fullchain.pem" "$DST/fullchain.crt" && cmp -s "$SRC/privkey.pem" "$DST/privkey.key"; then
    say "the files are already in place"
else
    install -d -m 700 "$DST/previous"
    if [ -f "$DST/fullchain.crt" ] && [ -f "$DST/privkey.key" ]; then
        cp -p "$DST/fullchain.crt" "$DST/privkey.key" "$DST/previous/"
    fi
    install -m 600 "$SRC/privkey.pem" "$DST/.privkey.key.new"
    install -m 644 "$SRC/fullchain.pem" "$DST/.fullchain.crt.new"
    mv -f "$DST/.privkey.key.new" "$DST/privkey.key"
    mv -f "$DST/.fullchain.crt.new" "$DST/fullchain.crt"
fi

# The pair is good, so when this fails something else in the nginx configuration
# is broken. The new files stay: the next reload after the repair uses them.
nginx -t -q || fail "nginx does not accept its configuration; not reloaded. The new certificate is in $DST and is used at the next reload"
systemctl reload nginx
say "nginx reloaded: certificate valid until $(openssl x509 -in "$DST/fullchain.crt" -noout -enddate | cut -d= -f2)"
