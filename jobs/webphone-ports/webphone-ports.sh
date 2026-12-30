#!/bin/bash
# Gives the web phone service (Janus) a port range of its own, so that it can never hold a port FreeSWITCH needs for the sound of a call.
#   sudo bash webphone-ports.sh               only looks
#   sudo bash webphone-ports.sh --apply       waits until no web phone call is running (at most 2 hours), then new range, restart of Janus, test
#   sudo bash webphone-ports.sh --at 22:00    does --apply once, at the next 22:00 (always Bangladesh time, also on a server that runs on UTC)
#   sudo bash webphone-ports.sh --cancel      takes the plan back
#   sudo bash webphone-ports.sh --undo        puts the range from before back (also waits), restart of Janus
# If Janus does not work with the new range, the files from before are put back. Log: /var/backups/webphone-ports/log
set -uo pipefail; umask 077; D=$(cd "$(dirname "$0")" && pwd); export LC_ALL=C HOME=/root TZ=Asia/Dhaka; cd /
NEW=33000-39999; E=/opt/janus/etc/janus; B=/var/backups/webphone-ports; UNIT=webphone-ports; FILES="janus.plugin.sip.jcfg janus.plugin.nosip.jcfg"; WAIT=${WAIT:-7200}
say() { if [ -d $B ]; then echo "$(date '+%F %T') $*" | tee -a $B/log; else echo "$*"; fi; }
stop() { say "ABORT: $*"; exit 1; }
[ "$(id -u)" = 0 ] || { echo "run it with sudo"; exit 1; }
[ -f $E/janus.plugin.sip.jcfg ] || stop "no Janus here"
fs() { timeout 10 fs_cli -x "$1" 2>/dev/null; }
range() { sed -nE 's/^[ \t]*rtp_port_range[ \t]*=[ \t]*"([0-9]+-[0-9]+)".*/\1/p' "$E/$1" | head -1; }
switch_range() { python3 -I - "$(fs 'global_getvar conf_dir')/autoload_configs/switch.conf.xml" <<'P'
import re,sys
try: t=re.sub(r'<!--.*?-->','',open(sys.argv[1]).read(),flags=re.S)
except OSError: t=''
g=lambda n,d:(re.findall(r'name="rtp-%s-port"\s+value="(\d+)"'%n,t) or [d])[-1]
print(g('start','16384')+'-'+g('end','32768'))
P
}
overlap() { [ "${1%-*}" -le "${2#*-}" ] && [ "${2%-*}" -le "${1#*-}" ]; }
# a web phone sits, for FreeSWITCH, on this machine itself: calls from it have its address in ip_addr, calls to it in the name of the channel (user@address:port)
webcalls() { fs 'show channels as delim |' | python3 -I -c "
import sys,subprocess,re
own={'127.0.0.1'}|{l.split()[3].split('/')[0] for l in subprocess.run(['ip','-o','-4','addr'],capture_output=True,text=True).stdout.splitlines()}
r=[l.rstrip('\n').split('|') for l in sys.stdin]; h=next((x for x in r if 'uuid' in x and 'ip_addr' in x),None)
web=lambda x:x[h.index('ip_addr')] in own or re.search('@(%s):[0-9]+'%'|'.join(map(re.escape,own)),x[h.index('name')])
print('?' if h is None and not any('0 total' in ''.join(x) for x in r) else 0 if h is None else sum(1 for x in r if len(x)>=len(h) and x!=h and web(x)))"; }
# sound and video connections Janus has open, from its own log: a video call between two web phones never reaches FreeSWITCH
connections() { local a b; a=$(date -d "$(systemctl show janus -p ActiveEnterTimestamp --value)" +%s 2>/dev/null || echo 0); b=$(( $(date +%s) - 43200 )); [ "${a:-0}" -gt $b ] || a=$b
  journalctl -u janus --since "@$a" --no-pager -a -o cat 2>/dev/null | python3 -I -c "
import sys,re
o=set()
for l in sys.stdin:
    m=re.search(r'\[(\d+)\] (Creating ICE agent|WebRTC resources freed)',re.sub(r'\x1b\[[0-9;]*m','',l))
    if m: (o.add if m[2][0]=='C' else o.discard)(m[1])
print(len(o))"; }
now() { echo "calls $(webcalls), sound or video connections in Janus $(connections)"; }
held() { ss -Hunlp | awk -v a="${1%-*}" -v b="${1#*-}" '/"janus"/{n=split($4,p,":"); if(p[n]>=a && p[n]<=b) print p[n]}' | sort -n | tr '\n' ' '; }
look() { S=$(switch_range); echo "FreeSWITCH sound ports: $S"; for f in $FILES; do echo "$f: $(range $f)$(overlap "$(range $f)" "$S" && echo '  <-- same ports as FreeSWITCH')"; done; echo "ports Janus holds inside the range of FreeSWITCH: $(held "$S")"; echo "web phones now: $(now)"; }
wait_free() { local e=$(( $(date +%s) + WAIT )) n=0 c; while :; do c=$(now); if [ "$c" = "calls 0, sound or video connections in Janus 0" ]; then n=$((n+1)); [ $n -ge 2 ] && return 0; sleep 2; else n=0; [ "$(date +%s)" -lt $e ] || return 1; sleep 10; fi; done; }
restart() { systemctl restart janus || return 1; for i in $(seq 40); do sleep 0.5; systemctl is-active -q janus && python3 -I "$D/porttest.py" --ready >/dev/null 2>&1 && return 0; done; return 1; }

case "${1:-}" in
  '') look; exit 0;;
  --at) t=$(date -d "today ${2:?at what time?}" +%s) || exit 2; [ "$t" -gt "$(date +%s)" ] || t=$(date -d "tomorrow $2" +%s); install -d -m 700 $B; [ "$D" = $B ] || cp "$D"/webphone-ports.sh "$D"/porttest.py $B/
     systemctl stop $UNIT.timer 2>/dev/null; systemd-run --quiet --unit=$UNIT --on-calendar="$(date -u -d "@$t" '+%F %T UTC')" --timer-property=AccuracySec=1s /bin/bash $B/webphone-ports.sh --apply || stop "could not plan it"
     say "planned: $(date -d "@$t" '+%F %T') Bangladesh time. Take it back: sudo bash $B/webphone-ports.sh --cancel"; exit 0;;
  --cancel) systemctl stop $UNIT.timer && say "the plan is taken back"; exit;;
  --apply) install -d -m 700 $B; T=$(mktemp -d); trap 'rm -rf "$T"' EXIT; for f in $FILES; do sed -E "s/^([ \t]*rtp_port_range[ \t]*=[ \t]*\")[0-9]+-[0-9]+\"/\1$NEW\"/" "$E/$f" > "$T/$f"; done; WHAT="new range $NEW";;
  --undo) o=$(cat $B/first 2>/dev/null) && [ -d "$o" ] || stop "nothing to undo"; T=$(mktemp -d); trap 'rm -rf "$T"' EXIT; for f in $FILES; do cp "$o/$f" "$T/$f"; done; WHAT="range from before";;
  *) sed -n '2,9p' "$0"; exit 2;;
