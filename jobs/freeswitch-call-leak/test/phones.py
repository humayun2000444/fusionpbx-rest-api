#!/usr/bin/env python3
"""invented phones for the test of the ping times
phones.py change <database> <seconds>              phones whose answer time changes; when a ping arrives, the time that
                                                   FreeSWITCH shows is compared with the real one of the ping before
phones.py many <database> <seconds> <phones>       many phones; only registers and answers"""
import asyncio, hashlib, random, re, sqlite3, sys, time, collections
MODE, DB, SECS = sys.argv[1], sys.argv[2], float(sys.argv[3]); random.seed(5)
FS = ('127.0.0.1', 5060); rnd = lambda: '%012x' % random.getrandbits(48)
def hdr(m, n):
    r = re.search(r'(?im)^(?:%s)[ \t]*:[ \t]*(.*?)\r?$' % n, m); return r.group(1) if r else ''
def hdrs(m, n): return re.findall(r'(?im)^(?:%s)[ \t]*:[ \t]*(.*?)\r?$' % n, m)
# what a phone does with its n-th ping: (seconds until the answer, answer) or None for silence
OK = '200 OK'
KINDS = {'slow, then fast': lambda n: (0.3 if n <= 4 else 0.005, OK), 'fast, then slow': lambda n: (0.005 if n <= 4 else 0.2, OK), 'always other': lambda n: ((0.004, 0.09, 0.25, 0.03, 0.15)[n % 5], OK),
         'busy (486)': lambda n: ((0.08, 0.01, 0.2)[n % 3], '486 Busy Here'), 'TCP': lambda n: (0.25 if n <= 4 else 0.01, OK), 'registers often': lambda n: (0.25 if n <= 4 else 0.01, OK),
         'registers anew': lambda n: (0.25 if n <= 4 else 0.01, OK), 'refuses for a while (404)': lambda n: (0.01, '404 Not Found') if 5 <= n <= 11 else (0.03, OK),
         'silent for a while': lambda n: None if 5 <= n <= 9 else (0.03, OK), 'silent from ping 6 on': lambda n: None if n >= 6 else (0.03, OK), 'never pinged': lambda n: (0.01, OK)}
if MODE == 'many': KINDS = {'many': lambda n: (random.uniform(0.003, 0.05), OK)}

class Phone(asyncio.Protocol, asyncio.DatagramProtocol):
    def __init__(s, kind, user):
        s.kind = kind; s.user = user; s.n = 0; s.last = None; s.good = s.bad = 0; s.first = []; s.seen = set(); s.regs = 0; s.new(); s.tcp = kind == 'TCP'; s.buf = b''; s.seq = []
    def new(s): s.cid = 'ph-%s-%s' % (s.user, rnd()); s.cs = 0; s.tag = rnd()
    def connection_made(s, t): s.t = t; s.me = t.get_extra_info('sockname')
    def send(s, x): s.t.write(x.encode()) if s.tcp else s.t.sendto(x.encode(), FS)
    def register(s, auth=''):
        s.cs += 1; w = 'TCP' if s.tcp else 'UDP'
        s.send('REGISTER sip:pbx.test SIP/2.0\r\nVia: SIP/2.0/%s %s:%d;rport;branch=z9hG4bK%s\r\nMax-Forwards: 70\r\nFrom: <sip:%s@pbx.test>;tag=%s\r\nTo: <sip:%s@pbx.test>\r\nContact: <sip:%s@%s:%d%s>\r\nCall-ID: %s\r\nCSeq: %d REGISTER\r\nExpires: 3600\r\n%sContent-Length: 0\r\n\r\n'
               % (w, s.me[0], s.me[1], rnd(), s.user, s.tag, s.user, s.user, s.me[0], s.me[1], ';transport=tcp' if s.tcp else '', s.cid, s.cs, auth))
    def data_received(s, d):
        s.buf += d
        while b'\r\n\r\n' in s.buf: m, _, s.buf = s.buf.partition(b'\r\n\r\n'); s.datagram_received(m + b'\r\n\r\n', FS)
    def datagram_received(s, d, a):
        m = d.decode('latin-1'); w = m.split(' ', 2)
        if w[0] == 'SIP/2.0':
            if w[1] == '401':
                h = hdr(m, 'WWW-Authenticate'); g = lambda k: re.search(k + r'="([^"]+)"', h)[1]; H = lambda x: hashlib.md5(x.encode()).hexdigest()
                r = H('%s:%s:00000001:abcd:auth:%s' % (H('%s:%s:invented-1' % (s.user, g('realm'))), g('nonce'), H('REGISTER:sip:pbx.test')))
                s.register('Authorization: Digest username="%s", realm="%s", nonce="%s", uri="sip:pbx.test", response="%s", algorithm=MD5, cnonce="abcd", qop=auth, nc=00000001\r\n' % (s.user, g('realm'), g('nonce'), r))
            elif w[1] == '200': s.regs += 1
            return
        if w[0] != 'OPTIONS' or hdr(m, 'Call-ID|i') in s.seen: return
        s.seen.add(hdr(m, 'Call-ID|i')); s.n += 1; now = time.time()
        if MODE == 'change' and s.last and now - s.last[0] > 0.7:
            shown = show(s.user); real = s.last[1] * 1000; ok = shown is not None and real - 1 <= shown <= real + 60
            s.good += ok; s.bad += not ok; s.seq.append('%d:%s/%s' % (s.n - 1, round(real), '-' if shown is None else round(shown)))
        x = KINDS[s.kind](s.n); s.last = None
        if x: asyncio.get_running_loop().call_later(x[0], s.answer, m, *x)
    def answer(s, m, dl, code):
        s.send('SIP/2.0 %s\r\n' % code + ''.join('Via: %s\r\n' % v for v in hdrs(m, 'Via|v')) + 'From: %s\r\nTo: %s;tag=%s\r\nCall-ID: %s\r\nCSeq: %s\r\nContent-Length: 0\r\n\r\n' % (hdr(m, 'From|f'), hdr(m, 'To|t'), rnd(), hdr(m, 'Call-ID|i'), hdr(m, 'CSeq')))
        s.last = (time.time(), dl)
