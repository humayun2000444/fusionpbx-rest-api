# A port range of its own for the web phone service

The web phones reach the PBX through Janus. For every call Janus opens ports for
the sound between itself and FreeSWITCH. Its SIP plugin was set to `20000-40000`,
and FreeSWITCH uses `16384-32768` on the same machine: both pick from the same
ports.

Janus tries another port when one is taken. FreeSWITCH does not: a call that gets a
port Janus holds ends at once (`AUDIO RTP REPORTS ERROR: [Bind Error! ...]` in the
log, `INCOMPATIBLE_DESTINATION`, 0 seconds). The caller has to dial again. With many
calls at the same time it happens more often, and a port that Janus did not give
back after a call blocks it until Janus is restarted.

The script gives Janus `33000-39999`.

| Command | What it does |
|---|---|
| `sudo bash webphone-ports.sh` | only looks |
| `sudo bash webphone-ports.sh --apply` | waits until no web phone call is running (at most 2 hours), then new range, restart of Janus, test |
| `sudo bash webphone-ports.sh --at 22:00` | does this once at that time (always Bangladesh time, also on a server that runs on UTC) |
| `sudo bash webphone-ports.sh --cancel` | takes the plan back |
| `sudo bash webphone-ports.sh --undo` | the range from before |

- Desk phones, softphones and calls between other phones do not notice anything.
  Web phones lose the connection for a few seconds and sign in again by themselves.
- It waits for every call from or to a web phone, and for video calls between web
  phones, which FreeSWITCH does not know (taken from the log of Janus).
- After the restart the script asks Janus for five calls to a listener on the
  machine itself (`porttest.py`: no account, nobody is called) and looks which ports
  it offers. If Janus does not start or offers other ports, the files from before
  are put back.
- It refuses if FreeSWITCH itself uses ports of the new range.
- The firewall needs no change: Janus and FreeSWITCH are on the same machine.
- Log and backups: `/var/backups/webphone-ports/`.

Tested with Janus 0.12.0 and the settings of two servers in a closed network: a call
from and to a web phone and a video call that go on, one that ends, a call of a desk
phone, no start with the new range, undo, plan. Nothing of the self-test reaches the
PBX, also when the settings name it as proxy.
