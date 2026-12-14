# Ring group Rollover: skip a member who is already on a call

## The problem (pbx-manager.btcliptelephony.gov.bd, 2026-12-06)

"Rollover: 1st extension busy, the next call rings the 1st extension again,
then the 2nd." The client, and the portal's own description, expected a busy
member to be skipped straight away.

Stock FusionPBX `app/ring_groups/index.lua` Rollover bridges the members one at
a time and moves on only when a member's phone **rejects** the call (486 Busy)
or the member's timeout runs out. It never looks at whether the member is on a
call. Most desk phones and softphones have **call waiting** on, so a member who
is on a call accepts the second call (beep or ring) instead of answering busy.
That member then rings for their whole member timeout before the next member is
tried. Every Rollover group on every domain behaves this way.

Members already skipped at once without this patch: phones with call waiting
off, the BTCL web phone (Janus answers 486 when it is on a call), and
unregistered extensions.

## The change

`index.lua` here is the stock script (md5 `f31c7ad193dcd2dd1b108cb554484b04`,
identical on BTCL and CCL .105 on 2026-12-07) with three marked insertions
(`[rollover-skip-busy]`), all inside the Rollover branch:

1. a helper that asks FreeSWITCH's own channel table whether the member has an
   **answered or held** channel (`presence_id` = `<user>@<domain>`), confirmed
   live with `uuid_exists` (a row can outlive its channel). Ringing calls do
   not count. This is the same check the busy announcement uses;
2. before ringing a member that is a local extension: if they are on a call,
   log `[ring group] rollover: <ext>@<domain> is on a call, skipped`, set
   `originate_disposition=USER_BUSY` and go straight to the next member;
3. the matching `end`.

CCL .109 runs an older ring_groups script (md5 `489ce0f9`, 2025-03-16: it
sends ring_ready, has no diversion header and no Enterprise timeout adjust);
its Rollover section is identical to stock. `index-489ce0f9.lua` is that file
with the same three insertions, so those differences stay as they are.
`install.sh` picks the patched file that matches the live script's md5.

### Where the channel table is (fixed 2026-12-14)

FreeSWITCH keeps its channel table where `switch.conf.xml` says:
`core-db-dsn` if set, else `core-db-name`, else `<db_dir>/core.db`. **BTCL sets
`core-db-name=/dev/shm/core.db`.** The first version of this patch (2026-12-07,
md5 `70f5ecd5` / `e756c552`) always opened `sqlite://core`, i.e.
`/var/lib/freeswitch/db/core.db`, which on BTCL nothing had written since
2026-12-04 (0 channels in it, against ~900 live). So no member was ever seen
as busy. pbx-manager live test 2026-12-14 14:27: 439 was on an answered call
and still rang for 11 s.

The helper now reads `switch.conf.xml` once per call and opens the same
database FreeSWITCH writes to. If the table is momentarily locked (BTCL writes
to it constantly), it retries five times, 20 ms apart. If it still can't read
it, it logs `core db busy` and rings the member as usual, as stock would.
Verified read-only inside BTCL FreeSWITCH: DSN `sqlite:///dev/shm/core.db`,
extensions on answered calls report busy and idle ones don't.

`install.sh` upgrades a v1 install in place (it knows both v1 md5s). After that
upgrade, `rollback.sh` with no argument puts **v1** back. To return to stock,
pass the 2026-12-07 backup directory.

Unchanged: Simultaneous, Sequence, Enterprise and Random; external numbers in
a Rollover group (not checked); member order and timeouts. A skipped member
uses up none of the group's Call Timeout. If every member is busy, the
caller goes to the group's timeout destination, as when every phone answers
busy, and the call counts as a missed call.

Switch it off without uninstalling: set the channel variable
`ring_group_rollover_skip_busy=false`, as a domain variable for one tenant or
a global variable for all. Rollover then behaves exactly like stock.

## Install / check / undo (on each PBX, as root)

mod_lua reads the script from disk on every call: nothing to reload, and calls
in progress are not touched.

```
cd /tmp/rest_api-src/jobs/ring-group-rollover-busy   # git archive origin/master, extracted
bash install.sh --check     # shows the live md5 and the diff; changes nothing
bash install.sh             # backs up the live script, installs ours
bash rollback.sh            # puts the newest backup back
```

The installer installs only over a known script (stock, or v1 of this patch). If the live file is
anything else (a local edit), it stops and shows the diff; `--force` replaces
it anyway, after backing it up.

A FusionPBX upgrade that re-copies the switch scripts overwrites this file
without warning. After an upgrade, run `install.sh` again.

## Test

1. Make a Rollover group with members A then B, and an outside number or
   voicemail as the timeout destination.
2. Put A on a call (call out from A and keep talking).
3. Call the group: B rings at once; A's phone does not beep. The FreeSWITCH log
   shows `[ring group] rollover: A@<domain> is on a call, skipped`.
4. Hang up A's call and call the group again: A rings first, as before.
5. Put A and B both on calls: the caller goes to the timeout destination.

## Outside members: caller ID (v3, 2026-12-15)

A ring group member that is an outside number is dialled as its own
`loopback/<number>` leg. Stock sets that leg's caller ID only for an internal
caller (their outbound caller ID) or when the group has its own caller ID. An
**outside** caller ringing an outside member therefore went out as the outside
caller's own number, and the SBC refused it: RouteSphere's strict-DID check
(`INVALID_DID`), the same failure `jobs/forward-caller-id.php` fixes for
forwards.

v3 (marked `[forward-caller-id]`) presents the DID that was called:
`${forward_caller_id_did}` (set by the public `forward-caller-id-did` rule),
else `${caller_destination}` when it is 8+ digits (BTCL). The group's own
caller ID and an internal caller's outbound caller ID still win, as before.
`install.sh` upgrades v1 and v2 in place.

