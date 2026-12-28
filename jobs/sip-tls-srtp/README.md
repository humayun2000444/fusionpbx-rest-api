# Encrypted audio by itself for phones on the TLS port

Needs the TLS port (`../sip-tls`). Once per PBX, for all extensions and domains,
also for new ones.

## Why

A phone with SRTP switched on refuses a call that offers only normal audio (SIP
415). FreeSWITCH offers encrypted audio on calls *to* a phone only when it is told
to. The setting per extension (`dial-var-rtp_secure_media`) must be added by hand,
does not reach ring groups and follow-me (their scripts dial the phone directly),
and makes a normal phone on the same extension unreachable.

## What it does

FusionPBX asks FreeSWITCH for the list of an extension's registered phones:

    sofia/internal/sip:100@...,sofia/internal-tls/sip:100@...;transport=tls

The change puts `[rtp_secure_media_outbound=mandatory]` in front of every phone
on `internal-tls`, and only there. For an extension without such a phone the result
is, letter by letter, the same as before.

| Calls | Where |
|---|---|
| to an extension, from call queues, API calls | the default setting `domain / dial_string` (`dial-string.php`) |
| from ring groups, follow-me | two lines marked `[sip-tls-srtp]` in `../ring-group-rollover-busy/*.lua` and `../follow-me-caller-id/index.lua` |

Good to know:

- **SRTP must be on in every phone that uses port 5061.** A phone on TLS with SRTP
  off can call, but cannot be called any more.
- Up to three TLS phones per extension (`PASSES` in `dial-string.php`).
- Extensions with their own dial string (`v_extensions.dial_string`, none today) are
  not changed.
- The manual setting is not needed any more. Remove it: it would still make a
  normal phone on that extension unreachable. `--check` lists the extensions.
- A FusionPBX upgrade can bring the original ring group and follow-me scripts back;
  run `install.sh` again after one.

## Install

CCL: on .109 first (it has the database), then on .105. BTCL: once.

    git archive origin/master jobs/sip-tls-srtp jobs/ring-group-rollover-busy jobs/follow-me-caller-id \
      | ssh <node> 'rm -rf /tmp/srtp-src && mkdir /tmp/srtp-src && tar -x -C /tmp/srtp-src'
    ssh -t <node> sudo bash /tmp/srtp-src/jobs/sip-tls-srtp/install.sh --check
    ssh -t <node> sudo bash /tmp/srtp-src/jobs/sip-tls-srtp/install.sh

Nothing is restarted and no call drops. Before the change it compares, for every
phone registered at that moment, what would be dialled; afterwards it asks
FreeSWITCH, and puts everything back if the answer is not as expected.

## Undo

    sudo bash rollback.sh /var/backups/fusionpbx-patches/<time>-sip-tls-srtp

## Tested (2026-12-28, separate FreeSWITCH 1.10.12 on the test VM, scripted phones)

- Direct calls and calls from the dialplan to: a normal phone, a TLS phone, both on
  one extension, three TLS phones, two normal phones, nobody registered. TLS phones
  got RTP/SAVP, normal phones the same offer as before; connected calls showed SRTP
  negotiated on the TLS side only.
- The lines of the ring group and follow-me scripts with simultaneous, sequence and
  enterprise.
- On CCL and BTCL, reading only: 161 registered extensions, no difference.
- The installer in a closed copy: check, install, again, undo, wrong answer (goes
  back), not saved, unknown setting, changed script, standby.

Not tested: a real desk phone.
