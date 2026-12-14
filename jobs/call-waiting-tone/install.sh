#!/bin/bash
#
# Install the call-waiting tone (see README.md):
#   1. index.lua               -> <scripts>/app/call_waiting_tone/index.lua
#   2. call-waiting-tone.wav   -> <sounds>/custom/call-waiting-tone.wav
#      call-waiting-message.wav, if it is in this folder -> <sounds>/custom/
#   3. the global dialplan "call_waiting_tone" (dialplan.php apply), order 886
#
#   install.sh            do it
#   install.sh --check    show what it would do, change nothing
#   install.sh --force    also replace a script this installer did not write (backed up first)
#
# From the moment the dialplan is added, a caller to an extension that is
# already on a call hears the tone while the extension rings (internal
# callers; outside callers per call_waiting_tone_outside, default unchanged).
# mod_lua reads the script from disk on every call: nothing to reload.
# Undo with rollback.sh.
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
S=${SCRIPTS_DIR:-/usr/share/freeswitch/scripts}
SOUNDS=${SOUNDS_DIR:-/usr/share/freeswitch/sounds}
PHP=${PHP:-php}
NEW_LUA=$HERE/index.lua
LIVE_LUA=$S/app/call_waiting_tone/index.lua

check=0; force=0
for a in "$@"; do
    case "$a" in
        --check) check=1 ;;
        --force) force=1 ;;
        *) echo "usage: $0 [--check] [--force]"; exit 2 ;;
    esac
done

[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
[ -f "$NEW_LUA" ] || { echo "missing $NEW_LUA"; exit 2; }
[ -f "$S/app.lua" ] || { echo "no FusionPBX app.lua in $S (set SCRIPTS_DIR?)"; exit 2; }
[ -d "$SOUNDS" ] || { echo "no sounds directory $SOUNDS (set SOUNDS_DIR?)"; exit 2; }

sum() { md5sum < "$1" | cut -d' ' -f1; }
echo "host:   $(hostname)"

# --- 1. the script -----------------------------------------------------------
lua_action=install
if [ -f "$LIVE_LUA" ]; then
    if [ "$(sum "$LIVE_LUA")" = "$(sum "$NEW_LUA")" ]; then
        lua_action=none
    elif grep -q 'call_waiting_tone/index.lua' "$LIVE_LUA" || [ "$force" = 1 ]; then
        lua_action=replace
    else
        echo "$LIVE_LUA exists and is not one this installer wrote. Differences (live -> ours):"
        diff -u "$LIVE_LUA" "$NEW_LUA" | head -60 || true
        echo "Stopping. Rerun with --force to replace it (it is backed up first)."
        exit 1
    fi
fi
echo "script: $LIVE_LUA -> $lua_action"

# --- 2. the audio --------------------------------------------------------------
declare -A wav_action
for w in call-waiting-tone.wav call-waiting-message.wav; do
    wav_action[$w]=none
    [ -f "$HERE/$w" ] || continue
    if [ ! -f "$SOUNDS/custom/$w" ]; then wav_action[$w]=install
    elif [ "$(sum "$SOUNDS/custom/$w")" != "$(sum "$HERE/$w")" ]; then wav_action[$w]=replace
    fi
    echo "audio:  $SOUNDS/custom/$w -> ${wav_action[$w]}"
done
[ -f "$HERE/call-waiting-message.wav" ] || echo "audio:  no call-waiting-message.wav here: tone only (a message can be added later, see README)"

if [ "$check" = 1 ]; then
    echo; echo "--check: dialplan:"
    FUSIONPBX_ROOT=${FUSIONPBX_ROOT:-} "$PHP" "$HERE/dialplan.php" plan
    exit 0
fi

if command -v luac5.2 >/dev/null 2>&1; then
    luac5.2 -p "$NEW_LUA" && echo "syntax: ok (luac5.2)"
fi

ts=$(date +%Y%m%d-%H%M%S)
B=/var/backups/fusionpbx-patches/$ts-call-waiting-tone
mkdir -p "$B" && chmod 700 "$B"
echo "backup: $B"

# owner and mode of the app scripts next to it
REF=$S/app.lua
own_u=$(stat -c %U "$REF"); own_g=$(stat -c %G "$REF"); mode=$(stat -c %a "$REF")

if [ "$lua_action" != none ]; then
    [ -f "$LIVE_LUA" ] && cp -a "$LIVE_LUA" "$B/index.lua"
    mkdir -p "$(dirname "$LIVE_LUA")"
    chown "$own_u:$own_g" "$(dirname "$LIVE_LUA")"
    TMP=$(dirname "$LIVE_LUA")/.index.lua.new
    install -o "$own_u" -g "$own_g" -m "$mode" "$NEW_LUA" "$TMP"
    mv -f "$TMP" "$LIVE_LUA"
    echo "script: installed"
fi

for w in call-waiting-tone.wav call-waiting-message.wav; do
    [ "${wav_action[$w]}" != none ] || continue
    [ -f "$SOUNDS/custom/$w" ] && cp -a "$SOUNDS/custom/$w" "$B/$w"
    mkdir -p "$SOUNDS/custom"
    TMP=$SOUNDS/custom/.$w.new
    install -o "$own_u" -g "$own_g" -m 644 "$HERE/$w" "$TMP"
    mv -f "$TMP" "$SOUNDS/custom/$w"
    echo "audio:  $w installed"
done

# --- 3. the dialplan (last: nothing runs until the script and audio are in place)
FUSIONPBX_ROOT=${FUSIONPBX_ROOT:-} "$PHP" "$HERE/dialplan.php" apply

echo
echo "Done. Off for one extension: Extension -> Extension Settings -> type variable,"
echo "name call_waiting_tone, value false. Off for the whole PBX: global variable"
echo "call_waiting_tone=false. Outside callers: global call_waiting_tone_outside"
echo "(ring = unchanged, the default | answer | early). Undo: rollback.sh"
