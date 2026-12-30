#!/bin/bash
#
# Install the ring group rollover busy-skip.  See README.md.
#
# One patched file per known live version, each = that version with the same
# three marked insertions ([rollover-skip-busy]) and nothing else changed:
#   index.lua           <- stock FusionPBX ring_groups, md5 f31c7ad1 (BTCL, CCL .105)
#   index-489ce0f9.lua  <- older FusionPBX ring_groups, md5 489ce0f9 (CCL .109,
#                          2025-03-16: ring_ready, no diversion header, no
#                          enterprise timeout adjust -- all kept as they are)
# The installer picks the file that matches the live script's md5.
#
# It also upgrades the first version of this patch (installed 2026-12-07:
# md5 70f5ecd5 on BTCL/CCL .105, e756c552 on CCL .109). That version opened
# "sqlite://core", but BTCL keeps FreeSWITCH's channel table in /dev/shm/core.db
# (switch.conf core-db-name), so it read a dead file and never skipped anyone.
# And v2 (2026-12-14: md5 6e288d1d / 95f65861, the core-db fix). v3 adds the
# outside-member caller ID: an outside caller ringing an outside member presents
# the called DID instead of the caller's own number (INVALID_DID at the SBC).
# v4 (2026-12-28) adds two lines marked [sip-tls-srtp]: encrypted audio for
# members on the TLS port, see ../sip-tls-srtp.
#
#   install.sh            back up the live script, install ours
#   install.sh --check    show what it would do, change nothing
#   install.sh --force    also replace a version this script does not know
#                         (it is still backed up first)
#
# Takes effect on the next call: mod_lua reads the script from disk every time
# it runs, so there is nothing to reload and calls in progress are not touched.
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
S=${SCRIPTS_DIR:-/usr/share/freeswitch/scripts}
LIVE=$S/app/ring_groups/index.lua

check=0; force=0
for a in "$@"; do
    case "$a" in
        --check) check=1 ;;
        --force) force=1 ;;
        *) echo "usage: $0 [--check] [--force]"; exit 2 ;;
    esac
done

[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
[ -f "$LIVE" ] || { echo "no ring group script at $LIVE (set SCRIPTS_DIR?)"; exit 2; }

sum() { md5sum < "$1" | cut -d' ' -f1; }
known() {
    case "$1" in
        f31c7ad193dcd2dd1b108cb554484b04) echo "stock FusionPBX ring_groups (BTCL, CCL .105; 2026-12-07)" ;;
        489ce0f947f2ae6896efa3c5ea868224) echo "older FusionPBX ring_groups (CCL .109, 2025-03-16)" ;;
        70f5ecd573c28b16eaa9819aebc80555) echo "busy-skip v1 on stock (2026-12-07; reads the wrong core db where core-db-name is set)" ;;
        e756c55271081fd069815d5451566146) echo "busy-skip v1 on 489ce0f9 (2026-12-07; reads the wrong core db where core-db-name is set)" ;;
        6e288d1d79417bb46592ecc9f9222571) echo "busy-skip v2 on stock (2026-12-14; no outside-member caller ID)" ;;
        95f65861534de14607b423b34f48ee9f) echo "busy-skip v2 on 489ce0f9 (2026-12-14; no outside-member caller ID)" ;;
        90e24f02ca8ff732a885546b5e01a9bd) echo "busy-skip v3 on stock (2026-12-15; before the TLS line)" ;;
        e4122c67255e756a253a9b6be08bb0fb) echo "busy-skip v3 on 489ce0f9 (2026-12-15; before the TLS line)" ;;
        *) return 1 ;;
    esac
}
patched_for() {
    case "$1" in
        f31c7ad193dcd2dd1b108cb554484b04) echo "$HERE/index.lua" ;;
        489ce0f947f2ae6896efa3c5ea868224) echo "$HERE/index-489ce0f9.lua" ;;
        70f5ecd573c28b16eaa9819aebc80555) echo "$HERE/index.lua" ;;
        e756c55271081fd069815d5451566146) echo "$HERE/index-489ce0f9.lua" ;;
        6e288d1d79417bb46592ecc9f9222571) echo "$HERE/index.lua" ;;
        95f65861534de14607b423b34f48ee9f) echo "$HERE/index-489ce0f9.lua" ;;
        90e24f02ca8ff732a885546b5e01a9bd) echo "$HERE/index.lua" ;;
        e4122c67255e756a253a9b6be08bb0fb) echo "$HERE/index-489ce0f9.lua" ;;
        *) echo "$HERE/index.lua" ;;   # --force on an unknown version: the stock-based one
    esac
}

live_sum=$(sum "$LIVE")
for f in "$HERE"/index.lua "$HERE"/index-*.lua; do
    [ -f "$f" ] && [ "$(sum "$f")" = "$live_sum" ] && { echo "host:   $(hostname)"; echo "already installed ($(basename "$f")) -- nothing to do"; exit 0; }
done
NEW=$(patched_for "$live_sum")
[ -f "$NEW" ] || { echo "missing $NEW"; exit 2; }
new_sum=$(sum "$NEW")
echo "host:   $(hostname)"
echo "live:   $LIVE  md5 $live_sum  ($(known "$live_sum" || echo UNKNOWN))"
echo "ours:   $NEW  md5 $new_sum"
if ! known "$live_sum" >/dev/null && [ "$force" = 0 ]; then
    echo
    echo "The live script is a version this installer does not know, so someone has"
    echo "changed it. Their change would be lost. Differences (live -> ours):"
    diff -u "$LIVE" "$NEW" | head -60 || true
    echo
    echo "Stopping. Look at the diff; rerun with --force to replace it anyway."
    exit 1
fi

if [ "$check" = 1 ]; then
    echo; echo "--check: would back up the live script and install ours. Differences:"
    diff -u "$LIVE" "$NEW" || true
    exit 0
fi

if command -v luac5.2 >/dev/null 2>&1; then
    luac5.2 -p "$NEW" && echo "syntax: ok (luac5.2)"
fi

ts=$(date +%Y%m%d-%H%M%S)
B=/var/backups/fusionpbx-patches/$ts-ring-group-rollover-busy
mkdir -p "$B" && chmod 700 "$B"
cp -a "$LIVE" "$B/index.lua"
echo "$LIVE" > "$B/source-path"

# same owner and mode as the file it replaces; rename into place in one step
TMP=$(dirname "$LIVE")/.index.lua.new
install -o "$(stat -c %U "$LIVE")" -g "$(stat -c %G "$LIVE")" -m "$(stat -c %a "$LIVE")" "$NEW" "$TMP"
mv -f "$TMP" "$LIVE"

[ "$(sum "$LIVE")" = "$new_sum" ] || { echo "md5 mismatch after install -- restoring"; cp -a "$B/index.lua" "$LIVE"; exit 1; }
echo
echo "installed: $(ls -l "$LIVE" | awk '{print $1, $3":"$4}') md5 $new_sum"
echo "backup:    $B/index.lua"
echo "rollback:  sudo bash $HERE/rollback.sh $B"
