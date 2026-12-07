#!/bin/bash
#
# Login page browser tab: show the theme title setting instead of "Login".
# See README.md.
#
#   install.sh            back up the live file, install ours
#   install.sh --check    show what it would do, change nothing
#   install.sh --force    also replace a version this script does not know
#                         (it is still backed up first)
#
# Takes effect on the next page load (php-fpm opcache revalidates by mtime).
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=${FUSIONPBX_DIR:-/var/www/fusionpbx}
LIVE=$ROOT/core/authentication/resources/classes/plugins/database.php
NEW=$HERE/database.php
STOCK_MD5=92c3e26d7b1091d77cc5baeddab92fa5   # CCL .109 and .105, 2026-12-07

check=0; force=0
for a in "$@"; do
    case "$a" in
        --check) check=1 ;;
        --force) force=1 ;;
        *) echo "usage: $0 [--check] [--force]"; exit 2 ;;
    esac
done

[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
[ -f "$LIVE" ] || { echo "no file at $LIVE (set FUSIONPBX_DIR?)"; exit 2; }

sum() { md5sum < "$1" | cut -d' ' -f1; }
live_sum=$(sum "$LIVE"); new_sum=$(sum "$NEW")
echo "host:   $(hostname) $(hostname -I 2>/dev/null | awk '{print $1}')"
[ "$live_sum" = "$new_sum" ] && { echo "already installed -- nothing to do"; exit 0; }
echo "live:   $LIVE  md5 $live_sum"
echo "ours:   $NEW  md5 $new_sum"

if [ "$live_sum" != "$STOCK_MD5" ] && [ "$force" = 0 ]; then
    echo
    echo "The live file is not the version this patch was made from ($STOCK_MD5),"
    echo "so it has changed (an upgrade or a local edit). Differences (live -> ours):"
    diff -u "$LIVE" "$NEW" | head -60 || true
    echo
    echo "Stopping. Look at the diff; rerun with --force to replace it anyway."
    exit 1
fi

if [ "$check" = 1 ]; then
    echo; echo "--check: would back up the live file and install ours. Differences:"
    diff -u "$LIVE" "$NEW" || true
    exit 0
fi

php -l "$NEW" >/dev/null && echo "syntax: ok ($(php -r 'echo PHP_VERSION;'))"

ts=$(date +%Y%m%d-%H%M%S)
B=/var/backups/fusionpbx-patches/$ts-login-title
mkdir -p "$B" && chmod 700 "$B"
cp -a "$LIVE" "$B/database.php"
echo "$LIVE" > "$B/source-path"

# same owner and mode as the file it replaces; rename into place in one step
TMP=$(dirname "$LIVE")/.database.php.new
install -o "$(stat -c %U "$LIVE")" -g "$(stat -c %G "$LIVE")" -m "$(stat -c %a "$LIVE")" "$NEW" "$TMP"
mv -f "$TMP" "$LIVE"

[ "$(sum "$LIVE")" = "$new_sum" ] || { echo "md5 mismatch after install -- restoring"; cp -a "$B/database.php" "$LIVE"; exit 1; }
echo
echo "installed: $(ls -l "$LIVE" | awk '{print $1, $3":"$4}') md5 $new_sum"
echo "backup:    $B/database.php"
echo "rollback:  sudo bash $HERE/rollback.sh $B"
