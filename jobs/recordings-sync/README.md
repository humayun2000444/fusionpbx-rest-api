# Recordings sync and cleanup (CCL)

For the two CCL PBX nodes, .109 (primary) and .105 (standby).

    recordings-sync.sh          every 10 minutes on both nodes; each pulls from the other
    cleanup-old-recordings.sh   daily at 00:00 UTC on both nodes; deletes on the 1st of a month

## Why

Found on 2026-12-23:

- **1,744 recordings on .105 were cut short** (7.8 GB missing). The sync copied a
  file once and never looked at it again, but FreeSWITCH writes a recording during
  the call. Whatever had been written when the sync came by was all .105 ever got.
  After a failover those recordings would have been damaged. .109 was not affected.
- **The 90-day cleanup was undone every day.** It ran on .109 only. .105 still had
  everything since May, and the sync brought it back to .109 within ten minutes.
- **The audio prompts were not synced at all any more.** 63 folders could be read by
  root only, rsync reported that, and the script stopped before it got to the
  prompts. The sync had made those folders itself: it copied owner and mode of
  folders in both directions, also of folders the other node was just creating.

## What changes

- A call recording that is longer on the other node is copied again. A file is never
  replaced by a shorter one. `rsync --update` is not enough: for 3 recordings the
  cut-short copy had the same second as the complete one, and --update would have
  put it in its place on .109.
- Uploaded audio (greetings and so on) is copied when it is missing and otherwise
  left alone, as before. So a greeting that is replaced under the same file name is
  still not updated on the other node.
- Old call recordings and call records are deleted on the 1st of a month: those that
  are then more than 95 days old. See the next section.
- Recordings that the cleanup deletes are not copied back. Uploaded audio is never
  deleted.
- Folders keep their owner and mode. New ones belong to www-data, so FreeSWITCH can
  record into them after a failover.
- Folders that cannot be read are named in the log, and the prompts are synced
  regardless.
- On the standby the cleanup leaves the database alone: the primary's deletion
  arrives by replication.

## Why on the 1st, and not after 90 days

The portal and the monthly e-mail give the customer a date: "Recordings from before
28 September are scheduled for removal on 1 January. If you need to keep these, please
download them before 1 January." The old cleanup did not keep to that: every night it
deleted whatever had passed 90 days. Of the 2,028 recordings that the e-mail of
18 December listed as "not downloaded yet", 1,362 had left the portal by 23 December.

Now the cleanup uses the same date as the portal and the e-mail, which have it from
`lib/retention_rule.php`. Recordings and call records are kept 95 to 126 days.
`jobs/call-record-restore` brings the 1,362 back.

## The old recordings on .105

.105 was never cleaned up: it has call recordings since 18 May 2026. The first cleanup
takes 19,158 of them (45.6 GB, from before 28 August) out of the PBX. 14,244 of those
exist nowhere else, and the PBX has no record that a customer ever downloaded one. So
install.sh sets them aside first, as hard links in

    /var/backups/old-recordings-<time>      readable by root only, takes no extra space

Their call records were deleted long ago, so the portal and the GUI do not show them.
When nobody needs them any more, delete that folder; nothing deletes it by itself.

## Install, on each node (any order)

    git archive origin/master jobs/recordings-sync | ssh <node> 'sudo rm -rf /tmp/rest_api-src && mkdir /tmp/rest_api-src && tar -x -C /tmp/rest_api-src'
    sudo bash /tmp/rest_api-src/jobs/recordings-sync/install.sh --check
    sudo bash /tmp/rest_api-src/jobs/recordings-sync/install.sh

`--check` counts what the first sync and the first cleanup will do on that node.

## Check later

    tail /var/log/recordings-sync.log        "from 103.95.96.109: 0 new, 1678 completed, 7.6GB", later "up to date"
    tail /var/log/recordings-cleanup.log
    sudo /usr/local/bin/recordings-sync.sh --dry-run

"part of ... could not be read" stays in both logs for now: each node has about 60
folders that only root can open. The recordings in them are from before 24 September;
the last of these folders go with the cleanup of 1 January.

## Settings

`/etc/default/recordings`, if it exists, is read by both scripts. `KEEP_DAYS=125`
there keeps recordings 30 days longer than the 95 days that are the default, for
example because a customer has answered the e-mail and needs more time. Use the same
number on both nodes. Less than 90 is refused, because customers are told that
recordings are kept at least 90 days.

## Test

    bash test.sh       on Linux, not as root; works in /tmp only

## Undo

    sudo bash rollback.sh /var/backups/fusionpbx-patches/<time>-recordings-sync

Recordings the cleanup has deleted do not come back into the PBX. Those that were set
aside stay in their folder.