esac
[ "$1" = --undo ] || ! overlap $NEW "$(switch_range)" || stop "FreeSWITCH uses $(switch_range), $NEW is not free"
for f in $FILES; do [ "$(sed -nE 's/^[ \t]*rtp_port_range.*/x/p' "$T/$f" | wc -l)" = 1 ] || stop "$f is not understood"; done
if (for f in $FILES; do cmp -s "$T/$f" "$E/$f" || exit 1; done); then say "nothing to change: $(range janus.plugin.sip.jcfg)"; exit 0; fi
say "waiting until no web phone call is running (now: $(now))"; wait_free || stop "there was always a web phone call, nothing was changed"
k=$B/$(date +%Y%m%d-%H%M%S); install -d -m 700 $k; for f in $FILES; do cp -p "$E/$f" $k/; done; [ -e $B/first ] || echo $k > $B/first
regs() { fs 'show registrations count' | tr -dc 0-9; }; r=$(regs)
for f in $FILES; do cat "$T/$f" > "$E/$f"; done    # written into the same file: owner and rights stay
echo "it did not start within 20 seconds" > "$T/test"
if restart && python3 -I "$D/porttest.py" "$(range janus.plugin.sip.jcfg)" > "$T/test" 2>&1; then
  say "$WHAT is live. Test: $(tail -1 "$T/test")"; say "ports Janus holds inside the range of FreeSWITCH: $(held "$(switch_range)")| registrations before $r, now $(regs) | backup $k"
else
  say "Janus does not work with it: $(tail -1 "$T/test")"; for f in $FILES; do cat "$k/$f" > "$E/$f"; done
  restart && say "the files from before are back and Janus runs" || say "ATTENTION: Janus does not come up with the old files either, please look: journalctl -u janus"; exit 1
fi
