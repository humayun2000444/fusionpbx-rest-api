# Speed dial: the script behind `*0` to `*999`

A customer stores a number for a short code, for one extension or for the whole domain (`speed-dial-create`). The first speed dial of a
domain also makes the domain's row "Speed Dial" (order 65). That row runs `speed-dial-lookup.lua`, and the script sends the call on to the
stored number.

- The caller's own speed dial comes before the one of the domain.
- A secretary who calls the own boss this way rings the boss directly. Through the dialplan the call would come back to the secretary.

## What this version changes (2027-01-01)

1. **All other codes of up to three digits work again.** The row comes before FusionPBX's own codes and was the last one for everything from
   `*0` to `*999`. So in every domain that ever had a speed dial, `*97`, `*98`, `*78`, `*72` and the others were answered with 404. Now the
   rows after it count too, and the script leaves a code that is no speed dial to them.
2. **The caller's number and the stored number are checked before they are used.** `speed-dial-create` and `speed-dial-update` accept only a
   number, too.
3. **A caller with a code that does not exist hears it**, when a row of the older kind runs the script. The name of the sound was wrong, so
   there was only silence.

## Install

It needs the tables `v_speed_dials` and `v_boss_secretary` (`actions/SETUP-MIGRATIONS.sql`). In this order:

    sudo bash deploy/sync-rest-api.sh <this repository>            # the API: what it would do
    sudo bash deploy/sync-rest-api.sh <this repository> --apply    # do it
    sudo bash jobs/speed-dial/install.sh --check                   # what it would do
    sudo bash jobs/speed-dial/install.sh                           # the script; names the way back
    sudo php  jobs/speed-dial/rows.php plan                        # the domains with the older row
    sudo php  jobs/speed-dial/rows.php apply                       # renew them; names the way back

Each step alone does no harm: the old script does not mind the new row, and the new script treats an old row as before. The other codes
work again after the last step. Nothing has to be restarted, and calls that are up are not touched.

**A second server whose database is a copy of the first one's** needs all of it too, after the first server. There `rows.php apply` finds the
rows renewed already ("0 to renew") and only clears that server's dialplan caches.

When the speed dials cannot be read, the call ends with an error tone, and no other code runs: nobody knows then what the caller meant.

## Undo

In this order. The API comes last, and only if it has to go back too (the installer named its own `rollback.sh`).

    sudo php  jobs/speed-dial/rows.php rollback <folder>
    sudo bash jobs/speed-dial/rollback.sh <folder>
