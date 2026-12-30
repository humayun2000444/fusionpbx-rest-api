#!/bin/bash
# usage: build.sh lib | build.sh mod <variant dir>   (runs inside its own mount namespace; the real /usr/src is only read)
T=/tmp/call-leak-test; what=$1; v=$2
exec nice -n 19 unshare -Urm bash -c '
set -e; T='$T'; what='$what'; v='$v'
mount --bind $T/build/sofia /usr/src/sofia-sip-1.13.17
if [ $what = lib ]; then
  cd /usr/src/sofia-sip-1.13.17 && make -j4 -C libsofia-sip-ua > $T/build.lib.log 2>&1 || { tail -30 $T/build.lib.log; exit 1; }
  mkdir -p $T/lib && cp -P libsofia-sip-ua/.libs/libsofia-sip-ua.so* $T/lib/ && ls -la $T/lib
else
  mount --bind $T/build/fs /usr/src/freeswitch-1.10.12
  mount --bind $T/v/$v /usr/src/freeswitch-1.10.12/src/mod/endpoints/mod_sofia
  cd /usr/src/freeswitch-1.10.12/src/mod/endpoints/mod_sofia && make -j4 mod_sofia.la > $T/build.$v.log 2>&1 || { grep -nE "error|Error" $T/build.$v.log | head; tail -15 $T/build.$v.log; exit 1; }
  grep -c "libtool: compile" $T/build.$v.log || true; ls -la .libs/mod_sofia.so; md5sum .libs/mod_sofia.so
fi'
