#!/bin/bash
#
# Tests for recordings-sync.sh and cleanup-old-recordings.sh. Needs rsync and
# rrsync; not root, no network, no database. Works in /tmp/recsync-test only.
#
#   bash test.sh        exits 0 when every case passes
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
[ "$(id -u)" != 0 ] || { echo "do not run this as root"; exit 2; }
command -v rrsync >/dev/null || { echo "needs rrsync"; exit 2; }
fail=0; n=0
ok() { n=$((n + 1)); if [ "$2" = "$3" ]; then echo "PASS  $1"; else echo "FAIL  $1: got '$2', want '$3'"; fail=1; fi; }

[ ! -d /tmp/recsync-test ] || { chmod -R u+rwx /tmp/recsync-test; rm -rf /tmp/recsync-test; }
mkdir -p /tmp/recsync-test && cd /tmp/recsync-test || exit 1
D=shop.example.com; NEW=$D/archive/2026/Dec/23; OLD=$D/archive/2026/May/02
mkdir -p "mine/$NEW" "peer/$NEW" "peer/$OLD" mine-sounds peer-sounds/en bin

# the other node: the same restricted, read-only rrsync that its ssh key allows
cat > bin/fake-ssh <<'X'
#!/bin/bash
case $1 in *id_recordings) d=/tmp/recsync-test/peer ;; *) d=/tmp/recsync-test/peer-sounds ;; esac
[ -e /tmp/recsync-test/peer-down ] && { echo "ssh: connect to host: Connection refused" >&2; exit 255; }
while [ $# -gt 0 ] && [ "$1" != rsync ]; do shift; done
SSH_ORIGINAL_COMMAND="$*" exec rrsync -ro "$d"
X
chmod +x bin/fake-ssh
sync_() { SYNC_RSH=/tmp/recsync-test/bin/fake-ssh SYNC_PEER=peer SYNC_DIR=$PWD/mine SYNC_SOUNDS=$PWD/mine-sounds \
          SYNC_LOG=$PWD/log SYNC_WORK=$PWD/work SYNC_LOCK=$PWD/lock bash "$HERE/recordings-sync.sh" "$@"; }
audio() { head -c "$2" /dev/urandom > "$1"; }          # file bytes
sum() { md5sum < "$1" 2>/dev/null | cut -c1-12; }
days() { date -d "-$1 days" '+%F %T'; }
# what goes on the 1st of this month: everything from before this date
cut=$(date -d "$(date +%Y-%m-01) 95 days ago" +%F)
just_before="$(date -d "$cut 1 day ago" +%F) 23:59:58"; just_after="$cut 00:00:02"

echo "--- sync"
audio "peer/$NEW/new.wav" 90000;  chmod 660 "peer/$NEW/new.wav"; touch -d "$(days 2)" "peer/$NEW/new.wav"
# cut short here: copied while the call was on
audio "peer/$NEW/short.wav" 90000; head -c 30000 "peer/$NEW/short.wav" > "mine/$NEW/short.wav"
touch -d '2026-12-23 08:38:13.748' "peer/$NEW/short.wav"; touch -d '2026-12-23 08:37:00' "mine/$NEW/short.wav"
# complete here, cut short over there, with the same second (what --update gets wrong)
audio "mine/$NEW/same-second.wav" 90000; head -c 80000 "mine/$NEW/same-second.wav" > "peer/$NEW/same-second.wav"
touch -d '2026-12-23 08:38:13.748' "mine/$NEW/same-second.wav"; touch -d '2026-12-23 08:38:13.348' "peer/$NEW/same-second.wav"
# complete here, shorter over there with a later time
audio "mine/$NEW/later.wav" 90000; audio "peer/$NEW/later.wav" 50000; touch -d "$(days 3)" "mine/$NEW/later.wav"; touch -d "$(days 1)" "peer/$NEW/later.wav"
# same length, other time
audio "mine/$NEW/equal.wav" 44; audio "peer/$NEW/equal.wav" 44; touch -d "$(days 3)" "mine/$NEW/equal.wav"
# from before the date, from just after it (well over 90 days old), and an old uploaded greeting
audio "peer/$OLD/old.wav" 90000; touch -d "$just_before" "peer/$OLD/old.wav"
audio "peer/$OLD/edge.wav" 90000; touch -d "$just_after" "peer/$OLD/edge.wav"
audio "peer/$D/greeting-old.wav" 7000; touch -d "$(days 300)" "peer/$D/greeting-old.wav"
# a greeting replaced here by a shorter one; the other node still has the longer one
audio "mine/$D/greeting.wav" 5000; audio "peer/$D/greeting.wav" 9000; touch -d "$(days 30)" "peer/$D/greeting.wav"
# names, a temporary file of rsync, a folder this user cannot read, folder modes
odd=('a b (1).wav' "it's.wav" 'pipe|name.wav' $'\xe0\xa6\xac\xe0\xa6\xbe\xe0\xa6\x82\xe0\xa6\xb2\xe0\xa6\xbe.wav')
for f in "${odd[@]}"; do audio "peer/$NEW/$f" 1000; done
audio "peer/$NEW/.busy.wav.fY7mFX" 1000
mkdir -p "peer/$D/archive/2026/Dec/24" "peer/$D/archive/2026/Jun/11"; audio "peer/$D/archive/2026/Dec/24/n.wav" 1000
audio "peer/$D/archive/2026/Jun/11/x.wav" 1000; chmod 000 "peer/$D/archive/2026/Jun/11"
chmod 750 "mine/$NEW"; chmod 700 "peer/$NEW"
audio peer-sounds/en/prompt.wav 3000
b1=$(sum "mine/$NEW/same-second.wav"); b2=$(sum "mine/$NEW/later.wav"); b3=$(sum "mine/$NEW/equal.wav"); b4=$(sum "mine/$D/greeting.wav")

sync_ --dry-run > dry.txt; ok "dry run copies nothing" "$(ls "mine/$NEW" | wc -l)" 4
ok "dry run counts" "$(grep -c '8 missing file(s), 1 call recording(s) cut short here' dry.txt)" 1
sync_; ok "exit code tells that a folder could not be read" $? 1
ok "missing recording copied" "$(sum "mine/$NEW/new.wav")" "$(sum "peer/$NEW/new.wav")"
ok "its mode is kept" "$(stat -c %a "mine/$NEW/new.wav")" 660
ok "its time is kept" "$(stat -c %Y "mine/$NEW/new.wav")" "$(stat -c %Y "peer/$NEW/new.wav")"
ok "cut-short recording completed" "$(sum "mine/$NEW/short.wav")" "$(sum "peer/$NEW/short.wav")"
ok "complete one kept: same second over there" "$(sum "mine/$NEW/same-second.wav")" "$b1"
ok "complete one kept: later time over there" "$(sum "mine/$NEW/later.wav")" "$b2"
ok "same length left alone" "$(sum "mine/$NEW/equal.wav")" "$b3"
ok "recording that the cleanup deletes: not brought back" "$([ -e "mine/$OLD/old.wav" ] && echo there || echo no)" no
ok "recording that is due next month: copied" "$(sum "mine/$OLD/edge.wav")" "$(sum "peer/$OLD/edge.wav")"
ok "old uploaded greeting copied" "$(sum "mine/$D/greeting-old.wav")" "$(sum "peer/$D/greeting-old.wav")"
ok "replaced greeting does not come back" "$(sum "mine/$D/greeting.wav")" "$b4"
same=0; for f in "${odd[@]}"; do [ "$(sum "mine/$NEW/$f")" = "$(sum "peer/$NEW/$f")" ] && same=$((same + 1)); done
ok "names with spaces, quotes, a bar, Bangla" $same 4
ok "temporary file of rsync not copied" "$(find mine -name '.busy*' | wc -l)" 0
ok "folder mode here unchanged" "$(stat -c %a "mine/$NEW")" 750
ok "new folder made, group can read it" "$(stat -c %a "mine/$D/archive/2026/Dec/24")" 750
ok "unreadable folder is in the log" "$(grep -c 'could not be read' log)" 1
ok "sounds copied all the same" "$(sum mine-sounds/en/prompt.wav)" "$(sum peer-sounds/en/prompt.wav)"
chmod 750 "peer/$D/archive/2026/Jun/11"; mv "peer/$D/archive/2026/Jun/11/x.wav" "peer/$D/archive/2026/Dec/24/x.wav"
sync_; ok "all readable again: exit 0" $? 0
before=$(find mine -type f -printf '%P %s %T@\n' | sort | md5sum); sync_
ok "a further run changes nothing" "$(find mine -type f -printf '%P %s %T@\n' | sort | md5sum)" "$before"
ok "and says so" "$(tail -1 log | grep -c 'up to date')" 1

echo "--- a call in progress"
audio full.wav 200000; head -c 60000 full.wav > "peer/$NEW/live.wav"; sync_
ok "first run: what there is" "$(stat -c %s "mine/$NEW/live.wav")" 60000
cp full.wav "peer/$NEW/live.wav"; sync_
ok "after the call: complete" "$(sum "mine/$NEW/live.wav")" "$(sum full.wav)"

echo "--- the other node is down, or a run is still going"
touch peer-down; sync_; ok "exit 1" $? 1; ok "logged" "$(tail -1 log | grep -c 'FAILED rc=')" 1; rm -f /tmp/recsync-test/peer-down
( flock 9; sync_ ) 9> lock; ok "second run steps aside" "$(tail -1 log | grep -c 'previous run still going')" 1

echo "--- cleanup"
printf '#!/bin/bash\ncase "$*" in *pg_is_in_recovery*) cat /tmp/recsync-test/role ;; *DELETE*) echo "DELETE 7"; echo "$*" >> /tmp/recsync-test/sql ;; *count*) echo 7 ;; esac\n' > bin/psql; chmod +x bin/psql
clean() { PATH=/tmp/recsync-test/bin:$PATH CLEAN_DIR=$PWD/rec CLEAN_LOG=$PWD/clog CLEAN_CONF=$PWD/conf bash "$HERE/cleanup-old-recordings.sh" "$@"; }
is() { [ -e "$1" ] && echo there || echo no; }
mkdir -p "rec/$OLD" "rec/$NEW" "rec/$D/archive/2026/Dec/24" "rec/$D/archive/2026/Apr/01"
audio "rec/$OLD/old.wav" 1000; touch -d "$just_before" "rec/$OLD/old.wav"
for f in "${odd[@]}"; do audio "rec/$OLD/$f" 500; touch -d "$just_before" "rec/$OLD/$f"; done
audio "rec/$OLD/edge.wav" 1000; touch -d "$just_after" "rec/$OLD/edge.wav"
audio "rec/$NEW/today.wav" 1000
audio "rec/$D/greeting.wav" 1000; touch -d "$(days 900)" "rec/$D/greeting.wav"
touch -d "$(days 5)" "rec/$D/archive/2026/Apr/01"
echo f > role; : > sql
clean --dry-run > c.txt; ok "dry run deletes nothing" "$(find rec -type f | wc -l)" 8
ok "dry run counts" "$(grep -c "would delete 5 call recordings from before $cut" c.txt)" 1

all=$(find rec -type f -printf '%i %P %T@\n' | sort | md5sum); h=/tmp/recsync-test/hold
clean --set-aside $h > c.txt; ok "set aside: exit 0" $? 0
ok "says how many" "$(grep -c "^5 call recordings from before $cut" c.txt)" 1
ok "deletes and changes nothing" "$(find rec -type f -printf '%i %P %T@\n' | sort | md5sum)" "$all"
ok "the same 5 recordings, same folders" "$(find $h -type f -printf '%i %P\n' | sort | md5sum)" "$(find rec/*/archive -type f ! -name edge.wav ! -name today.wav -printf '%i %p\n' | sed 's# rec/# #' | sort | md5sum)"
ok "closed to others" "$(stat -c %a $h)" 700
clean --set-aside $h > /dev/null; ok "a folder that exists is refused" $? 1
clean --set-aside hold2 > /dev/null; ok "a relative path is refused" $? 2
other=/dev/shm/recsync-test-$$
clean --set-aside $other > /dev/null 2>&1; ok "another disk: exit 1, no copy left behind" "$?$(is $other)" 1no

CLEAN_TODAY=$(date -d "$(date +%Y-%m-01) 1 day ago" +%F) clean
ok "the day before the 1st: all still there" "$(find rec -type f | wc -l)" 8
CLEAN_TODAY=xx clean 2> /dev/null; ok "no valid date: exit 2, all still there" "$?$(find rec -type f | wc -l)" 28
: > sql
clean; ok "exit 0" $? 0
ok "from before the date: deleted" "$(is "rec/$OLD/old.wav")" no
ok "over 90 days, but due next month: kept" "$(is "rec/$OLD/edge.wav")" there
ok "all that are left" "$(find rec -type f -printf '%f\n' | sort | tr '\n' ' ')" "edge.wav greeting.wav today.wav "
ok "what was set aside is still whole" "$(find $h -type f -size +0 | wc -l)" 5
ok "long empty folder removed" "$(is "rec/$D/archive/2026/Apr/01")" no
ok "new empty folder kept" "$(is "rec/$D/archive/2026/Dec/24")" there
ok "primary: call records from before the same date" "$(grep -c "start_stamp < '$cut'" sql)" 1
clean --set-aside /tmp/recsync-test/hold3 > /dev/null; ok "nothing old: no folder made" "$?$(is hold3)" 0no
echo t > role; clean; ok "standby: no delete in the database" "$(wc -l < sql)" 1
: > role; clean; ok "database down: exit 1, no delete" "$?$(wc -l < sql)" 11
echo f > role; for v in 9 "" abc; do echo "KEEP_DAYS=$v" > conf; clean; ok "KEEP_DAYS='$v' refused" "$?$(wc -l < sql)" 21; done
echo KEEP_DAYS=125 > conf; clean --dry-run > c.txt; ok "KEEP_DAYS=125: 30 days longer" "$(grep -c "from before $(date -d "$cut 30 days ago" +%F)" c.txt)" 2

cd / && rm -rf /tmp/recsync-test
echo; [ $fail = 0 ] && echo "all $n passed" || echo "SOME FAILED"
exit $fail
