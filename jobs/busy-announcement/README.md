# Busy announcement

A caller to an extension that is **already on a call** hears a message
instead of a busy tone or a second ringing call, then goes to the extension's
voicemail (when it has one) or is hung up with `USER_BUSY`.

It is **per extension and off by default**. Nothing changes for an extension
until it is turned on, from the portal (Call Forward → Busy announcement) or
in the FusionPBX GUI (Extension → Extension Settings).

## How it works

| Piece | Where |
|---|---|
| Setting | Extension Setting, type `variable`, name `busy_announcement`, value `default` or the full path of one of the domain's recordings. The REST API writes it exactly as the GUI's Extension Settings page does (`actions/busy-announcement-helper.php`). |
| Dialplan | global `busy_announcement`, order **885** (just before `local_extension` at 890). It matches only calls to an extension that has the setting; for every other call it matches nothing. |
| Script | `scripts/app/busy_announcement/index.lua` (this folder's `index.lua`) |
| Default message | `sounds/custom/busy-announcement.wav` (this folder's `busy-announcement.wav`, when present). Until it is installed, "default" plays FreeSWITCH's stock `ivr/ivr-user_busy.wav`. |

For a call to an extension with the setting, the script:

1. Does nothing on the far side of a loopback (ring groups, follow me and the
   dialers dial extensions through `loopback/`; answering that leg would stop
   the ring group or follow me for everyone else).
2. Checks FreeSWITCH's own channel table: is there an **answered or held**
   channel with this user's `presence_id` (`<ext>@<domain>`)? That covers
   calls to the extension from anywhere and calls it made itself, inside or
   outside. A ringing call does not count. A stale row (no live channel) does
   not count.
3. Not on a call: does nothing; the call rings as usual.
4. On a call, and **Forward on Busy** is set: forwards there, as the
   failure handler would (at most once per extension per call, so two
   extensions forwarding to each other cannot loop).
5. Otherwise: answers, plays the message, then sends the caller to the
   extension's voicemail if it has one, else hangs up with `USER_BUSY`.

The call is **answered** to play the message, so the caller is charged for
those few seconds. Early media is not an option on BTCL: sbc1 ignores early
media from the PBX on carrier calls and plays its own ringback instead.

What it does not cover: a ring group or queue still rings a busy member as
before (those never pass through `local_extension`).

## Install / check / undo

`deploy/sync-rest-api.sh` deploys the PHP side (`actions/busy-announcement-helper.php`,
`call-forward-list.php`, `call-forward-update.php`) but not `jobs/` subfolders, so run
this folder from the same extracted copy (`git archive origin/master` →
`/tmp/rest_api-src`), on the PBX, as root, **after** the sync:

```
cd /tmp/rest_api-src/jobs/busy-announcement
bash install.sh --check     # what it would do; changes nothing
bash install.sh             # script, default message (if present), dialplan
bash rollback.sh            # dialplan removed first, then the script
```

`dialplan.php` finds FusionPBX at `/var/www/fusionpbx` (override with `FUSIONPBX_ROOT`).

`php dialplan.php plan|apply|rollback` handles the dialplan on its own.
The dialplan cache is cleared the way the GUI does for a global dialplan.

## The default message

`busy-announcement.wav` in this folder is the message `install.sh` installs.
The current one is **English only** (supplied 2026-11-30 as an MP3, converted
to WAV mono 16-bit 8 kHz, lowered 3 dB so it does not clip after resampling;
4.4 s). To replace it, put a new file here under the same name (WAV, mono,
16-bit, 8 kHz; 16 kHz also works) and run `install.sh` again: it backs up the
installed one first. Suggested text for a Bangla + English version:

> আপনি যাকে কল করেছেন তিনি এই মুহূর্তে অন্য একটি কলে ব্যস্ত আছেন। অনুগ্রহ করে কিছুক্ষণ পর আবার চেষ্টা করুন।
>
> The person you are calling is on another call at the moment. Please try again later.

When the extension has voicemail, its greeting follows the message.
A client can use their own recording instead: upload it under Recordings,
then pick it in the portal.

## Test

1. Turn it on for an extension (portal or GUI).
2. Call out from that extension and stay on the call.
3. Call the extension from another phone: the message plays, then voicemail
   (or the call ends). The CDR shows the call answered with hangup cause
   `USER_BUSY` (or the voicemail), and the FreeSWITCH log a
   `[busy_announcement] ... is on a call; playing ...` line.
4. Hang up the first call and call again: it rings normally.

## Fix 2026-12-14: read the channel table FreeSWITCH actually writes

The busy check opened `sqlite://core` (`<db_dir>/core.db`). BTCL sets
`core-db-name=/dev/shm/core.db` in `switch.conf.xml`, so on BTCL the check
read a file nothing had written since 2026-12-04 and never found anyone busy:
the announcement could not play there. The script now takes `core-db-dsn`, then
`core-db-name`, from `switch.conf.xml` (falling back to `sqlite://core`). It
retries a locked read 5 x 20 ms; if it still can't read, the call goes through
as usual. Same fix and finding as `jobs/ring-group-rollover-busy`. To upgrade,
run `install.sh` again: it replaces its own earlier script.

