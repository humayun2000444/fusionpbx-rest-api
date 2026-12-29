#!/usr/bin/env python3
"""blocks the registration database for some seconds while many small requests come in: the queue gets long and FreeSWITCH starts more queue threads"""
import random, socket, sqlite3, sys, time
db, sec, n = sys.argv[1], float(sys.argv[2]), int(sys.argv[3])
c = sqlite3.connect(db, timeout=5, isolation_level=None); c.execute('BEGIN EXCLUSIVE'); t0 = time.time()
s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM); s.bind(('127.0.0.4', 5060)); s.setblocking(False)
for i in range(n):
    r = '%012x' % random.getrandbits(48); m = 'REGISTER' if i % 2 else 'OPTIONS'
    s.sendto(('%s sip:pbx.test SIP/2.0\r\nVia: SIP/2.0/UDP 127.0.0.4:5060;rport;branch=z9hG4bK%s\r\nMax-Forwards: 70\r\nFrom: <sip:10001@pbx.test>;tag=%s\r\nTo: <sip:10001@pbx.test>\r\nCall-ID: fl-%s\r\nCSeq: 1 %s\r\nContact: <sip:10001@127.0.0.4:5060>\r\nExpires: 60\r\nContent-Length: 0\r\n\r\n' % (m, r, r, r, m)).encode(), ('127.0.0.1', 5060))
    if i % 10 == 9: time.sleep(0.8 * sec / n * 10)
while time.time() < t0 + sec: time.sleep(0.05)
c.execute('ROLLBACK'); print('database blocked for %.1f s, %d small requests sent' % (time.time() - t0, n))
