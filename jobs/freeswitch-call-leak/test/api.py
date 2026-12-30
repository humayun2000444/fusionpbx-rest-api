#!/usr/bin/env python3
"""calls that the PBX itself starts, like a dialer does:  api.py <calls per kind> <calls per second> [kinds]"""
import random, re, socket, sys, time
KINDS = sys.argv[3].split(',') if len(sys.argv) > 3 and sys.argv[3] != 'all' else '10 11 12 13 14 15 16 17 18 19 20 21 22 23 25 26 27 30 31 40 41 42 44 70'.split()
random.seed(11); s = socket.create_connection(('127.0.0.1', 8021)); f = s.makefile('rwb'); buf = ''
def head():
    h = {}
    while True:
        l = f.readline().decode().strip()
        if not l: return h
        k, _, v = l.partition(':'); h[k] = v.strip()
head(); f.write(b'auth ClueCon\n\n'); f.flush(); assert 'OK' in head().get('Reply-Text', '')
todo = [(k, i) for i in range(int(sys.argv[1])) for k in KINDS]; random.shuffle(todo); t0 = time.time(); ok = 0
for j, (k, i) in enumerate(todo):
    d = t0 + j / float(sys.argv[2]) - time.time()
    if d > 0: time.sleep(d)
    num = '%s%07d' % (k, i); gw = 'sofia/gateway/op/%s' % num if i % 2 else 'sofia/internal/%s@127.0.0.7:5060' % num
    f.write(('bgapi originate {originate_timeout=%d,ignore_early_media=%s,origination_caller_id_number=09600000001%s}%s &%s\n\n' % (random.choice((1, 1, 2)), random.choice(('true', 'false')), ',outbound_redirect_fatal=true' if k == '26' else '', gw, random.choice(('park()', 'playback(silence_stream://400)', 'hangup()')))).encode()); f.flush()
    ok += 'OK' in head().get('Reply-Text', '')
time.sleep(3); f.write(b'api hupall NORMAL_CLEARING\n\n'); f.flush()
print('%d calls started by the PBX in %.0f s (accepted: %d)' % (len(todo), time.time() - t0, ok))
