#!/bin/bash
# like inside.sh, for the parts *-ping*: invented phones register and answer the pings of FreeSWITCH; does it show the time of the last answer?
# PING=change  phones whose answer time changes; AGAIN=1 FreeSWITCH is started again in the middle and keeps its list of phones
#              CALLS="20 20 all" calls at the same time (see ua.py dialer)
# PING=many    PHONES phones, for the load, SECS has to be more than 5 x EVERY; EVERY seconds between two pings of a phone; T64 how long an answer may take (ms)
W=/mnt; cd $W; exec 2>&1; . ./env
t0=$(date +%s); ip link set lo up; ulimit -n "$(ulimit -Hn)"
mkdir -p r/xml_cdr cnt conf mod; ln -s /usr/lib/freeswitch/mod/*.so mod/; rm mod/mod_sofia.so; cp $MOD mod/mod_sofia.so
export PHONES=${PHONES:-20} T64=${T64:-4000} EVERY=${EVERY:-2}
python3 -I - freeswitch.xml conf/freeswitch.xml <<'P'
import os, sys
s = open(sys.argv[1]).read(); e = os.environ
user = '<user id="%d"><params><param name="password" value="invented-1"/></params><variables><variable name="force_ping" value="%s"/></variables></user>'
users = ''.join(user % (20001 + i, 'true') for i in range(int(e['PHONES']))) + user % (29999, 'false')
for a, b in (('@LOGLEVEL@', 'debug' if e.get('LOG') else 'notice'), ('@MAXS@', '3000'), ('@SPS@', '1000'), ('@CDRMOD@', ''), ('<users>', '<users>' + users)): s = s.replace(a, b)
a = '<param name="sip-ip" value="127.0.0.1"/><param name="sip-port" value="5060"/>'; assert s.count(a) == 1
open(sys.argv[2], 'w').write(s.replace(a, a + '<param name="ping-mean-interval" value="%s"/><param name="timer-T1X64" value="%s"/>' % (e['EVERY'], e['T64'])))
P
export LD_LIBRARY_PATH=${LIB:-/tmp/call-leak-test/lib} LEAK_DIR=/mnt/cnt LK_THREADS=${TH:-1}
[ -z "$ASAN" ] || PRE="env LD_PRELOAD=$(gcc -print-file-name=libasan.so) ASAN_OPTIONS=detect_leaks=0:abort_on_error=0:detect_stack_use_after_return=0:log_path=/mnt/r/asan:malloc_context_size=12"
start() {
  $PRE freeswitch -np -nonat -nc -nf -conf $W/conf -log $W/r -db $W/r -run $W/r -storage $W/r -scripts $W/r -mod $W/mod -certs $W/r >> r/out 2>&1 & FS=$!
  for i in $(seq 1 80); do [ "$(fs_cli -x 'sofia status' 2>/dev/null | grep -c 'RUNNING')" = 2 ] && return; sleep 0.25; done
  echo "FreeSWITCH did not start"; tail -5 r/out; kill $FS; exit 1; }
stop() { kill $FS; for i in $(seq 1 40); do kill -0 $FS 2>/dev/null || return; sleep 0.25; done; echo "it did not stop by itself"; kill -9 $FS; }
start; echo "module: $MOD"
if [ "$PING" = many ]; then
  python3 -I phones.py many r/sofia_reg_internal.db $SECS $PHONES > phones.txt & P=$!
  for i in $(seq 1 200); do grep -q registered phones.txt && break; sleep 0.25; done
  use() { awk '{print $14 + $15}' /proc/$FS/stat; awk '/^(syscw|write_bytes)/ {print $2}' /proc/$FS/io; }
  sleep $((4 * EVERY)) # the first three answers of a phone were always saved
  a=($(use)); t1=$(date +%s%N); wait $P; b=($(use)); t2=$(date +%s%N); cat phones.txt
  awk -v c=$((b[0] - a[0])) -v w=$((b[1] - a[1])) -v y=$((b[2] - a[2])) -v t=$(((t2 - t1) / 1000000)) 'BEGIN {t /= 1000; printf "in %.0f s: processor %.2f %% of one core, %.1f writes and %.0f KB per second\n", t, c / t, w / t, y / t / 1024}'
else
  python3 -I phones.py change r/sofia_reg_internal.db $SECS > phones.txt & P=$!
  if [ -n "$CALLS" ]; then python3 ua.py operator & OP=$!; python3 ua.py operator 127.0.0.7 & OP="$OP $!"; (sleep 5; python3 ua.py dialer $CALLS | head -1 | cut -c1-200 > calls.txt) & D=$!; fi
  if [ -n "$AGAIN" ]; then sleep $AGAIN; stop; start; echo "started again; list of phones kept: $(python3 -I -c 'import sqlite3; print(sqlite3.connect("file:/mnt/r/sofia_reg_internal.db?mode=ro", uri=True).execute("select count(*), max(ping_count) from sip_registrations").fetchone())')"; fi
  wait $P; cat phones.txt; [ -z "$CALLS" ] || { wait $D; cat calls.txt; sleep 4; fs_cli -x 'show channels count' | grep total; kill $OP; }
  fs_cli -x 'sofia xmlstatus profile internal reg' | python3 -I -c 'import re, sys; x = sys.stdin.read(); print("as fs_cli shows it:", ", ".join("%s %s" % r for r in re.findall(r"(?s)<user>(\d+)@.*?<ping-time>([^<]*)", x)))'
fi
echo "messages: $(grep -aoE "Sip user '[0-9]+@pbx.test' is now [A-Za-z]+" r/freeswitch.log | awk '{print $3, $6}' | tr -d "'" | sort | uniq -c | awk '{printf "%s %s %sx, ", $2, $3, $1}')"
touch cnt/dump.5060; sleep 1.5; echo "SIP entries at the end: $(tail -1 cnt/count.5060 | cut -d' ' -f2)"
echo "errors in the log: $(grep -acE '\[(ERR|CRIT|ALERT)\]' r/freeswitch.log)"; grep -aE '\[(ERR|CRIT|ALERT)\]' r/freeswitch.log | cut -c1-200 | head -5
stop
[ -z "$ASAN" ] || { echo "reports of the memory checker: $(ls r/asan.* 2>/dev/null | wc -l)"; cat r/asan.* 2>/dev/null | grep -aE 'ERROR|^ +#[0-9] ' | head -30; }
echo "total $(( $(date +%s) - t0 )) s"
