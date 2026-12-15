#!/bin/bash
#
# Install the busy announcement (see README.md):
#   1. index.lua  -> <scripts>/app/busy_announcement/index.lua
#   2. busy-announcement.wav, if it is in this folder -> <sounds>/custom/busy-announcement.wav
#   3. the global dialplan "busy_announcement" (dialplan.php apply)
#   4. with --outside: the Default Setting busy_announcement/outside_callers (setting.php)
#
#   install.sh                  do it
#   install.sh --check          show what it would do, change nothing
#   install.sh --force          also replace a script this installer did not write (backed up first)
#   install.sh --outside early  callers from outside also hear the message before answer
#                               (CCL: the carriers reach the PBX directly). Not on BTCL:
#                               sbc1 drops the PBX's early media.
#   install.sh --outside answer callers from outside are answered first (the default when
#                               the setting is absent; BTCL)
#   Without --outside the setting is left as it is.
#
# Nothing changes for any call until an extension gets the Extension Setting
# busy_announcement. mod_lua reads the script from disk on every call, so
# there is nothing to reload. Undo with rollback.sh.
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
S=${SCRIPTS_DIR:-/usr/share/freeswitch/scripts}
SOUNDS=${SOUNDS_DIR:-/usr/share/freeswitch/sounds}
PHP=${PHP:-php}
NEW_LUA=$HERE/index.lua
LIVE_LUA=$S/app/busy_announcement/index.lua
NEW_WAV=$HERE/busy-announcement.wav
LIVE_WAV=$SOUNDS/custom/busy-announcement.wav

check=0; force=0; outside=
usage() { echo "usage: $0 [--check] [--force] [--outside early|answer]"; exit 2; }
while [ $# -gt 0 ]; do
    case "$1" in
        --check) check=1 ;;
        --force) force=1 ;;
        --outside) shift; outside=${1:-} ;;
        --outside=*) outside=${1#--outside=} ;;
        *) usage ;;
    esac
    shift
done
case "$outside" in ""|early|answer) ;; *) usage ;; esac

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
    elif grep -q 'busy_announcement/index.lua' "$LIVE_LUA" || [ "$force" = 1 ]; then
        lua_action=replace
    else
        echo "$LIVE_LUA exists and is not one this installer wrote. Differences (live -> ours):"
        diff -u "$LIVE_LUA" "$NEW_LUA" | head -60 || true
        echo "Stopping. Rerun with --force to replace it (it is backed up first)."
        exit 1
    fi
fi
echo "script: $LIVE_LUA -> $lua_action"

# --- 2. the default message --------------------------------------------------
wav_action=none
if [ -f "$NEW_WAV" ]; then
    if [ ! -f "$LIVE_WAV" ]; then wav_action=install
    elif [ "$(sum "$LIVE_WAV")" != "$(sum "$NEW_WAV")" ]; then wav_action=replace
    fi
    echo "audio:  $LIVE_WAV -> $wav_action"
else
    echo "audio:  no busy-announcement.wav in $HERE; \"default\" plays $([ -f "$LIVE_WAV" ] && echo "the installed $LIVE_WAV" || echo "FreeSWITCH's stock ivr/ivr-user_busy")"
fi

if [ "$check" = 1 ]; then
    echo; echo "--check: dialplan:"
    FUSIONPBX_ROOT=${FUSIONPBX_ROOT:-} "$PHP" "$HERE/dialplan.php" plan
    echo; echo "--check: callers from outside (now):"
    FUSIONPBX_ROOT=${FUSIONPBX_ROOT:-} "$PHP" "$HERE/setting.php" show
    [ -n "$outside" ] && echo "  --outside $outside would set it to $outside"
    exit 0
fi

if command -v luac5.2 >/dev/null 2>&1; then
    luac5.2 -p "$NEW_LUA" && echo "syntax: ok (luac5.2)"
fi

ts=$(date +%Y%m%d-%H%M%S)
B=/var/backups/fusionpbx-patches/$ts-busy-announcement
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

if [ "$wav_action" != none ]; then
    [ -f "$LIVE_WAV" ] && cp -a "$LIVE_WAV" "$B/busy-announcement.wav"
    mkdir -p "$(dirname "$LIVE_WAV")"
    TMP=$(dirname "$LIVE_WAV")/.busy-announcement.wav.new
    install -o "$own_u" -g "$own_g" -m 644 "$NEW_WAV" "$TMP"
    mv -f "$TMP" "$LIVE_WAV"
    echo "audio:  installed"
fi

# --- 3. the dialplan ---------------------------------------------------------
FUSIONPBX_ROOT=${FUSIONPBX_ROOT:-} "$PHP" "$HERE/dialplan.php" apply

# --- 4. callers from outside -------------------------------------------------
if [ -n "$outside" ]; then
    FUSIONPBX_ROOT=${FUSIONPBX_ROOT:-} "$PHP" "$HERE/setting.php" outside "$outside"
else
    FUSIONPBX_ROOT=${FUSIONPBX_ROOT:-} "$PHP" "$HERE/setting.php" show
fi

echo
echo "Done. Turn it on per extension from the portal (Call Forward -> Busy announcement)"
echo "or in the GUI: Extension -> Extension Settings -> type variable, name busy_announcement,"
echo "value 'default' or a recording's full path. Callers from outside: --outside early|answer"
echo "(or Advanced -> Default Settings -> busy_announcement / outside_callers). Undo: rollback.sh"
