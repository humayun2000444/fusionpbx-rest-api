# Daily database backup (CCL)

For the two CCL PBX nodes, .109 (primary) and .105 (standby).

## Why

The daily dump on .105 has been an empty file, for two reasons:

1. `/etc/cron.daily/fusionpbx-backup` had its own copy of the database password. The
   password was changed, the copy was not.
2. With the right password the dump still fails. .105 is a standby: when a change from
   the primary is in the way of a running query, Postgres waits 30 seconds and then
   cancels the query. The dump takes about 3 minutes. Tried on 2026-12-23: "canceling
   statement due to conflict with recovery" after 47 seconds.

Nobody noticed, because the script did not look at the result, and it deleted the
older, good dumps before it made a new one. The good dumps were on .109 only, so
losing that server would have meant losing the backups with it.

## What changes

- `fusionpbx-backup` (new, the same on both nodes) and `fusionpbx-maintenance` (one
  line) read the password from `/etc/fusionpbx/config.conf`.
- A dump is tried up to 3 times, checked, and only then gets its name. Old dumps are
  deleted only after a good one.
- On the standby Postgres gives a query 15 minutes instead of 30 seconds
  (`conf.d/standby-dump.conf`). Changes from the primary are still received and
  stored at once; applying them can wait while the dump runs.
- .105 still packs the FusionPBX files into a .tgz as well, .109 still does not.

## Install, on each node (any order)

    git archive origin/master jobs/db-backup | ssh <node> 'sudo rm -rf /tmp/rest_api-src && mkdir /tmp/rest_api-src && tar -x -C /tmp/rest_api-src'
    sudo bash /tmp/rest_api-src/jobs/db-backup/install.sh --check
    sudo bash /tmp/rest_api-src/jobs/db-backup/install.sh
    sudo /etc/cron.daily/fusionpbx-backup          # on .105: see it work, 3-5 minutes

On .105 Postgres re-reads its configuration (no restart). On .109 it is not reloaded;
the setting means nothing there until that node is the standby.

## Check later

    ls -la /var/backups/fusionpbx/postgresql       about 630 MB a day
    journalctl -t fusionpbx-backup

## Good to know

- **Failover during the dump** (06:25 to about 06:30 UTC): stop the dump before
  promoting .105, or the promotion can wait for it: `sudo pkill pg_dump`.
- `fusionpbx-maintenance` on the standby reports "cannot execute DELETE in a read-only
  transaction". That is right: the primary does that part.
- Restore: `pg_restore`, not `psql`. The files are called .sql but are in pg_dump's
  own format.

## Test

    bash test.sh       on Linux, not as root; works in /tmp only

## Undo

    sudo bash rollback.sh /var/backups/fusionpbx-patches/<time>-db-backup