def rows(q, *a):
    for _ in range(5):
        try:
            c = sqlite3.connect('file:%s?mode=ro' % DB, uri=True, timeout=1)
            try: return c.execute(q, a).fetchall()
            finally: c.close()
        except sqlite3.Error: time.sleep(0.02)
    return []
def show(u):
    r = rows('select ping_time from sip_registrations where sip_user=? order by expires desc', u); return r[0][0] / 1000 if r and r[0][0] is not None else None
async def main():
    L = asyncio.get_running_loop(); ph = []
    names = list(KINDS) if MODE == 'change' else ['many'] * int(sys.argv[4])
    for i, k in enumerate(names):
        p = Phone(k, str((29999 if k == 'never pinged' else 20001 + i)))
        if p.tcp: await L.create_connection(lambda: p, *FS)
        else: await L.create_datagram_endpoint(lambda: p, local_addr=('127.0.0.%d' % (10 + i % 200), 0))
        ph.append(p); p.register()
        if i % 20 == 19: await asyncio.sleep(0.1)
    if MODE == 'many':
        await asyncio.sleep(3); print('registered: %d of %d' % (sum(p.regs > 0 for p in ph), len(ph)), flush=True); await asyncio.sleep(SECS); print('pings answered: %d' % sum(p.n for p in ph)); return
    t0 = time.time(); states = collections.defaultdict(list); again = 0
    while time.time() - t0 < SECS:
        await asyncio.sleep(0.25)
        for u, st, c, pt in rows('select sip_user, ping_status, ping_count, ping_time from sip_registrations'):
            z = states[u]
            if not z or z[-1][1:] != (st, c): z.append((round(time.time() - t0), st, c))
        if time.time() - t0 > 4 * (again + 1):
            again += 1
            for p in ph:
                if p.kind == 'registers often': p.register()
                if p.kind == 'registers anew' and again % 4 == 3: p.new(); p.register()
    print('%-28s %6s %6s %6s  real/shown time in ms of the pings' % ('phone', 'pings', 'right', 'wrong')); g = b = 0
    for p in ph:
        g += p.good; b += p.bad; print('%-28s %6d %6d %6d  %s' % (p.kind, p.n, p.good, p.bad, ' '.join(p.seq[-14:])))
    print('RESULT shown time right %d, wrong %d' % (g, b))
    for p in ph:
        if 'while' in p.kind or 'silent' in p.kind or p.kind == 'never pinged': print('state of %-26s %s, time now %s' % (p.kind, ' > '.join('%ds %s %s' % x for x in states[p.user]), show(p.user)))
    regs = [p.kind for p in ph if not p.regs]; print('not registered: %s' % (', '.join(regs) or 'none'))
asyncio.run(main())
