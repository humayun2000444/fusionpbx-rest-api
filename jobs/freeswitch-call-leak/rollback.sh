#!/bin/bash
# Puts the SIP module back that was in place before the last install.sh (its copy).
#   rollback.sh --original    the module that FreeSWITCH was installed with
# Nothing is restarted; FreeSWITCH takes it at its next start: restart.sh
set -euo pipefail
MOD=/usr/lib/freeswitch/mod/mod_sofia.so
BK=/var/backups/freeswitch-call-leak
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
which=old
case "${1:-}" in
    "") ;;
    --original) [ ! -f "$BK/original" ] || which=original ;;
    *) sed -n '2,4p' "$0"; exit 2 ;;
esac
old=$(cat "$BK/$which" 2>/dev/null) && [ -f "$old" ] || { echo "ABORT: there is no copy of the module from before in $BK"; exit 1; }
if cmp -s "$old" "$MOD"; then echo "The module from before is already in place."; exit 0; fi
install -o root -g root -m 755 "$old" "$MOD.new"
mv -f "$MOD.new" "$MOD"
echo "The module from before is back in place. It counts from the next start: sudo bash $BK/restart.sh --at 04:00 (or --now)"
