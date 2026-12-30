#!/bin/bash
# mk.sh <variant> <patch file or -> <trace 0|1> : private copy of the module source, patched and built (v/<variant>)
cd /tmp/call-leak-test; M=src/mod/endpoints/mod_sofia; v=$1
rm -rf "/tmp/call-leak-test/v/${v:?}" "/tmp/call-leak-test/x.$v" && cp -r --preserve=timestamps,mode,links build/fs/$M v/$v && rm -f v/$v/*.lo v/$v/*.o v/$v/*.la v/$v/.libs/* && mkdir -p x.$v/src/mod/endpoints && ln -s $PWD/v/$v x.$v/$M || exit 1
[ "$2" = - ] || patch -s -p5 -d v/$v < $2 || exit 1
[ "$3" = 0 ] || python3 instr_mod.py x.$v || exit 1
bash build.sh mod $v > o.$v 2>&1; tail -n 2 o.$v | sed "s/^/$v: /"
