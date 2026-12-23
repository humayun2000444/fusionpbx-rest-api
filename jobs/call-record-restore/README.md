# Call records that were deleted too early (CCL, once)

The e-mail of 18 December 2026 told CCL's customers that 2,028 recordings they had
not downloaded yet would be removed on 1 January. The nightly cleanup of that time
deleted everything after 90 days instead, so by 23 December the call records of 19 to
23 September were gone: 2,638, of which 1,362 with a recording. The audio is still
there, but the portal and the GUI list recordings by their call records.

The database dump of 18 December still has them. `restore.sh` puts them back.

## Use

On the primary (.109), after `jobs/recordings-sync` is installed there:

    sudo bash jobs/call-record-restore/restore.sh             look, changes nothing
    sudo bash jobs/call-record-restore/restore.sh --apply

The daily backup deletes that dump on 24 December at 06:25 UTC (12:25 in Dhaka). To keep
it longer, give it a second name before that:

    sudo ln /var/backups/fusionpbx/postgresql/fusionpbx_pgsql_2026-12-18.sql /var/backups/

## What it does

- It puts back what is in the dump, is older than the oldest call record that is left,
  and is not old enough for the cleanup to take it again. If the old cleanup runs once
  or twice more before the installation, those days come back as well.
- Every column is as it was. Nothing that exists is changed. All or nothing: it is one
  transaction.
- Call records that a customer deleted by hand stay deleted, and those of customers who
  left are not brought back.
- It refuses on the standby (.105 gets the records by replication), and while the old
  cleanup is installed, which would delete them again the same night.
- Afterwards it counts again what the portal and the e-mail show.

On 1 January the new cleanup deletes them, as announced.

## Tested

`bash test.sh`, not as root, on a machine with the PostgreSQL server programs; it makes
its own database in /tmp.

On 2026-12-23 also with the real dumps of .109, in a private database: 2,638 call records
came back identical in all 78 columns, all 1,362 audio files were there, the number of
recordings "not downloaded yet" was 2,028 as in the e-mail, and `--undo` brought back the
state from before.
