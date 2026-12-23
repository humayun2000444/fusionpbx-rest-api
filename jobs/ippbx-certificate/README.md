# ippbx.alaapcloud.gov.bd: a certificate that renews itself

For the BTCL PBX (114.130.145.82) only.

## Why

The certificate behind the portal's calls and the web phones ends on
2027-01-10, and nothing on the server renewed it: certbot was not reinstalled
when the server was rebuilt on 2026-12-04. The same two files serve ports 443,
7443, 4321 and 3050, so all four would have failed on the same day.

## What it does

    /var/www/acme/.well-known/acme-challenge -> /var/www/dehydrated
                                     certbot writes its challenge files here; nginx
                                     already served that directory over http
    /etc/letsencrypt/renewal/ippbx.alaapcloud.gov.bd.conf
                                     what certbot renews, and how
    /usr/local/sbin/ippbx-cert-deploy
                                     run by certbot after each renewal: checks the
                                     pair, copies it to /etc/nginx/ssl/alaapcloud,
                                     reloads nginx
    certbot.timer                    looks twice a day; renews about 30 days before
                                     the end

No nginx site is changed: they keep reading
`/etc/nginx/ssl/alaapcloud/{fullchain.crt,privkey.key}`. The issuer (Let's
Encrypt) and the key type (EC P-256) are the same as before, so phones and
browsers see no difference. A reload does not drop calls or connections.

certbot is registered with Let's Encrypt without an e-mail address. Let's
Encrypt stopped sending expiry mails in 2025, so an address would not have
warned anybody.

The installer refuses to go on if installing certbot would upgrade or remove any
package, and it keeps needrestart from restarting services. (On 2026-12-09
needrestart restarted Postgres and the CDR importers after a package upgrade, and
CDRs stopped.)

## Install

    git archive origin/master jobs/ippbx-certificate | ssh <box> 'rm -rf /tmp/rest_api-src && mkdir /tmp/rest_api-src && tar -x -C /tmp/rest_api-src'
    sudo bash /tmp/rest_api-src/jobs/ippbx-certificate/install.sh --check
    sudo bash /tmp/rest_api-src/jobs/ippbx-certificate/install.sh

## Check later

    sudo certbot certificates
    systemctl list-timers certbot.timer
    journalctl -t ippbx-cert-deploy
    sudo certbot renew --dry-run --cert-name ippbx.alaapcloud.gov.bd

## Undo

    sudo bash rollback.sh /var/backups/fusionpbx-patches/<time>-ippbx-certificate

puts the previous certificate back and stops the renewal. It refuses once that
certificate has ended.

## Not covered

`siptrunk.alaapcloud.gov.bd` has its own certificate, which ends 2027-03-01 and is
not renewed by anything either.
