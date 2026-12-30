#!/bin/bash
#
# Starts FreeSWITCH again, so that it takes the SIP module that is now in place.
# ALL CALLS DROP, for about one minute no calls are possible. Phones stay registered.
#
#   restart.sh --now          at once
#   restart.sh --at 04:00     once, at the next 04:00
#   restart.sh --cancel       takes a planned restart back
#
# If FreeSWITCH does not come up with the new module, the one from before is put back.
# What happened is in /var/backups/freeswitch-call-leak/restart.log
set -uo pipefail
export HOME=/root LC_ALL=C
MOD=/usr/lib/freeswitch/mod/mod_sofia.so
BK=/var/backups/freeswitch-call-leak
UNIT=fs-call-leak-restart
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
[ -f "$BK/new.md5" ] || { echo "ABORT: install.sh was not run yet"; exit 1; }

case "${1:-}" in
    --now) ;;
    --at)
        t=$(date -d "today ${2:-}" +%s) || exit 2
        [ -n "${2:-}" ] || { echo "at what time?"; exit 2; }
        [ "$t" -gt "$(date +%s)" ] || t=$(date -d "tomorrow $2" +%s)
        systemctl stop $UNIT.timer 2>/dev/null
        systemd-run --quiet --unit=$UNIT --on-calendar="$(date -d "@$t" '+%F %T')" --timer-property=AccuracySec=1s \
            /bin/bash "$BK/restart.sh" --now || exit 1
        echo "planned: $(date -d "@$t" '+%F %T'). Take it back: sudo bash $BK/restart.sh --cancel"
        exit 0 ;;
    --cancel) systemctl stop $UNIT.timer && echo "the planned restart is taken back"; exit ;;
    *) sed -n '2,11p' "$0"; exit 2 ;;
esac

say() { echo "$(date '+%F %T') $*" | tee -a "$BK/restart.log"; }
fs() { timeout 10 fs_cli -x "$1" 2>/dev/null; }
first() { awk 'NF {print $1; exit}'; }
profiles() { fs 'sofia status' | awk '$2 == "profile" && /RUNNING/ {print $1}' | sort; }
state() {
    say "$1: profiles $(profiles | tr '\n' ' ')| gateways $(fs 'sofia status' | awk '$2 == "gateway"' | wc -l) | phones $(fs 'show registrations count' | first) | calls $(fs 'show calls count' | first)"
}
missing() { comm -23 <(echo "$before") <(profiles); }
start_again() { # true when the two main profiles run; gives up after two minutes (stopping alone takes up to 45 seconds)
    local old; old=$(systemctl show freeswitch -p MainPID --value)
    systemctl reset-failed freeswitch 2>/dev/null
    systemctl restart --no-block freeswitch
    for n in $(seq 60); do
        sleep 2
        [ "$(systemctl show freeswitch -p MainPID --value)" != "$old" ] || continue
        [ "$(profiles | grep -c -x -e internal -e external)" = 2 ] && return 0
    done
    return 1
}

before=$(profiles)
guard=$(systemctl is-active event_guard 2>/dev/null)
state before
say "FreeSWITCH is started again"
trap '' HUP PIPE        # goes on when the terminal is closed
if ! start_again; then
    say "ATTENTION: it does not come up. The module from before goes back"
    bash "$BK/rollback.sh" | tee -a "$BK/restart.log"
    start_again || say "ATTENTION: it does not come up with that one either. Look at: journalctl -u freeswitch"
fi
for n in $(seq 20); do [ -z "$(missing)" ] && break; sleep 2; done
for p in $(missing); do say "profile $p was not there, starting it: $(fs "sofia profile $p start" | tail -n 1)"; done
# event_guard does not connect again by itself
[ "$guard" != active ] || { systemctl restart event_guard; say "event_guard started again: $(systemctl is-active event_guard)"; }
sleep 3
state after
bash "$BK/check.sh" | tee -a "$BK/restart.log"
