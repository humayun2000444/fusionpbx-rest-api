#!/bin/bash
# Which SIP module does FreeSWITCH work with, and do finished calls stay in memory?
# Only looks, changes nothing.
export HOME=/root LC_ALL=C
MOD=/usr/lib/freeswitch/mod/mod_sofia.so
BK=/var/backups/freeswitch-call-leak
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
kind() { # the name of a module that install.sh put there, or "old"
    local m; m=$(md5sum < "$1" | cut -d' ' -f1)
    if grep -s "^$m " "$BK/versions" | head -n 1 | cut -d' ' -f2- | grep .; then return; fi
    if [ "$m" = "$(cat "$BK/new.md5" 2>/dev/null)" ]; then echo corrected; else echo old; fi
}
echo "module in place:  $(kind "$MOD")"
pid=$(systemctl show freeswitch -p MainPID --value)
if [ "${pid:-0}" = 0 ]; then echo "FreeSWITCH is not running"; exit 1; fi
used=$(grep -m1 -o '/[^ ]*mod_sofia\.so.*' /proc/"$pid"/maps)
case "$used" in
    "$MOD") echo "module in use:    $(kind "$MOD")" ;;
    *deleted*) echo "module in use:    the one from before the change; the new one counts after a restart" ;;
    *) echo "module in use:    not found" ;;
esac
echo "running since:    $(ps -o lstart= -p "$pid" | xargs -I{} date -d {} '+%F %T'), calls since then: $(timeout 10 fs_cli -x status 2>/dev/null | awk '/since startup/ {print $1}')"
echo "memory:           $(awk '/VmRSS/ {print int($2 / 1024)}' /proc/"$pid"/status) MB"
# every second the SIP threads look once at every entry; each look is one call of epoll_wait without waiting
if command -v perf >/dev/null; then
    n=$(perf stat -x, -e syscalls:sys_enter_epoll_wait --filter 'timeout == 0' -p "$pid" -- sleep 4 2>&1 | awk -F, '/epoll_wait/ {print int($1 / 4)}')
    echo "SIP entries:      about ${n:-?} (a few hundred up to a few thousand is normal; with the old module it only grows)"
fi
log=/var/log/freeswitch/freeswitch.log
echo "extra threads:    $(grep -a -c 'MSG Thread [1-9][0-9]* Started' $log) in $log (with the old module, entries are left behind once there is one)"
