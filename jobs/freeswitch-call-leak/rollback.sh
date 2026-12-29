#!/bin/bash
# Puts the old SIP module back (the copy that install.sh made). Nothing is restarted;
# FreeSWITCH takes it at its next start: restart.sh
set -euo pipefail
MOD=/usr/lib/freeswitch/mod/mod_sofia.so
BK=/var/backups/freeswitch-call-leak
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
old=$(cat "$BK/old" 2>/dev/null) && [ -f "$old" ] || { echo "ABORT: there is no copy of the old module in $BK"; exit 1; }
if cmp -s "$old" "$MOD"; then echo "The old module is already in place."; exit 0; fi
install -o root -g root -m 755 "$old" "$MOD.new"
mv -f "$MOD.new" "$MOD"
echo "The old module is back in place. It counts from the next start: sudo bash $BK/restart.sh --at 04:00 (or --now)"
