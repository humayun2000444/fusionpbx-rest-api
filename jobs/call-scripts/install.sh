#!/bin/bash
#
# Install our own call scripts, which FusionPBX does not have.  See README.md.
#
#   install.sh [name ...]            back up what is there, install ours
#                                    (all of them when none is named)
#   install.sh --check [name ...]    show what it would do, change nothing
#   install.sh --force [name ...]    also replace a script that is not ours
#                                    (it is still backed up first)
#
# Takes effect on the next call: mod_lua reads a script from disk every time it
# runs, so there is nothing to reload and calls in progress are not touched.
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
S=${SCRIPTS_DIR:-/usr/share/freeswitch/scripts}

check=0; force=0; names=()
for a in "$@"; do
    case "$a" in
        --check) check=1 ;;
        --force) force=1 ;;
        -*) echo "usage: $0 [--check] [--force] [name ...]"; exit 2 ;;
        *)  n=$(basename "$a" .lua).lua
            [ -f "$HERE/$n" ] || { echo "there is no $n in $HERE"; exit 2; }
            names+=("$n") ;;
    esac
done
if [ ${#names[@]} = 0 ]; then
    for f in "$HERE"/*.lua; do names+=("$(basename "$f")"); done
fi

[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
[ -d "$S" ] || { echo "no scripts folder at $S (set SCRIPTS_DIR?)"; exit 2; }

sum() { md5sum < "$1" | cut -d' ' -f1; }
# an older script can have an address, a key or a password in its text
without_secrets() { sed -E 's/^([-+ ]).*(password|api_key|api_base_url|pgsql:).*$/\1(a line with an address, a key or a password)/'; }

echo "host:   $(hostname)"
echo "folder: $S"
new=(); other=()
for n in "${names[@]}"; do
    if [ ! -e "$S/$n" ]; then new+=("$n"); echo "  new        $n"
    elif [ "$(sum "$S/$n")" = "$(sum "$HERE/$n")" ]; then echo "  the same   $n"
    else other+=("$n"); echo "  different  $n"
    fi
done

if [ ${#other[@]} -gt 0 ]; then
    for n in "${other[@]}"; do
        echo; echo "$n (live -> ours):"
        diff -u "$S/$n" "$HERE/$n" | tail -n +3 | without_secrets | head -60 || true
    done
fi

if [ "$check" = 1 ]; then
    echo; echo "--check: changes nothing"
    exit 0
fi
if [ ${#other[@]} -gt 0 ] && [ "$force" = 0 ]; then
    echo
    echo "Stopping, nothing was changed. This server has another text of ${other[*]}."
    echo "Look at the differences. Name the scripts that you want, or replace these too with --force."
    exit 1
fi
todo=("${new[@]+"${new[@]}"}" "${other[@]+"${other[@]}"}")
[ ${#todo[@]} -gt 0 ] || { echo; echo "already installed -- nothing to do"; exit 0; }

if command -v luac5.2 >/dev/null 2>&1; then
    for n in "${todo[@]}"; do luac5.2 -p "$HERE/$n" || { echo "$n has a syntax error -- nothing was changed"; exit 1; }; done
    echo "syntax: ok (luac5.2)"
fi

B=${BACKUP_DIR:-/var/backups/fusionpbx-patches}/$(date +%Y%m%d-%H%M%S)-call-scripts
mkdir -p "$B" && chmod 700 "$B"
for n in "${other[@]+"${other[@]}"}"; do cp -a "$S/$n" "$B/$n"; done
printf '%s\n' "${todo[@]}" > "$B/installed"
# the last one: without it rollback.sh does not take the folder for a complete backup
echo "$S" > "$B/source-path"

# the owner of the scripts folder owns them, as the other scripts there; rename into place in one step
for n in "${todo[@]}"; do
    install -o "$(stat -c %U "$S")" -g "$(stat -c %G "$S")" -m 644 "$HERE/$n" "$S/.$n.new"
    mv -f "$S/.$n.new" "$S/$n"
    [ "$(sum "$S/$n")" = "$(sum "$HERE/$n")" ] || { echo "md5 mismatch of $n -- restoring"; bash "$HERE/rollback.sh" "$B"; exit 1; }
done
echo
echo "installed: ${todo[*]}"
echo "backup:    $B"
echo "rollback:  sudo bash $HERE/rollback.sh $B"
