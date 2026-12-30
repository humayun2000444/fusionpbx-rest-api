# SIP text messages off (or on)

Phones and softphones can send short text messages over SIP (`MESSAGE`). Our
servers do not use them, and what is not used stays closed. The switch is the
setting `enable-chat` in every SIP profile.

There is one script for a FusionPBX server and one for a FreeSWITCH whose SIP
profiles are files (`sip_profiles/*.xml`).

## FusionPBX: `sip-messages.sh`

| Command | What it does |
|---|---|
| `sudo bash sip-messages.sh` | only looks: database, running state, a probe per profile |
| `sudo bash sip-messages.sh --off` | switches text messages off |
| `sudo bash sip-messages.sh --on` | switches them on again |

- Works at once with `sofia profile <name> rescan`: running calls and
  registrations stay, no restart.
- The setting is stored in the database like the GUI does it (Advanced > SIP
  Profiles), so it is still there after a restart or an update.
- Before anything goes live the new configuration is compared with the running
  one. If anything else than `enable-chat` differs, the script puts everything back
  and stops. (Settings that somebody saved in the GUI but never activated would
  otherwise go live by surprise.)
- On a standby node without a running FreeSWITCH only the database is changed. If
  the database there is a read-only copy of the main node, the setting arrives by
  itself and the script says so.
- Backups: `/var/backups/sip-messages/<date-time>/` (only for root, the
  configuration contains gateway passwords).

## Profiles in files: `switch.sh`

| Command | What it does |
|---|---|
| `sudo bash switch.sh` | only looks: files, running state, a probe per profile |
| `sudo bash switch.sh --off` | switches text messages off |
| `sudo bash switch.sh --on` | switches them on again |

- Adds one line to every profile file; every other byte, the owner and the rights
  stay the same. Then reload and rescan: running calls, registrations and gateways
  stay.
- Stops without changing anything if other files were changed but not loaded yet
  (the reload would make them live too), and puts the files back if FreeSWITCH does
  not accept them or if anything else than `enable-chat` would change.
- If a standby copies the files of the master: first the master, then the standby.
  The copy job only reloads the files, the profiles need the script there as well.
- Run it again after adding a new SIP profile.
- Backups of the files: `/var/backups/sip-messages/<date-time>/`.

## Good to know

- Deleting the setting is not enough to switch messages on again: a rescan keeps
  the last value until FreeSWITCH restarts. Use `--on`.
- A phone still gets "202 Accepted" for its message, but the message is thrown away.
- The probe sends one message without a login to each profile: `407` = messages are
  handled after a login, `202` = thrown away at the door.

- `reloadxml` answers `+OK` even when it fails (`+OK [[error near line ...`). Only
  `+OK [Success]` means that the files were loaded.

## Tested

- `sip-messages.sh`: `test/run.sh` (private database and invented data, needs
  PostgreSQL on the test machine, changes nothing there).
- `switch.sh`: with FreeSWITCH 1.10.11 and 1.10.13-dev in a closed network, with
  invented phones and a running call: off, off again, on, another change waiting, a
  broken file, a foreign change in a profile file.
