#!/bin/bash
#
# Encrypted audio (SRTP) by itself for every phone on the TLS port, without a
# setting per extension. See README.md. CCL: .109 first, then .105. BTCL: once.
#
#   install.sh --check   what it would do; changes nothing
#   install.sh           do it (safe to run again)
#
#   1. compares, for every phone registered now, the call with and without the
#      change: only phones on the TLS port may differ
#   2. ring groups and follow-me: the scripts of ../ring-group-rollover-busy and
#      ../follow-me-caller-id with two more lines
#   3. the PBX-wide dial setting (dial-string.php), then the cached copies go
#   4. asks FreeSWITCH what it uses now; if that is wrong, everything goes back
#
# Nothing is restarted and no call drops; it counts from the next call on.
set -euo pipefail

HERE=$(cd "$(dirname "$(readlink -f "$0")")" && pwd)
JOBS=$(dirname "$HERE")
PHP=${PHP:-php}
FS_CLI=${FS_CLI:-fs_cli}
check=0
case "${1:-}" in
    --check) check=1 ;;
    "") ;;
    *) sed -n '2,17p' "$0"; exit 2 ;;
esac
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
. "$HERE/flush.sh"
D() { "$PHP" "$HERE/dial-string.php" "$@"; }
SCRIPTS="ring-group-rollover-busy follow-me-caller-id"

running=0; "$FS_CLI" -x status >/dev/null 2>&1 && running=1
echo "server:   $(ip -4 route get 1.1.1.1 | sed -nE 's/.* src ([0-9.]+).*/\1/p'), FreeSWITCH $([ $running = 1 ] && echo running || echo "not running (standby)")"
if [ "$running" = 1 ] && ! "$FS_CLI" -x "sofia status profile internal-tls" 2>/dev/null | grep -q '^TLS-BIND-URL'; then
    echo "ABORT: there is no TLS port here yet. Install it first (jobs/sip-tls)"; exit 1
fi

# everything that can refuse, before the first change
[ "$running" = 0 ] || D verify
need=0
for j in $SCRIPTS; do
    out=$(bash "$JOBS/$j/install.sh" --check 2>&1) || { echo "$out"; echo "ABORT: $j, nothing was changed"; exit 1; }
    if grep -q 'already installed' <<< "$out"; then echo "script:   $j has it already"; else echo "script:   $j gets it"; need=1; fi
done
plan=$(D plan) || { echo "$plan"; exit 1; }
if [ "$check" = 1 ]; then echo "$plan"; else grep -vE '^  (from|to) ' <<< "$plan" || true; fi
! grep -q 'would change' <<< "$plan" || need=1
[ "$check" = 0 ] || { echo "--check:  nothing was changed"; exit 0; }
[ "$need" = 1 ] || { echo "Done already, nothing to do."; exit 0; }

B=/var/backups/fusionpbx-patches/$(date +%Y%m%d-%H%M%S)-sip-tls-srtp
install -d -m 700 "$B"
: > "$B/scripts"
echo "backup:   $B"

for j in $SCRIPTS; do
    out=$(bash "$JOBS/$j/install.sh" 2>&1) || { echo "$out"; echo "ABORT: $j failed. Undo: bash $HERE/rollback.sh $B"; exit 1; }
    dir=$(sed -nE 's#^backup: +(.*)/index\.lua$#\1#p' <<< "$out")
    [ -z "$dir" ] || { echo "$j $dir" >> "$B/scripts"; echo "script:   $j installed"; }
done

D apply || { echo "Undo: bash $HERE/rollback.sh $B"; exit 1; }
flush_dial_cache
if [ "$running" = 1 ]; then
    if ! D live || ! D verify; then
        echo "FreeSWITCH does not use it as expected; taking it back"
        bash "$HERE/rollback.sh" "$B"
        exit 1
    fi
fi
echo "Done. Calls to phones on the TLS port are encrypted from the next call on."
echo "Undo: bash $HERE/rollback.sh $B"
