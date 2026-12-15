# Call-waiting tone for the caller

## The request (2026-12-15)

"If an extension is in an active call, regardless of inbound or outbound, and
another operator is trying to reach that extension user, that party doesn't
hear a call waiting tone or voice recording."

Before this job, a call to a busy extension was handled like any other: the
PBX sent it to the phone, and the caller heard plain ringing. With call waiting
on, desk phones and softphones beep the busy user; the web phone (Janus)
answers 486 instead. The caller got no sign that the person was on another call.

Mobile networks tell the caller: a message ("the person you are calling is on
another call, please hold"), then a waiting tone, while the callee's phone shows
the waiting call. The network plays this **before answer** (early media), so the
caller is not billed for it. This job does the same on the PBX.

## What happens now

For a call to an extension that is **already on a call** (an answered or held
call, incoming or outgoing; ringing calls don't count):

1. The caller hears, at once and **without the call being answered**, the
   call-waiting tone: a 440 Hz double beep every 3.6 s
   (`sounds/custom/call-waiting-tone.wav`). When a message is installed, it
   plays once first.
2. The extension's phone still gets the call as a waiting call (beep on the
   busy user's phone). They can switch to it.
3. Not picked up: the call ends the way any unanswered call to that extension
   does: voicemail, forward on no answer, etc.

| Piece | Where |
|---|---|
| Dialplan | global `call_waiting_tone`, order **886** (after `busy_announcement` 885, before `local_extension` 890). Runs for calls to a local extension unless its Extension Setting `call_waiting_tone` is `false`. |
| Script | `scripts/app/call_waiting_tone/index.lua` (this folder's `index.lua`). Only sets `ringback`, `transfer_ringback`, `instant_ringback` and `ignore_early_media` for this call; `local_extension` then rings the phone exactly as before. |
| Tone | `sounds/custom/call-waiting-tone.wav` (this folder's file, 57.6 s, looped). |
| Message (optional) | `sounds/custom/call-waiting-message.wav` if one is put in this folder before `install.sh`, or the global `call_waiting_tone_message`, or a per-extension recording path. |

"On a call" is the same check as the busy announcement and the ring group
rollover busy-skip: FreeSWITCH's own channel table (wherever `switch.conf`
puts it: BTCL uses `/dev/shm/core.db`), confirmed live with `uuid_exists`.

## Settings

On for every extension by default.

| Setting | Effect |
|---|---|
| Extension Setting `call_waiting_tone` = `false` (type variable) | Off for that extension |
| Extension Setting `call_waiting_tone` = `/full/path/recording.wav` | That recording plays first, then the tone |
| Global variable `call_waiting_tone` = `false` | Off for the whole PBX (an extension with `true` keeps it) |
| Global variable `call_waiting_tone_outside` | Outside callers, see below. `ring` (default), `early` or `answer` |
| Global variable `call_waiting_tone_message` | Default message for every extension |
| Global variable `call_waiting_tone_file` | Another tone file instead of `call-waiting-tone.wav` |

Global variables are set in the GUI under Advanced → Variables.

## Outside callers (from the carrier, through the SBC)

**BTCL:** sbc1's `PBX` context has `ignore_early_media=true` (since 2026-10-27,
to fix silent ringing: the PBX sometimes answers 183 with no audio). sbc1
therefore throws away anything the PBX plays before answer and plays its own
`rbt_main.wav`. A tone before answer cannot reach an outside caller on BTCL.
The options, global `call_waiting_tone_outside`:

- `ring` (default): unchanged. Outside callers hear sbc1's ringback; the busy
  user still gets the waiting call.
- `answer`: the PBX answers, then plays the tone while the extension rings.
  The outside caller hears it, but **is billed from that moment**, and the
  call counts as answered even if nobody picks up.
- `early`: the same as for internal callers. Only useful where the SBC passes
  the PBX's early media through. On BTCL that would need the sbc1 change.

Doing it the mobile-network way for outside callers (before answer, not
billed) needs sbc1 to pass the PBX's early media through. That affects every
PBX call, so the PBX would first have to send real ringback on all calls.
It's a separate change, not part of this job.

A call that is already answered when it reaches the extension (e.g. from an
IVR) gets the tone whatever the setting: nothing more is billed.

## Not covered

- **Ring groups and queues**: their member legs don't pass `local_extension`.
  Rollover groups skip busy members instead (`jobs/ring-group-rollover-busy`).
- **Phones that reject a second call** (call waiting off in the phone, the
  Janus web phone): the phone answers 486. The caller hears the tone for a
  moment, then the extension's busy handling (forward on busy, voicemail).
- **Extensions with `limit_max` = 1**: `local_extension` rejects their second
  call as USER_BUSY, so the script leaves them alone (22 on BTCL, 25 on CCL on
  2026-12-15; most have 2).
- **Extensions with the busy announcement** on: it handles busy callers itself
  (order 885), so this script skips them.

## Install / check / undo (on each PBX, as root)

Like the other `jobs/` folders, run it from an extracted copy:

```
git archive origin/master jobs/call-waiting-tone | ssh <pbx> 'rm -rf /tmp/rest_api-src && mkdir -p /tmp/rest_api-src && tar -x -C /tmp/rest_api-src'
cd /tmp/rest_api-src/jobs/call-waiting-tone
bash install.sh --check     # what it would do; changes nothing
bash install.sh             # script, tone, dialplan (in that order)
bash rollback.sh            # dialplan removed first, then the script
```

It takes effect on the next call; calls in progress are not touched.

## A message (optional)

Record it, convert to WAV mono 16-bit 8 kHz, save it here as
`call-waiting-message.wav`, run `install.sh` again. Suggested text:

> আপনি যাকে কল করেছেন তিনি এই মুহূর্তে অন্য একটি কলে আছেন। অনুগ্রহ করে লাইনে থাকুন।
>
> The person you are calling is on another call. Please hold.

## Test

1. Put extension A on a call (incoming or outgoing).
2. From extension B, call A. B hears the double beep at once; A's phone shows
   a waiting call. The FreeSWITCH log shows
   `[call_waiting_tone] A@<domain> is on a call; caller hears the call-waiting tone (early media)`.
3. A switches to B's call: they talk. Or A ignores it: B gets A's no-answer
   handling.
4. A not on a call: B hears normal ringing, no log line.
