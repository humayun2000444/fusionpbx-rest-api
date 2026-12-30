#!/bin/bash
# Switches SIP text messages (SIP MESSAGE) off on a FreeSWITCH whose SIP profiles are files (sip_profiles/*.xml). Calls and registrations stay; no restart.
#   sudo bash switch.sh          only looks, changes nothing
#   sudo bash switch.sh --off    switches text messages off
#   sudo bash switch.sh --on     switches them on again
# If a standby copies the files of the master: first the master, then the standby.
set -euo pipefail; umask 077; D=$(cd "$(dirname "$0")" && pwd); export LC_ALL=C HOME=/root PATH="$PATH:/usr/local/freeswitch/bin"; cd /; B=/var/backups/sip-messages
stop() { echo "ABORT: $*"; exit 1; }
[ "$(id -u)" = 0 ] || stop "run it with sudo"
case "${1:-}" in '') M=look;; --off) M=off; V=false;; --on) M=on; V=true;; *) stop "usage: switch.sh [--off|--on]";; esac
fs() { fs_cli -x "$1"; }
C=$(fs 'global_getvar conf_dir' 2>/dev/null || true); L=$(fs 'global_getvar log_dir' 2>/dev/null || true)
[ -n "$C" ] && [ -d "$C/sip_profiles" ] || stop "FreeSWITCH does not answer, or its SIP profiles are not files"
profiles() { fs 'sofia status' | awk '$2=="profile" && /RUNNING/{print $1}' | sort; }
state() { echo "calls $(fs 'show calls count' | tr -dc 0-9), registrations $(fs 'show registrations count' | tr -dc 0-9), profiles running $(profiles | wc -l), gateways: $(fs 'sofia status' | awk '$2=="gateway"{n[$4]++} END{for(s in n) printf "%s %d ", s, n[s]}')"; }
setting() { python3 -I "$D/profile-files.py" show "$C"/sip_profiles/*.xml; }
config() { fs 'xml_locate configuration configuration name sofia.conf'; }

echo "--- files in $C/sip_profiles"; setting; echo "--- now"; state
if [ $M = look ]; then python3 -I "$D/probe.py"; exit 0; fi
[ -f "$L/freeswitch.xml.fsxml" ] || stop "cannot see when the files were loaded last"
p=$(find "$C" -type f -name '*.xml' -newer "$L/freeswitch.xml.fsxml" | sed "s#^$C/##" | head -5 | tr '\n' ' ')
[ -z "$p" ] || stop "other files were changed but not loaded yet, they would go live too: $p"

# the two copies of the loaded config hold passwords: only in a private folder, gone at the end
t=$(date +%Y%m%d-%H%M%S); install -d -m 700 $B $B/$t; T=$(mktemp -d); UNDO=0
back() { echo "going back to the files before"; cp -p $B/$t/*.xml "$C/sip_profiles/"; fs reloadxml | head -1; }
trap '[ $UNDO = 0 ] || back; rm -rf "$T"' EXIT
config > "$T/before.xml"; grep -q '<profile ' "$T/before.xml" || stop "cannot read the loaded config"
cp -p "$C"/sip_profiles/*.xml $B/$t/; UNDO=1
python3 -I "$D/profile-files.py" $V "$C"/sip_profiles/*.xml || stop "a profile file is not understood"
# a failed reload also answers "+OK", followed by the error
r=$(fs reloadxml | tr '\n' ' '); case "$r" in *'[Success]'*) ;; *) stop "FreeSWITCH does not accept the files: $r";; esac
config > "$T/after.xml"
python3 -I "$D/compare.py" "$T/before.xml" "$T/after.xml" $V || stop "the new config is not the old one plus this setting, nothing went live"
UNDO=0

echo "--- live"; for p in $(profiles); do echo "$p: $(fs "sofia profile $p rescan" | tr '\n' ' ')"; done
sleep 1; state; python3 -I "$D/probe.py" | tee "$T/probe"; echo "backup: $B/$t"
n=$(profiles | wc -l); s=$(grep -c ' 202 ' "$T/probe" || true)
if [ $M = off ]; then [ "$s" = "$n" ] && echo "RESULT: text messages are off in all $n profiles" || { echo "RESULT: NOT off everywhere ($s of $n), please look"; exit 1; }
else [ "$s" = 0 ] && echo "RESULT: text messages are on in all $n profiles" || { echo "RESULT: NOT on everywhere, please look"; exit 1; }; fi
