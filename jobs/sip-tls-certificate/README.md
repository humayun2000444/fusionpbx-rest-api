# A trusted certificate for phones on TLS

For the profile `internal-tls` (port 5061, see `../sip-tls`).

| | CCL | BTCL |
|---|---|---|
| Server name phones use | `pbx.cosmocom.net` | `ippbx.alaapcloud.gov.bd` |
| Nodes | .109 (issues, renews) and .105 (gets it by the sync) | one |
| Command | `install.sh` | `install.sh --name ippbx.alaapcloud.gov.bd` |

The text below describes CCL; the differences on BTCL are at the end.
The CCL switch (`iptsp.cosmocom.net`) uses `sip-tls-cert.sh` too, see
`../switch-sip-tls`.

## Why

The profile was installed with a self-signed certificate. Softphones show a
warning ("Issuer untrusted", Zoiper 2026-12-28) and most desk phones refuse to
connect without saying why.

**Why not the `*.cosmocom.net` certificate that nginx uses?** FreeSWITCH runs as
`www-data`, so its key must be readable for `www-data`, the user the web
application runs as. That user cannot read the wildcard key today, and the key
for all of `*.cosmocom.net` should stay that way. This certificate is only for
`pbx.cosmocom.net`. (SIP also does not allow wildcards, RFC 5922 7.2; some
phones are strict about it.)

## What it does

    certbot (on the node that has pbx.cosmocom.net, normally .109)
        issues and renews with Let's Encrypt, about 30 days before the end
      -> sip-tls-cert publish     checks the pair, puts it in /etc/nginx/ssl/sip-tls
      -> fusionpbx-sync           (exists already) copies that to .105 every 10 minutes
      -> sip-tls-cert apply       on both nodes, at 03:30, 04:30 and 05:30 Dhaka time:
                                  gives it to FreeSWITCH when it is a new one

FreeSWITCH reads a certificate only when a profile starts, so `apply` restarts
`internal-tls` (about 2 seconds). Phones on TLS reconnect. It waits while there
is a call on the profile. Phones on 5060, the web phone, trunks, nginx and its
certificate are not touched. If phones would not trust what FreeSWITCH serves
afterwards, the previous certificate goes back by itself.

FreeSWITCH's SIP library sends only the first certificate of `agent.pem`. The
ones between it and the root must be in `cafile.pem`; the script takes care of
that.

Let's Encrypt must reach port 80 of 103.95.96.100 from any country, for the first
certificate and for every renewal; its addresses change. (2026-12-28: blocked in
front of the server, the network team was asked.) Port 80 used to send
everything on to https; the installer lets it answer
`/.well-known/acme-challenge/` itself, so that port 443 need not be open from
abroad. That is one block in `/etc/nginx/sites-available/react-app-ssl.conf`,
which the sync carries to .105.

certbot is registered without an e-mail address (Let's Encrypt stopped sending
expiry mails in 2025). When less than 14 days are left and nothing newer
arrived, `sip-tls-cert.service` fails, so it shows in `systemctl --failed`.

## Install

From the Mac, .109 first:

    git archive origin/master jobs/sip-tls-certificate | ssh <node> 'rm -rf /tmp/sip-tls-src && mkdir /tmp/sip-tls-src && tar -x -C /tmp/sip-tls-src'
    ssh <node> sudo bash /tmp/sip-tls-src/jobs/sip-tls-certificate/install.sh --check
    ssh <node> sudo bash /tmp/sip-tls-src/jobs/sip-tls-certificate/install.sh

If there is a call on TLS at that moment, the certificate is installed the
following night (or: `sudo sip-tls-cert apply --now`).

## Check

    sudo sip-tls-cert status
    journalctl -t sip-tls-cert
    sudo certbot certificates          # on .109
    openssl s_client -connect pbx.cosmocom.net:5061 -servername pbx.cosmocom.net -verify_hostname pbx.cosmocom.net </dev/null | grep 'Verify return'

## After a failover to .105

.105 has the certificate and uses it at once. .109 cannot renew any more, because
Let's Encrypt now reaches .105. If .105 stays the main node for more than a few
weeks, run `install.sh` there again: it sees that it has the address and sets up
certbot. The same on .109 after moving back.

## Undo

    sudo bash rollback.sh /var/backups/fusionpbx-patches/<time>-sip-tls-certificate

(CCL: on .109 first, then on .105.) The self-signed certificate comes back, the
renewal and the timer stop. certbot stays installed.

## BTCL

nginx there already has a Let's Encrypt certificate for the same name
(`../ippbx-certificate`). This one is separate (certbot calls it `sip-tls`), with
its own key, because FreeSWITCH's user must be able to read it; and RSA, because
not every desk phone can do ECDSA. Both renew on their own. certbot is installed,
port 80 is open from abroad and answers the challenge itself: nginx is not
changed. There is no second node.

    ssh <btcl> sudo bash /tmp/sip-tls-src/jobs/sip-tls/install.sh --host ippbx.alaapcloud.gov.bd --ip 114.130.145.82
    ssh <btcl> sudo bash /tmp/sip-tls-src/jobs/sip-tls-certificate/install.sh --name ippbx.alaapcloud.gov.bd

Phones must use the name as server, not 114.130.145.82: the certificate is for
the name.

## Tested (2026-12-28, test VM, FreeSWITCH 1.10.12 like CCL, invented certificates)

A chain of root, second root, intermediate and leaf: a client that checks name
and chain accepts it. Refused: wrong key, wrong name, unknown issuer. Waits
during a call; puts the old one back when the chain arrives broken; works with
FreeSWITCH stopped (standby); fails when 10 days are left; undo. Not tested
before the first installation: Let's Encrypt itself (the installer does a trial
with its test server first).
