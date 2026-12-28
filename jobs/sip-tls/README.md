# SIP over TLS for phones (profile `internal-tls`)

## What it is

Phones register to the PBX over plain UDP today (port 5060): anyone on the path
can read the SIP messages (who calls whom) and record the audio. With SIP over
**TLS** the signalling is encrypted, and with **SRTP** the audio is too.

FusionPBX's own profiles already carry TLS settings, but they are switched off
(`internal_ssl_enable=false`, `external_ssl_enable=false`) on CCL and BTCL, with
FreeSWITCH's default self-signed certificate. Turning TLS on in `internal`
needs a profile restart (every phone re-registers, calls on it drop).

This job adds a **separate profile `internal-tls`** that listens on **5061, TLS
only**. It is a copy of `internal` (same extensions, passwords, dialplan,
recording, NAT handling), so a phone can move to TLS by changing three
settings, and every phone on 5060 keeps working exactly as before. Nothing
existing is restarted.

| Piece | Where |
|---|---|
| Profile | `internal-tls` in Advanced → SIP Profiles (rows written by `profile.php`, the same ones SIP Profiles → Copy makes). Differences from `internal`: `tls`/`tls-only` true, `tls-sip-port` 5061, `tls-version` tlsv1.2,tlsv1.3, `tls-cert-dir` below, `tcp-keepalive` 25000 (keeps the phone's TLS connection open through NAT, so calls *to* the phone arrive), `apply-inbound-acl` off (no IP gets in without a password), websocket settings off. |
| Certificate | `/etc/freeswitch/tls/internal-tls/agent.pem` (certificate + key) and `cafile.pem`. Self-signed for testing, or a real one (`--cert/--key`). |
| Firewall | Not changed. CCL already allows TCP 5060–5091; `install.sh` reports whether the port is open. |
| Calls to a TLS phone | The domains' dial string uses `sofia_contact(*/…)`, which finds a registration on any profile: no change needed. |
| Encrypted audio (SRTP) | FreeSWITCH accepts SRTP when the phone offers it, but offers only normal audio on calls *to* the phone, and a phone with SRTP switched on refuses that (SIP 415). Each TLS extension needs the setting `dial-var-rtp_secure_media` (see Test). |

## Install / check / undo (on each PBX node, as root)

```
git archive origin/master jobs/sip-tls | ssh <node> 'rm -rf /tmp/rest_api-src && mkdir -p /tmp/rest_api-src && tar -x -C /tmp/rest_api-src'
cd /tmp/rest_api-src/jobs/sip-tls
bash install.sh --host pbx.cosmocom.net --ip 103.95.96.100 --check   # what it would do; changes nothing
bash install.sh --host pbx.cosmocom.net --ip 103.95.96.100           # certificate, profile, start
bash check.sh                                                         # state of the test (read-only)
bash rollback.sh                                                      # stop + remove the profile
```

**CCL:** run it on **.109** (primary: writes the profile, starts it) and on
**.105** (cold standby, FreeSWITCH not running, database is a replica of .109's:
it only gets the certificate and a fresh cache, so the profile starts with
FreeSWITCH after a failover). `pbx.cosmocom.net` already points to
103.95.96.100.

**BTCL:** the same with BTCL's name/IP, when wanted. BTCL is near its capacity
limit; test on CCL first.

`--port N` picks another TLS port; `--new-cert` replaces an existing
certificate (the profile then restarts: TLS calls drop, nothing else).

## Test

### 1. The server answers TLS

From any computer:

```
openssl s_client -connect pbx.cosmocom.net:5061
```

It shows the certificate (`CN = pbx.cosmocom.net`) and `Protocol: TLSv1.2/1.3`.

### 2. The test extension (FusionPBX GUI)

Accounts → Extensions → the test extension → **Settings** (button at the top,
superadmin only) → Add: type **`param`**, name **`dial-var-rtp_secure_media`**,
value **`mandatory`**, enabled → Save. No spaces in the name.

This makes calls *to* this extension offer encrypted audio, and only that; calls
*from* it are encrypted whenever the phone asks, with or without the setting.
Remove it when the extension goes back to a phone without SRTP: that phone could
not be called any more.

It must be a `param`. A `variable` named `rtp_secure_media` does nothing here:
FreeSWITCH puts an extension's variables on the call only after the offer has
gone out, while its `user/` endpoint adds `dial-var-*` params before
(mod_dptools.c, `user_outgoing_channel`). `optional` offers the audio twice
(encrypted and normal); it was not tested.

### 3. The softphone: MicroSIP (Windows, free)

MicroSIP does not check the certificate, so it works with the self-signed one.
Menu → Add Account:

| Field | Value |
|---|---|
| SIP Server | `pbx.cosmocom.net:5061` |
| Username / Login | the extension number |
| Domain | the tenant domain (e.g. `pbx-pbx-cosmocom.net`) |
| Password | the extension's password |
| Transport | **TLS** |
| Media Encryption | **Optional** (later **Mandatory**) |
| Public Address | Auto |

It should show "Online". Don't register the same extension on another device
for the first tests, so you know which one rings.

(Linphone and most desk phones check the certificate: use them after a real
certificate is installed, see below.)

### 4. Calls

Run `bash check.sh --watch` on .109 during the calls.

| # | Call | Pass when |
|---|---|---|
| 1 | registration | check.sh lists the extension under "registered over TLS" |
| 2 | TLS phone → another extension (UDP phone) | both hear each other |
| 3 | another extension → TLS phone | it rings, both hear each other |
| 4 | TLS phone → a mobile | connects normally, CLI as usual |
| 5 | mobile → the DID → TLS phone | it rings (the PBX reaches the phone over its TLS connection) |
| 6 | a 10-minute call, hold/resume, a transfer | no drop, audio after hold |
| 7 | leave the phone idle 30 min, then call it | it still rings (NAT keepalive) |
| 8 | the CDR and the call recording of these calls | present and playable as usual |

For every call check.sh shows `signalling: tls` and `audio encrypted (SRTP):
yes (AES_256_CM_HMAC_SHA1_80)` (or another suite). A packet capture on port 5061 shows only
encrypted data, no readable SIP.

If a call has no audio, try Media Encryption **Disabled** in MicroSIP: if audio
then works, the problem is SRTP, not TLS.

If calls *to* a phone, or the hang-up, do not arrive: compare `Contact` with
`IP`/`Port` in `sofia status profile <profile> reg`. A computer with a VPN and
STUN on announces the wrong address; switch STUN off in the softphone.

**Tested on CCL 2026-12-28** with Zoiper v2.10.20.18 on Android: rows 1–4
passed, TLS and SRTP (AES-256); the number shown on the mobile was not checked. Zoiper shows a certificate warning
(self-signed) and goes offline when Android stops it in the background. Not
tested yet: rows 5–8, and a phone that offers `AES_CM_128_HMAC_SHA1_80` (most
desk phones) calling a mobile. For those the global dialplan `rtp_has_crypto`
exports `rtp_secure_media=optional`, so the operator is offered encrypted audio
too; Zoiper's suite name does not match that rule.

### 5. Undo

`bash rollback.sh` (on .109, then .105): the profile stops (only TLS phones
are affected), its rows are removed, the certificate is moved to the backup.
Phones go back to `pbx.cosmocom.net:5060`, UDP.

## A real certificate (after the test)

A self-signed certificate is fine for MicroSIP; most other phones want one
they trust. `pbx.cosmocom.net` resolves to the PBX, so a free Let's Encrypt
certificate can be issued for it (for example `certbot certonly --webroot`
through the nginx on port 80, or DNS validation), then:

```
bash install.sh --host pbx.cosmocom.net --cert /etc/letsencrypt/live/pbx.cosmocom.net/fullchain.pem \
                --key /etc/letsencrypt/live/pbx.cosmocom.net/privkey.pem
```

Let's Encrypt certificates last 90 days; a certbot deploy hook running that
command renews it (the TLS profile restarts each time: TLS calls drop, so the
renewal should run at night).

## Notes

- The firewall's SIP scanner filters (string matches on 5060–5091) cannot see
  inside TLS. The TLS port relies on the extension passwords, like 5060 does.
- Don't set `internal_ssl_enable=true` while this profile exists: `internal`
  would also try to open 5061. To move every phone to TLS later, keep using
  this profile (or remove it first).
- The web phone is not affected: it uses its own profile (`webrtc`, behind
  nginx on 7443), which is already encrypted.
- If the portal shows a TLS-registered extension as offline, it reads only the
  `internal` profile's registrations; note it during the test.
