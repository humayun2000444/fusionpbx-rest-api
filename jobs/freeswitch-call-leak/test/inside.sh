#!/bin/bash
# runs in its own user, network, process and mount namespace; nothing here reaches the server
W=/mnt; cd $W; exec 2>&1; . ./env
t0=$(date +%s); ip link set lo up; ip addr add 127.0.0.3/8 dev lo 2>/dev/null; ip addr add 127.0.0.9/8 dev lo 2>/dev/null; ip addr add 127.0.0.7/8 dev lo 2>/dev/null
mkdir -p r/xml_cdr cnt conf mod; ln -s /usr/lib/freeswitch/mod/*.so mod/; rm mod/mod_sofia.so; cp $MOD mod/mod_sofia.so
sed "s/@LOGLEVEL@/${LOG:-notice}/; s/@MAXS@/${MAXS:-3000}/; s/@SPS@/${SPS:-1000}/; s|@CDRMOD@|${CDR:+<load module=\"mod_xml_cdr\"/>}|" freeswitch.xml > conf/freeswitch.xml
export LD_LIBRARY_PATH=${LIB:-/tmp/call-leak-test/lib} LEAK_DIR=/mnt/cnt LK_THREADS=${TH:-1} LK_DELAY=${DELAY:-} LEAK_DD=${DD:-0}
[ -z "$ASAN" ] || PRE="env LD_PRELOAD=$(gcc -print-file-name=libasan.so) ASAN_OPTIONS=detect_leaks=0:abort_on_error=0:detect_stack_use_after_return=0:log_path=/mnt/r/asan:malloc_context_size=12"
$PRE freeswitch -np -nonat -nc -nf -conf $W/conf -log $W/r -db $W/r -run $W/r -storage $W/r -scripts $W/r -mod $W/mod -certs $W/r > r/out 2>&1 & FS=$!
for i in $(seq 1 60); do [ "$(fs_cli -x 'sofia status' 2>/dev/null | grep -c 'RUNNING')" = 2 ] && break; sleep 0.25; done
[ "$(fs_cli -x 'sofia status' 2>/dev/null | grep -c 'RUNNING')" = 2 ] || { echo "FreeSWITCH did not start"; tail -5 r/out; grep -aE 'ERR|CRIT' r/freeswitch.log | tail; kill $FS; exit 1; }
grep -c "$W/mod/mod_sofia.so" /proc/$FS/maps >/dev/null && grep -q "${LIB:-/tmp/call-leak-test/lib}/libsofia" /proc/$FS/maps && echo "module: $MOD, queue threads: ${TH:-1}"
python3 ua.py operator & OP=$!; python3 ua.py operator 127.0.0.7 & OP="$OP $!"
sleep 0.5
left() { echo "$1: entries left internal $(( $(tail -1 cnt/count.5060 | cut -d' ' -f2) - 1 )), external $(( $(tail -1 cnt/count.5080 | cut -d' ' -f2) - 1 )); queue threads started so far: $(grep -ac 'MSG Thread .* Started' r/freeswitch.log)"; }
if [ -n "$STALL" ]; then # calls, then a blocked database, then the same calls again
  python3 ua.py dialer $N $CPS ${KINDS:-all} | head -1; sleep 3; left "before the blockade"
  python3 flood.py r/sofia_reg_internal.db $STALL ${FLOOD:-3000}; sleep 2; left "after the blockade"
fi
if [ -n "$RESTART" ]; then # the SIP profiles are stopped and started again while calls run, then some more calls
  python3 ua.py dialer $N $CPS ${KINDS:-all} > dial1.txt & D=$!
  starts() { grep -ac 'Started Profile' r/freeswitch.log; }
  for p in internal external; do # FreeSWITCH refuses this in the first 10 seconds
    n=$(starts); for j in $(seq 1 30); do x=$(fs_cli -x "sofia profile $p restart" 2>&1); case $x in *"must be up"*) sleep 1;; *) break;; esac; done
    t1=$(date +%s); for j in $(seq 1 120); do sleep 0.5; [ $(starts) -gt $n ] && break; done; echo "profile $p started again after $(( $(date +%s) - t1 )) s"
  done
  wait $D; head -2 dial1.txt | cut -c1-200; N=${N2:-10}; echo "restarted: $(grep -ac 'Started Profile' r/freeswitch.log) starts, FreeSWITCH $(kill -0 $FS 2>/dev/null && echo runs || echo "IS GONE"), profiles: $(fs_cli -x 'sofia status' 2>/dev/null | grep -c RUNNING)"
fi
if [ -z "$API" ]; then python3 ua.py dialer $N $CPS ${KINDS:-all} $DIR; else python3 api.py $N $CPS ${KINDS:-all}; fi
[ -z "$STALL" ] || { sleep 3; left "after the same calls again"; }
sleep ${WAIT:-6}; fs_cli -x 'show channels count' | grep total; touch cnt/dump.5060 cnt/dump.5080
for i in $(seq 1 20); do [ -f cnt/list.5060 ] && [ -f cnt/list.5080 ] && break; sleep 0.25; done
fs_cli -x "lkdump $W/r/trace.bin" | grep -v 'not found' | head -2
cat called.* 2>/dev/null; MOD=$MOD python3 analyze.py; echo "RSS $(awk '/VmRSS/ {print int($2/1024)}' /proc/$FS/status) MB, errors in the log: $(grep -acE '\[(ERR|CRIT|ALERT)\]' r/freeswitch.log)"
grep -aE '\[(ERR|CRIT|ALERT)\]' r/freeswitch.log | sed -E 's/^.*\[(ERR|CRIT|ALERT)\]/\1/' | sort | uniq -c | sort -rn | head -5 | cut -c1-200
[ -z "$ASAN" ] || { echo "reports of the memory checker for the calls: $(ls r/asan.* 2>/dev/null | wc -l)"; [ -z "$CONTROL" ] || { fs_cli -x 'lkdump control' >/dev/null 2>&1; sleep 1; echo "control, a deliberate fault: $(cat r/asan.* 2>/dev/null | grep -a -m1 -o 'heap-use-after-free')"; }; }
[ -z "$CDR" ] || python3 cdr.py r/xml_cdr > cdr.txt
kill $OP; [ -z "$KEEP" ] || eval "$KEEP"; kill $FS; for i in $(seq 1 24); do kill -0 $FS 2>/dev/null || break; sleep 0.25; done; kill -9 $FS 2>/dev/null
[ -z "$ASAN" ] || { echo "reports of the memory checker: $(ls r/asan.* 2>/dev/null | wc -l)"; cat r/asan.* 2>/dev/null | grep -aE "ERROR|^ +#[0-9] |freed by|allocated by|READ|WRITE" | head -34; }
echo "total $(( $(date +%s) - t0 )) s"
