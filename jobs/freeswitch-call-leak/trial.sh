#!/bin/bash
# trial.sh <folder> <module> : used by install.sh, inside a network, process and mount
# namespace of its own. Starts a second FreeSWITCH (process name fs-trial) with the given
# module and makes invented calls between invented parties. Nothing gets out of the box.
set -uo pipefail
HERE=$(cd "$(dirname "$(readlink -f "$0")")" && pwd)
[ "$$" -lt 10 ] || { echo "only for install.sh"; exit 2; }        # own process namespace?
mkdir -p "$1" && mount --bind "$1" /mnt && cd /mnt || exit 1
ip link set lo up
[ -z "$(ip -o -4 addr | awk '$2 != "lo"')" ] || { echo "this is not a network of its own"; exit 1; }
mkdir -p r conf mod
ln -s /usr/lib/freeswitch/mod/*.so mod/ && rm mod/mod_sofia.so && cp "$2" mod/mod_sofia.so || exit 1
cp /usr/bin/freeswitch fs-trial
sed 's/@LOGLEVEL@/notice/; s/@MAXS@/3000/; s/@SPS@/1000/; s/@CDRMOD@//' "$HERE/test/freeswitch.xml" > conf/freeswitch.xml
cp "$HERE/test/ua.py" .
printf '[default]\nhost => 127.0.0.1\nport => 8021\npassword => ClueCon\n' > cli.conf
[ ! -e /etc/fs_cli.conf ] || mount --bind cli.conf /etc/fs_cli.conf
export HOME=/mnt
fs() { timeout 5 fs_cli -x "$1" 2>/dev/null; }

nice -n 19 ./fs-trial -np -nonat -nc -nf -conf /mnt/conf -log /mnt/r -db /mnt/r -run /mnt/r -storage /mnt/r -scripts /mnt/r \
    -temp /mnt/r -cache /mnt/r -recordings /mnt/r -grammar /mnt/r -sounds /mnt/r -htdocs /mnt/r -mod /mnt/mod -certs /mnt/r > r/out 2>&1 &
fs_pid=$!
for i in $(seq 80); do [ "$(fs 'sofia status' | grep -c RUNNING)" = 2 ] && break; sleep 0.25; done
[ "$(fs 'sofia status' | grep -c RUNNING)" = 2 ] || { echo "it does not start"; tail -n 5 r/out; tail -n 20 r/freeswitch.log; exit 1; }
used=$(grep -m1 -o '/[^ ]*mod_sofia.so' /proc/$fs_pid/maps)
cmp -s "$used" "$2" || cmp -s mod/mod_sofia.so "$2" || { echo "it uses another module: $used"; exit 1; }
echo "module: starts, both profiles run ($(fs version | head -n 1))"

python3 ua.py operator & python3 ua.py operator 127.0.0.7 &
sleep 0.5; bad=0
nice -n 19 python3 ua.py dialer 4 20 all || bad=1
nice -n 19 python3 ua.py dialer 4 20 all in || bad=1
sleep 2
kill -0 $fs_pid 2>/dev/null || { echo "it crashed"; tail -n 20 r/freeswitch.log; exit 1; }
left=$(fs 'show channels count' | awk 'NF {print $1; exit}')
[ "$left" = 0 ] || { echo "channels that did not end: ${left:-no answer}"; bad=1; }
# one kind of call is a redirect without a target; FreeSWITCH has to complain about that
if grep -aE '\[(ERR|CRIT|ALERT)\]' r/freeswitch.log | grep -av 'Missing contact header in redirect request' | cut -c1-200 | head -n 8 | grep .; then echo "errors in the log"; bad=1; fi
kill $fs_pid; for i in $(seq 40); do kill -0 $fs_pid 2>/dev/null || break; sleep 0.25; done
exit $bad
