#!/bin/bash
# go.sh <name>... : runs the parts at the same time; each part reads parts/<name>
T=/tmp/call-leak-test; cd $T
for p in "$@"; do rm -rf $T/run/$p; mkdir -p $T/run/$p; cp {freeswitch.xml,ua.py,analyze.py,inside.sh,ping.sh,phones.py,flood.py,cdr.py,api.py} $T/run/$p/; cp parts/$p $T/run/$p/env
(cd /; nice -n 19 timeout -k 3 ${LIMIT:-110} unshare -Urmnpf --mount-proc bash -c "mount --bind $T/run/$p /mnt && cd /mnt && bash \$(. ./env; echo \${RUN:-inside.sh})" > $T/run/$p.log 2>&1; echo "exit $?" >> $T/run/$p.log ) & done; wait
for p in "$@"; do echo "================ $p"; cut -c1-260 $T/run/$p.log; done; uptime
