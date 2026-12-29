# Finished calls stay in FreeSWITCH's memory

A corrected SIP module (`mod_sofia`) for FreeSWITCH 1.10.12, for a PBX with a lot of dialer calls.
In the commands below `$PBX` is the login on that PBX (`user@address`).

## Why

After three weeks with many millions of dialer calls FreeSWITCH had about 2.4 million
finished calls in its SIP memory. Its SIP threads look at every entry once per second. So
each SIP answer came up to 0.7 seconds late (the red "Ping" numbers) and 8 GB of memory
were in use. A restart removes the entries, but they come back when the dialer works again.

The entry of a call is removed with the last event of the call. `mod_sofia` misses that in
these cases:

1. **Two threads at the same moment** (by far the most). The last two events of a finished
   call can be handled by two threads at once. Then each one leaves the entry to the other,
   and nobody removes it. FreeSWITCH starts with one such thread and adds more when more
   than 1000 events wait; a slow database for a few seconds is enough. The extra threads
   stay until the next restart.
2. **Refused before the call really begins**: wrong password, unknown user, too many calls.
   This happens with one thread as well. The first part is known since long:
   https://github.com/signalwire/freeswitch/issues/3312 (still open).
3. **Rare moments**: the last event comes while the hangup is still running; the call ends
   with a redirect that is not followed; the other side asks for a password that the PBX
   does not have; the called party answers and hangs up before the caller is connected.

## What it does

With `sofia-call-leak.patch` the last event of a call removes the entry, exactly once and
only when the hangup is finished.

One answer changes: when the called party answers and hangs up within the same moment, the
caller used to get "200 OK" for a call that was already over, and then silence. Now it gets
a normal refusal (480). Everything else is the same: settings, call records, answers.

Stopping or restarting a single SIP profile is faster too. It waits until every event is
handled, and with the old module it waited in vain for the ones that were lost.

## The ping time of a phone

FreeSWITCH asks a phone regularly whether it is still there (only when "force ping" is set for the
extension, or for all of them in the SIP profile). But it kept only the time of the first three
answers. After that the list of registrations showed the same number for days, over a restart of
FreeSWITCH as well: a phone that was slow once looked slow for ever.

With `sofia-ping-time.patch` every answer counts. After a restart the first one may still be higher,
because FreeSWITCH is busy starting; the next one, 30 seconds later, is right. When a phone becomes
"Unreachable" or "Reachable" is the same as before: that is a separate counter. Do not raise
`sip-user-ping-max` instead: then it takes that many lost pings until a phone counts as unreachable.

| File | |
|---|---|
| `sofia-*.patch` | the two changes |
| `install.sh` | builds the module, tries it with invented calls, puts it in place |
| `restart.sh` | starts FreeSWITCH again, now or at a given time |
| `rollback.sh` | puts the old module back |
| `check.sh` | which module is in use, how many entries there are; only looks |
| `trial.sh` | used by `install.sh` |
| `test/` | the test bench (see below) |

## Install

    git archive origin/master jobs/freeswitch-call-leak \
      | ssh $PBX 'rm -rf /tmp/call-leak && mkdir /tmp/call-leak && tar -x -C /tmp/call-leak'
    ssh -t $PBX sudo bash /tmp/call-leak/jobs/freeswitch-call-leak/install.sh

About two minutes, at any time of the day: nothing is restarted and no call drops. First
it builds the unchanged source and compares the result with the module that FreeSWITCH was
installed with; so only the patches make a difference. The same command brings an earlier
version of this up to date. `--check` does all this without putting the module in place.

The new module counts after a restart of FreeSWITCH. **All calls drop, for about one
minute no calls are possible**. Phones stay registered, but the connections of phones that use TCP
are cut. Most connect again at once; a few announce their old port once more and get no incoming
calls until they register the next time (up to about 90 minutes, or until the phone is restarted).
At night, for example:

    ssh -t $PBX sudo bash /var/backups/freeswitch-call-leak/restart.sh --at 04:00

`--cancel` takes it back, `--now` does it at once. If FreeSWITCH does not come up with the
new module, the script puts the one from before back and starts it again. It also restarts
event_guard, which does not connect again by itself.

## Afterwards

    sudo bash /var/backups/freeswitch-call-leak/check.sh

