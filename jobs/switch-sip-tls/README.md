# SIP over TLS on the CCL switch (fs_master, fs_slave)

For phones and trunks that register on the switch itself, at
`iptsp.cosmocom.net`. Extensions of the PBX use `pbx.cosmocom.net`, see
`../sip-tls`.

| | |
|---|---|
| Server / port | `iptsp.cosmocom.net`, TCP 5061 (TLS 1.2 and 1.3 only) |
| Transport | TLS |
| Media encryption | SRTP on (SDES) |
| User, password | as before |

**SRTP must be on in every phone on port 5061.** Without it a phone can call, but
cannot be called. Port 5060 stays as it is.

Encrypted is the part between the phone and the switch. The part to the operators
is normal SIP and RTP.

## What it changes

| What | Where |
|---|---|
| Profile `internal-tls`, the settings of `internal` with other ports and no trunks | `conf/sip_profiles/internal-tls.xml` |
| Encrypted audio on calls *to* phones on TLS, and only to those | the dial setting in `conf/directory/default.xml` and the `User` context in `conf/dialplan/defaultHelper.xml` and `default.xml` |
| Certificate and key for FreeSWITCH | `/etc/sip-tls/internal-tls` |
| A renewed certificate, at night | `/usr/local/sbin/sip-tls-cert`, `sip-tls-cert.timer` |
| Only with Let's Encrypt: certbot, and nginx answers `/.well-known/acme-challenge/` on port 80 | `/etc/nginx/sites-available/default` |

- On this port every call needs the password. The addresses in the list `domains`
  that may call without one on 5060 may not do so here.
- TelcoREST writes `default.xml` from `defaultHelper.xml`, so both have the change.
- RouteSphere needs no change: it finds the account by its user name and sends the
  call to the context `User`, which looks for the phone on every profile.

## Two servers

`fs-conf-sync` on fs_slave copies `conf/` from fs_master every 5 minutes **and
deletes what fs_master does not have**. So install on fs_master first. Then run it
on fs_slave too: the sync brings the files, but does not start a profile, and a
failover does not start one either.

fs_slave listens on the address of the switch while fs_master has it. A test
connection from fs_slave therefore ends at fs_master; the tool knows that.

After a failover fs_master cannot renew a Let's Encrypt certificate any more. If
fs_slave stays the main server for more than a few weeks, run `install.sh` there
again.

## Install

    for the node 103.95.96.103, then 103.95.96.108:
    git archive origin/master jobs/switch-sip-tls jobs/sip-tls-certificate | ssh telcobright@<node> 'rm -rf /tmp/switch-tls && mkdir /tmp/switch-tls && tar -x -C /tmp/switch-tls'
    ssh telcobright@<node> sudo bash /tmp/switch-tls/jobs/switch-sip-tls/install.sh --check
    ssh telcobright@<node> sudo bash /tmp/switch-tls/jobs/switch-sip-tls/install.sh

If Let's Encrypt cannot reach port 80, it stops and says so. Then either have the
port opened, or start with the certificate of the web site:
`install.sh --web-certificate` (on both servers). That one is for `*.cosmocom.net`:
some desk phones refuse such a certificate, it is renewed by hand, and a copy of
its key goes to FreeSWITCH. When somebody replaces it for nginx, FreeSWITCH gets
the new one the following night. `install.sh` without the option changes to the
other certificate later.

After a change in `internal.xml` run `install.sh` again; it writes
`internal-tls.xml` new. FreeSWITCH uses it when the profile restarts.

## Check

    sudo sip-tls-cert status
    sudo FS_CLI=/usr/local/freeswitch/bin/fs_cli FS_LOG=/usr/local/freeswitch/log/freeswitch.log bash jobs/sip-tls/check.sh
    sudo python3 jobs/switch-sip-tls/conf.py verify

The registration page of the portal lists the profiles in TelcoREST's
`sofia.registration.profiles` (`internal` when not set). Phones on TLS show up there
after it is `internal,internal-tls`.

## Undo

`rollback.sh <backup directory>`, on fs_master first, then on fs_slave. Only the
change itself is taken out; changes made in the portal since then stay.

## Tested

2026-12-29, on a separate FreeSWITCH 1.10.12 with the switch's own profile, dial
settings and `User` context and invented accounts: registration over TLS and UDP,
a wrong password, calls in both directions, an account with a phone on each port,
a busy phone, both certificates, the standby, a renewal and the undo. Not tested:
the switch's own build (1.10.13-dev) and RouteSphere.
