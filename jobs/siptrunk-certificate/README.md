# siptrunk.alaapcloud.gov.bd: renew the certificate

For the BTCL PBX (114.130.145.82) only.

## Why

The SIP trunk portal (ports 443 and 5174) has its own Let's Encrypt certificate,
issued on 2026-12-01. It ends on 2027-03-01. The server was rebuilt on 2026-12-04
with the certificate, but without certbot's settings for it, so nothing would have
renewed it. (Asking certbot for a new one does not help: it would store that under
`siptrunk.alaapcloud.gov.bd-0001`, where nginx does not look.)

## What it does

Writes `/etc/letsencrypt/renewal/siptrunk.alaapcloud.gov.bd.conf`. The certificate
and the nginx sites stay as they are. From 30 days before the end, certbot.timer
renews the certificate in place and reloads nginx, which reads it straight from
`/etc/letsencrypt/live`.

It uses the certbot and the Let's Encrypt account that `jobs/ippbx-certificate` set
up, so run that first.

The nginx site `acme-siptrunk` must stay enabled: Let's Encrypt fetches its
challenge file through it.

## Install

    sudo bash jobs/siptrunk-certificate/install.sh --check
    sudo bash jobs/siptrunk-certificate/install.sh

The installer rehearses a renewal, nginx reload included. If the rehearsal fails, it
takes the settings away again.

## Check later

    sudo certbot certificates
    sudo certbot renew --dry-run --cert-name siptrunk.alaapcloud.gov.bd

## Undo

    sudo bash rollback.sh /var/backups/fusionpbx-patches/<time>-siptrunk-certificate
