# Boss and secretary: the script behind a screened call

A boss whose calls go to a secretary first (`boss-secretary-create`). The pair makes one row in the domain's dialplan, "Boss-Secretary:
<boss>" (order 295, written by `actions/boss-secretary-dialplan.php`), and that row has up to three parts:

1. A caller on the list of VIPs counts as let through already.
2. A call that was let through goes to `boss-secretary-busy-check.lua`. That is also how it is when the secretary passes a call on: the mark
   `boss_secretary_screened` stays on the caller's leg.
3. Every other call goes to the secretary, with the pair's prefix before the caller's name.

The script looks whether the boss is on a call:

- Yes: the secretary's phone rings, 20 seconds at most, and shows `BUSY <prefix> <caller>`.
- No: the boss's phone rings, 30 seconds at most. When nobody answers, the secretary's rings, 20 seconds at most, and shows
  `NOANSWER <prefix> <caller>`. When the boss refuses the call or has no phone registered, that is so only for a call that the secretary
  had passed on. The call of a VIP ends then.

## Why it is here

The repository had the first version of the script in `actions/`. That one only set a variable and connected nobody: with it a screened call
ended at once. The live servers run this one, and now it is in the repository as it runs there, letter for letter.

RouteSphere does the same by itself in a domain whose row allows it (see `jobs/routesphere-first`, the word `extension`), and leaves the
call to this script when it is not sure. **Whoever changes the script has to change RouteSphere too** (`BossCall` in callflow-pbx).

## What is known to be wrong in it

Nothing of this is repaired here, because it runs on servers that are in use.

- It looks for `<boss>@<domain>` as plain text. Boss `1000` counts as busy when `11000` of the same domain is on a call.
- A phone that only rings or dials counts as busy too.
- A call whose line holds the word `total`, in a caller's name for example, is not seen.
- Of the prefix only the first word arrives, and no prefix at all becomes `Boss:`.
- The pair's `ring_timeout` does nothing when the secretary has an extension in the domain: FusionPBX's row `user_exists` sets the time of
  that extension after it.
- A secretary who dials the boss without a speed dial comes out at her own number, unless she is on the list of VIPs.
- A secretary who is a boss herself does not get a call back that she has passed on and the boss refuses. The call ends then.

## Install

It needs the table `v_boss_secretary` (`actions/SETUP-MIGRATIONS.sql`).

    sudo bash jobs/boss-secretary/install.sh --check    # what it would do
    sudo bash jobs/boss-secretary/install.sh            # do it; names the way back

A server that has this version already says "nothing to do". Nothing has to be restarted, and calls that are up are not touched.

The copy in `app/rest_api/actions/` of a server is the old one, and nothing runs it. `deploy/sync-rest-api.sh` takes it away with
`--retire actions/boss-secretary-busy-check.lua`.

## Undo

    sudo bash jobs/boss-secretary/rollback.sh <folder>