"SIP entries" stays at a few hundred up to a few thousand. With the old module it only
grows, by thousands per hour while the dialer works and there are extra threads.

`make install` in `/usr/src/freeswitch-1.10.12` or an upgrade of FreeSWITCH brings the old
module back; then run `install.sh` again.

## Undo

    sudo bash /var/backups/freeswitch-call-leak/rollback.sh                # the module from before the last install.sh
    sudo bash /var/backups/freeswitch-call-leak/rollback.sh --original     # or the one that FreeSWITCH was installed with
    sudo bash /var/backups/freeswitch-call-leak/restart.sh --at 04:00

## The test bench

`test/` makes calls of 40 kinds between invented parties: refused, busy, cancelled, answered,
redirected, transferred, wrong password, unknown user, a provider that never answers and so on,
and calls with random answers and hang-ups at random moments. A library with a counter tells
which entries stayed and why. Everything runs in a closed box of its own, without root. Only for
a test machine with the same FreeSWITCH, never for a PBX with customers:

    bash test/prepare.sh                                   # builds in /tmp/call-leak-test
    cd /tmp/call-leak-test && bash go.sh old-4 new-4       # any names from parts/, a minute each

Entries that stayed behind on 2026-12-30, the old module against the new one:

| Calls | Old | New |
|---|---:|---:|
| 2,640: one thread for the events | 160 | 0 |
| 2,640: four threads | 417 | 0 |
| 1,440: incoming calls, four threads | 167 | 0 |
| 480: the database blocked for 7 seconds, before and after | 18 | 0 |
| 2,640: too many calls at the same time | 73 | 0 |
| 2,640: too many calls per second | 342 | 0 |
| 125: silent or dead providers, lost messages | 16 | 0 |
| 1,800: random answers and hang-ups, forced | 755 | 0 |
| 1,800: the same, incoming, forced | 765 | 0 |
| 1,440: calls started by the PBX, forced | 280 | 0 |
| 2,640: all kinds, forced | 1,424 | 0 |
| 2,640: two threads at the same instant, forced | 1,655 | 0 |

"Forced" means short waits at the critical places, so that rare collisions happen all the time.

The ping times, with invented phones whose answer time changes from ping to ping (UDP, TCP, busy,
registering again and again, silent for a while). When a ping arrives, the time that FreeSWITCH
shows is compared with the real one of the ping before:

| | Without the ping patch | With it |
|---|---:|---:|
| right / wrong | 94 / 137 | 233 / 0 |
| the usual 32 seconds until a ping counts as lost | 104 / 160 | 264 / 0 |
| FreeSWITCH started again in between | 68 / 94 | 153 / 5 |

The 5: four times the first ping after the start, once a phone that came back while older pings
were still being given up. The phones become unreachable and reachable again in the same way with
both. 1,000 phones and about 220 pings per second (a few per second are normal) need 13 % of one
processor core instead of 10 %.

Also checked with the new module:

- 14,000 calls, and pings together with calls, with a memory checker (gcc address sanitizer, `asan-*`), forced as well: no
  report. A deliberate fault is reported, so the checker works.
- 4,080 calls at 107 per second with 13 threads: all ended as they should, nothing left behind.
- The call records are the same as with the old module (`old-cdr`, `new-cdr`, `cdrcmp.py`). Only
  where both sides act within the same few milliseconds the counts vary a little from run to run,
  with the old module as well.
- Both SIP profiles restarted while calls run (`new-restart`): back after a few seconds, nothing
  left behind. With the old module the second one needed more than a minute.
- A second, independent review of the patch (by another AI agent, not by a FreeSWITCH developer).
  The mistake it found is corrected and has its own test (`asan-cross`).

Not tried: the load of a real PBX over days. `check.sh` shows how it goes there.

Left as it is, because it is very rare and costs one entry at most, with the old module as well:

- a call that is refused and, within the same few microseconds, also ended from outside (`uuid_kill`);
- the called party answers just when the call is cancelled, and the answer arrives within the
  fraction of a millisecond in which FreeSWITCH finishes the hangup. The call itself is ended
  properly. It needs forced waits to happen (`new-answer-forced`); without them 0 of 1,900 such
  collisions left an entry (`new-answer`).
