#!/bin/bash
# Test bench for the patches sofia-*.patch. For a test machine that has FreeSWITCH 1.10.12 and sofia-sip 1.13.17
# built in /usr/src and installed, never for a PBX with customers. No root needed: everything runs in
# namespaces of its own (own network, own folders), with invented parties and calls.
#
#   prepare.sh           copies this folder and the sources to /tmp/call-leak-test and builds there:
#                        lib      the SIP library with a counter and a list of its entries
#                        v/old    the module as it is, with a trace of every event
#                        v/new    the same with the patches
#   cd /tmp/call-leak-test; bash go.sh old-4 new-4 new-forced      runs these parts at the same time (about a minute)
#   bash asan.sh         builds both once more with the memory checker, for the parts asan-*
#
# A part (parts/<name>) sets: MOD module, TH number of threads that take the events, N calls of each kind,
# CPS calls per second, KINDS (see ua.py) or all, DIR=in incoming calls, MAXS / SPS limits, STALL seconds the
# registration database is blocked, DELAY / DD waits at the critical places, so that the collisions happen
# often. The result says how many entries stayed and why. For the parts *-ping* see ping.sh.
set -e
H=$(cd "$(dirname "$(readlink -f "$0")")" && pwd); T=/tmp/call-leak-test
[ ! -e $T ] || { echo "$T exists already"; exit 1; }
mkdir -p -m 700 $T; mkdir -p $T/build $T/run $T/v; cd $T
cp -r "$H"/* .; cat "$H"/../sofia-*.patch > all.patch
cp -r --preserve=timestamps,mode,links /usr/src/freeswitch-1.10.12 build/fs
cp -r --preserve=timestamps,mode,links /usr/src/sofia-sip-1.13.17 build/sofia
python3 instr_sip.py build/sofia
find build/sofia/libsofia-sip-ua/nua \( -name 'nua_common.*o' -o -name 'nua_stack.*o' -o -name 'nua.*o' \) -delete
bash build.sh lib
bash mk.sh old - 1; bash mk.sh new all.patch 1
