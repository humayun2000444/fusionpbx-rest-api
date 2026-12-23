# Recordings sync and 90-day cleanup (CCL)

For the two CCL PBX nodes, .109 (primary) and .105 (standby).

    recordings-sync.sh          every 10 minutes on both nodes; each pulls from the other
    cleanup-old-recordings.sh   daily at 00:00 UTC on both nodes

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
- Call recordings over 90 days old are not copied, and are deleted on both nodes.
  Uploaded audio is never deleted.
- Folders keep their owner and mode. New ones belong to www-data, so FreeSWITCH can
  record into them after a failover.
- Folders that cannot be read are named in the log, and the prompts are synced
  regardless.
- On the standby the cleanup leaves the database alone: the primary's deletion
  arrives by replication.

## Before installing on .105

**The first cleanup deletes about 24,900 recordings (57 GB) from .105, going back to
18 May 2026.** About 15,300 of them exist nowhere else. Their call records were
deleted long ago, so nothing in the portal or the GUI points to them. If any must be
kept, copy them away first; they cannot be brought back.

## Install, on each node (any order)

    git archive origin/master jobs/recordings-sync | ssh <node> 'sudo rm -rf /tmp/rest_api-src && mkdir /tmp/rest_api-src && tar -x -C /tmp/rest_api-src'
    sudo bash /tmp/rest_api-src/jobs/recordings-sync/install.sh --check
    sudo bash /tmp/rest_api-src/jobs/recordings-sync/install.sh

`--check` counts what the first sync and the first cleanup will do on that node.

## Check later

    tail /var/log/recordings-sync.log        "from 103.95.96.109: 0 new, 1678 completed, 7.6GB", later "up to date"
    tail /var/log/recordings-cleanup.log
    sudo /usr/local/bin/recordings-sync.sh --dry-run

"part of ... could not be read" stays in the log until the cleanup has removed the
old folders, two nights after the installation.

## Settings

`/etc/default/recordings`, if it exists, is read by both scripts. `KEEP_DAYS=120`
there keeps recordings longer. Use the same number on both nodes. Less than 90 is
refused, because customers are told that recordings are kept at least 90 days.

## Test

    bash test.sh       on Linux, not as root; works in /tmp only

## Undo

    sudo bash rollback.sh /var/backups/fusionpbx-patches/<time>-recordings-sync

Recordings the cleanup has deleted do not come back.
