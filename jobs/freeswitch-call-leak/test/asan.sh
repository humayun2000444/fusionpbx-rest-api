#!/bin/bash
# asan.sh [variant ...] : a build of the SIP library and of the modules (new, old) that stops at any use of freed memory (gcc address sanitizer); test only
cd /tmp/call-leak-test; M=src/mod/endpoints/mod_sofia; V="${*:-new old}"
[ -f lib-asan/with_dd ] || { rm -rf /tmp/call-leak-test/build/sofia-asan /tmp/call-leak-test/lib-asan; cp -r --preserve=timestamps,mode,links build/sofia build/sofia-asan; find build/sofia-asan/libsofia-sip-ua \( -name '*.lo' -o -name '*.o' -o -name '*.la' -o -name '*.a' \) -delete; }
for v in $V; do rm -rf "/tmp/call-leak-test/v/${v:?}asan"; cp -r --preserve=timestamps,mode,links v/$v v/${v}asan; rm -f v/${v}asan/*.lo v/${v}asan/*.o v/${v}asan/*.la v/${v}asan/.libs/*; done
export F="-g -O1 -fsanitize=address --param asan-stack=0 -fno-omit-frame-pointer"
[ -f lib-asan/with_dd ] || nice -n 19 unshare -Urm bash -c 'mount --bind /tmp/call-leak-test/build/sofia-asan /usr/src/sofia-sip-1.13.17; cd /usr/src/sofia-sip-1.13.17 && make -j6 -C libsofia-sip-ua CFLAGS="$F -DSU_DEBUG=0" > /tmp/call-leak-test/build.libasan.log 2>&1; mkdir -p /tmp/call-leak-test/lib-asan; cp -P libsofia-sip-ua/.libs/libsofia-sip-ua.so* /tmp/call-leak-test/lib-asan/; touch /tmp/call-leak-test/lib-asan/with_dd' &
for v in $V; do V=${v}asan nice -n 19 unshare -Urm bash -c 'mount --bind /tmp/call-leak-test/build/fs /usr/src/freeswitch-1.10.12; mount --bind /tmp/call-leak-test/v/$V /usr/src/freeswitch-1.10.12/src/mod/endpoints/mod_sofia; cd /usr/src/freeswitch-1.10.12/src/mod/endpoints/mod_sofia && make -j3 mod_sofia.la CFLAGS="$F" > /tmp/call-leak-test/build.$V.log 2>&1' & done; wait
for v in $V; do ls -la v/${v}asan/.libs/mod_sofia.so; tail -n 1 build.${v}asan.log | cut -c1-200; done; gcc -print-file-name=libasan.so
