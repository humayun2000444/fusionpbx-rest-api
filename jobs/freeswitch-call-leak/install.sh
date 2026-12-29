#!/bin/bash
#
# Corrected SIP module (mod_sofia) for FreeSWITCH 1.10.12: finished calls no longer
# stay in memory for ever, and the ping time of a phone is the one of its last answer.
# See README.md.
#
#   install.sh --check   steps 1 to 3 only: changes nothing
#   install.sh           builds the module, tries it and puts it in place
#
#   1. builds the unchanged source: the result has to have the same program code as
#      the module that FreeSWITCH was installed with. So only the patches make a
#      difference later
#   2. builds it once more with the patches sofia-*.patch
#   3. tries the new module in a FreeSWITCH of its own (own network, own folders,
#      invented calls); the real one does not notice
#   4. keeps a copy of the module that was in place and puts the new one there
#
# Nothing is restarted and no call drops. FreeSWITCH takes the new module at its next
# start: restart.sh
set -euo pipefail

HERE=$(cd "$(dirname "$(readlink -f "$0")")" && pwd)
SRC=/usr/src/freeswitch-1.10.12
DIR=$SRC/src/mod/endpoints/mod_sofia
MOD=/usr/lib/freeswitch/mod/mod_sofia.so
BK=/var/backups/freeswitch-call-leak
check=0
case "${1:-}" in
    --check) check=1 ;;
    "") ;;
    *) sed -n '2,21p' "$0"; exit 2 ;;
esac
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
die() { echo "ABORT: $*. Nothing was changed."; exit 1; }
md5() { md5sum < "$1" | cut -d' ' -f1; }
NAME="corrected, with live ping times"
patches=$(cat "$HERE"/sofia-*.patch | md5sum | cut -d' ' -f1)

echo "server:     $(ip -4 route get 1.1.1.1 2>/dev/null | sed -nE 's/.* src ([0-9.]+).*/\1/p')"
echo "SIP module: $(date -r "$MOD" '+%F %T'), md5 $(md5 "$MOD")"

# everything that can refuse, before anything is built
now=$(md5 "$MOD")
if [ "$now" = "$(cat "$BK/new.md5" 2>/dev/null)" ] && [ "$patches" = "$(cat "$BK/patches.md5" 2>/dev/null)" ]; then
    echo "This version is already in place."
    bash "$HERE/check.sh"; exit 0
fi
# the module that FreeSWITCH was installed with: the one in place, or the copy when an earlier version of this is in place
original=$MOD
if [ "$now" = "$(cat "$BK/new.md5" 2>/dev/null)" ] || grep -qs "^$now " "$BK/versions"; then
    original=$(cat "$BK/original" 2>/dev/null || cat "$BK/old" 2>/dev/null) || original=
    [ -n "$original" ] && [ -f "$original" ] || die "an earlier version of this is in place, but the copy of the original module is missing in $BK"
    echo "            an earlier version of this is in place; the original is $original"
fi
for t in gcc make patch objcopy unshare python3 fs_cli; do command -v $t >/dev/null || die "$t is missing"; done
[ -f "$DIR/sofia.c" ] || die "there is no source in $SRC"
(cd "$DIR" && md5sum --strict --quiet -c "$HERE/source.md5") || die "the source is not the one this patch was made for"
[ "$(df -Pk /var/tmp | awk 'NR==2 {print $4}')" -gt 1500000 ] || die "less than 1.5 GB free in /var/tmp"
echo "source:     as expected"

BOX=$(mktemp -d /var/tmp/fs-call-leak.XXXXXX)
trap 'rm -rf "$BOX"' EXIT

build() { # build old|new: compiles everything again; /usr/src is read only for the build
    cp -R --preserve=mode,timestamps,links "$DIR" "$BOX/$1"
    rm -f "$BOX/$1"/*.lo "$BOX/$1"/*.la "$BOX/$1"/.libs/*
    if [ "$1" = new ]; then
        for p in "$HERE"/sofia-*.patch; do patch -s --fuzz=0 -p5 -d "$BOX/new" < "$p" || die "$(basename "$p") does not fit"; done
    fi
    if ! SRC=$SRC DIR=$DIR BOX=$BOX V=$1 nice -n 19 unshare -m bash -ec '
        mount --bind "$SRC" "$SRC"
        mount -o remount,bind,ro "$SRC"
        mount --bind "$BOX/$V" "$DIR"
        cd "$DIR"
        make -j4 install-modLTLIBRARIES DESTDIR="$BOX/$V.out"' > "$BOX/$1.log" 2>&1
    then tail -n 20 "$BOX/$1.log"; die "the build did not work"; fi
}
# program code and data only: no debug information and not the version text of the compiler
code() { objcopy -S -R .comment -R .note.gnu.build-id "$1" "$BOX/code" && md5 "$BOX/code"; }
echo "building the unchanged source ..."
build old
[ "$(code "$BOX/old.out$MOD")" = "$(code "$original")" ] || die "a build of the unchanged source is not the module that FreeSWITCH was installed with"
echo "            the same program as the original module: good"
echo "building with the patches ..."
build new
[ "$(code "$BOX/new.out$MOD")" != "$(code "$BOX/old.out$MOD")" ] || die "the patches made no difference"

echo "trying the new module with invented calls (about half a minute) ..."
if ! unshare -mnp --fork --mount-proc bash "$HERE/trial.sh" "$BOX/trial" "$BOX/new.out$MOD" > "$BOX/trial.log" 2>&1; then
    tail -n 45 "$BOX/trial.log"; die "the trial failed"
fi
grep -E '^(module|calls)' "$BOX/trial.log" | sed 's/^/            /'
if [ $check = 1 ]; then echo; echo "All good. Without --check the new module is also put in place."; exit 0; fi

mkdir -p "$BK"; chmod 700 "$BK"
old=$BK/mod_sofia.so.$(date +%Y%m%d-%H%M%S)
cp -a "$MOD" "$old"
if [ "$original" = "$MOD" ]; then echo "$old" > "$BK/original"
else
    echo "$original" > "$BK/original"
    grep -qs "^$now " "$BK/versions" || echo "$now corrected" >> "$BK/versions"
fi
echo "$old" > "$BK/old"
new=$(md5 "$BOX/new.out$MOD")
grep -qs "^$new " "$BK/versions" || echo "$new $NAME" >> "$BK/versions"
echo "$new" > "$BK/new.md5"
echo "$patches" > "$BK/patches.md5"
cp -p "$HERE"/{restart.sh,rollback.sh,check.sh} "$BK/"
# a new file under the old name: the running FreeSWITCH keeps the old one
install -o root -g root -m 755 "$BOX/new.out$MOD" "$MOD.new"
mv -f "$MOD.new" "$MOD"
echo
echo "Done. The new module is in place, the one from before is $old"
echo "FreeSWITCH still works with that one until it is started again:"
echo "    sudo bash $BK/restart.sh --at 04:00     (or --now; all calls drop)"
