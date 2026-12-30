# SIP text messages off (or on)

Phones and softphones can send short text messages over SIP (`MESSAGE`). This PBX
does not use them, and what is not used stays closed. The switch is the setting
`enable-chat` in every SIP profile.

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
- On a standby node without a running FreeSWITCH only the database is changed.
- Backups: `/var/backups/sip-messages/<date-time>/` (only for root, the
  configuration contains gateway passwords).

**Good to know**

- Deleting the setting is not enough to switch messages on again: a rescan keeps
  the last value until FreeSWITCH restarts. Use `--on`.
- A phone still gets "202 Accepted" for its message, but the message is thrown away.
- The probe sends one message without a login to each profile: `407` = messages are
  handled after a login, `202` = thrown away at the door.

Test: `test/run.sh` (private database and invented data, needs PostgreSQL on the
test machine, changes nothing there).
