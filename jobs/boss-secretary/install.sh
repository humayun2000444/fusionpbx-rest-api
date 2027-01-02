#!/bin/bash
#
# Install the script behind "boss and secretary".  See README.md.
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
LIVE=$S/boss-secretary-busy-check.lua
NEW=$HERE/boss-secretary-busy-check.lua

check=0; force=0
for a in "$@"; do
    case "$a" in
        --check) check=1 ;;
        --force) force=1 ;;
        *) echo "usage: $0 [--check] [--force]"; exit 2 ;;
    esac
done

[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
[ -d "$S" ] || { echo "no scripts folder at $S (set SCRIPTS_DIR?)"; exit 2; }
[ -f "$NEW" ] || { echo "missing $NEW"; exit 2; }

sum() { md5sum < "$1" | cut -d' ' -f1; }
new_sum=$(sum "$NEW")
echo "host:   $(hostname)"

if [ -f "$LIVE" ]; then
    live_sum=$(sum "$LIVE")
    [ "$live_sum" = "$new_sum" ] && { echo "already installed -- nothing to do"; exit 0; }
    case "$live_sum" in
        f4a3fdea864e3505bdfb576277bd9145) known="the first version (2026-05-10), which connects nobody" ;;
        *) known="" ;;
    esac
    echo "live:   $LIVE  md5 $live_sum  (${known:-UNKNOWN})"
    echo "ours:   $NEW  md5 $new_sum"
    if [ -z "$known" ] && [ "$force" = 0 ]; then
        echo
        echo "The live script is a version this installer does not know, so someone has"
        echo "changed it. Their change would be lost. Differences (live -> ours):"
        diff -u "$LIVE" "$NEW" | head -60 || true
        echo
        echo "Stopping. Look at the diff; rerun with --force to replace it anyway."
        exit 1
    fi
else
    echo "live:   none yet"
    echo "ours:   $NEW  md5 $new_sum"
fi

if [ "$check" = 1 ]; then
    echo; echo "--check: changes nothing"
    exit 0
fi

if command -v luac5.2 >/dev/null 2>&1; then
    luac5.2 -p "$NEW" || { echo "the script has a syntax error -- nothing was changed"; exit 1; }
    echo "syntax: ok (luac5.2)"
fi

B=/var/backups/fusionpbx-patches/$(date +%Y%m%d-%H%M%S)-boss-secretary
mkdir -p "$B" && chmod 700 "$B"
[ ! -f "$LIVE" ] || cp -a "$LIVE" "$B/boss-secretary-busy-check.lua"
# the last one: without it rollback.sh does not take the folder for a complete backup
echo "$LIVE" > "$B/source-path"

# the owner of the scripts folder owns it, as the other scripts there; rename into place in one step
TMP=$S/.boss-secretary-busy-check.lua.new
install -o "$(stat -c %U "$S")" -g "$(stat -c %G "$S")" -m 644 "$NEW" "$TMP"
mv -f "$TMP" "$LIVE"

[ "$(sum "$LIVE")" = "$new_sum" ] || { echo "md5 mismatch after install -- restoring"; bash "$HERE/rollback.sh" "$B"; exit 1; }
echo
echo "installed: $(ls -l "$LIVE" | awk '{print $1, $3":"$4}') md5 $new_sum"
echo "backup:    $B"
echo "rollback:  sudo bash $HERE/rollback.sh $B"
