#!/usr/bin/env python3
"""invented SIP parties for the leak test
ua.py operator [address]                                           answers calls; the first two digits of the number say how
ua.py dialer <calls per kind> <calls per second> <kinds> [in]      makes calls; "in" = incoming calls from the operator to a phone"""
import asyncio, hashlib, random, re, sys, time, collections
FS = ('127.0.0.1', 5060); random.seed(7)
KIND = {'10': 'reject 403', '11': 'reject 603', '12': 'reject 404', '13': 'reject 480 cause 16', '14': 'reject 480 cause 31', '15': 'reject 486', '16': 'reject 503',
        '17': '183 then 480 cause 16', '18': '183 then 480 cause 31', '19': '183 then 486', '20': '183 then 403',
        '30': '183, caller cancels', '31': '180, caller cancels', '32': 'caller cancels at once', '33': 'cancel and reject collide', '34': 'cancel just before the reject', '35': 'cancel and answer collide',
        '21': 'redirect 302, then answered', '22': 'redirect 302, then 486', '23': 'provider wants a password', '24': 'redirect 302, caller cancels',
        '25': 'redirect 302 to a number on the PBX', '26': 'redirect 302, not followed', '27': 'redirect 302 without a target',
        '40': 'answer, caller hangs up', '41': 'answer, callee hangs up', '42': 'answer, both hang up',
        '44': 'answer, callee puts on hold, hangs up', '45': 'answer, caller transfers the call',
        '53': 'dialplan refuses with 403', '54': 'dialplan refuses with 486',
        '50': 'wrong password', '51': 'no answer to the 407', '52': 'unknown user',
        '60': 'provider silent, caller cancels', '61': 'provider never sends the final reply after CANCEL', '62': 'provider dead', '63': 'BYE to the caller gets lost', '64': 'BYE to the provider gets lost',
        '70': 'random answers and hang-ups at random moments'}
SLOW = {'60', '61', '62', '63', '64'}; EXTRA = SLOW | {'35', '70'}
CODES = [400, 402, 403, 404, 405, 406, 408, 410, 413, 415, 416, 420, 421, 423, 480, 481, 482, 483, 484, 485, 486, 487, 488, 491, 493, 500, 501, 502, 503, 504, 505, 600, 603, 604, 606, 401, 407]
UP = {'hung up', 'BYE from PBX'}; T = ' after the transfer'
WANT = {'10': '403', '11': '603', '12': '404', '13': '480', '14': '480', '15': '486', '16': '503', '17': '480', '18': '480', '19': '486', '20': '403', '21': UP, '22': '486', '23': UP, '24': '487', '25': '486', '26': '302', '27': '302',
        '30': '487', '31': '487', '32': '487', '33': {'487', '480'}, '34': {'487', '480'}, '35': '487', '40': UP, '41': UP, '42': UP, '44': UP, '45': {'hung up' + T, 'BYE from PBX' + T}, '50': '403', '51': '407, gave up', '52': '403', '53': '403', '54': '486',
        '60': '487', '61': '487', '62': '408', '63': 'BYE from PBX, not answered', '64': UP}
IN = ['10', '12', '13', '15', '17', '19', '21', '25', '26', '27', '30', '31', '33', '34', '40', '41', '42', '44']
def hdr(m, n):
    r = re.search(r'(?im)^(?:%s)[ \t]*:[ \t]*(.*?)\r?$' % n, m); return r.group(1) if r else ''
def hdrs(m, n): return re.findall(r'(?im)^(?:%s)[ \t]*:[ \t]*(.*?)\r?$' % n, m)
rnd = lambda: '%012x' % random.getrandbits(48)
def sdp(ip, port): return 'v=0\r\no=- 1 1 IN IP4 %s\r\ns=-\r\nc=IN IP4 %s\r\nt=0 0\r\nm=audio %d RTP/AVP 8 0 101\r\na=rtpmap:8 PCMA/8000\r\na=rtpmap:0 PCMU/8000\r\na=rtpmap:101 telephone-event/8000\r\na=ptime:20\r\na=sendrecv\r\n' % (ip, ip, port)

class Operator(asyncio.DatagramProtocol):
    ip = '127.0.0.9'
    def __init__(s): s.c = {}; s.n = collections.Counter()
    def connection_made(s, t): s.t = t
    def reply(s, m, a, code, tag=None, extra='', body=''):
        out = 'SIP/2.0 %s\r\n' % code + ''.join('Via: %s\r\n' % v for v in hdrs(m, 'Via|v')) + 'From: %s\r\n' % hdr(m, 'From|f')
        to = hdr(m, 'To|t'); out += 'To: %s\r\n' % (to if 'tag=' in to or not tag else to + ';tag=' + tag)
        out += 'Call-ID: %s\r\nCSeq: %s\r\n' % (hdr(m, 'Call-ID|i'), hdr(m, 'CSeq')) + extra
        if body: out += 'Content-Type: application/sdp\r\n'
        s.t.sendto((out + 'Content-Length: %d\r\n\r\n' % len(body) + body).encode(), a)
    def final(s, cid, code, extra=''):
        c = s.c.get(cid)
        if c and not c['done']: c['done'] = 1; s.reply(c['m'], c['a'], code, c['tag'], extra)
    def prov(s, cid, *r):
        c = s.c[cid]
        if not c['done']: s.reply(c['m'], c['a'], r[0], c['tag'], *r[1:])
    def request(s, cid, meth, body=''):
        c = s.c[cid]; m = c['m']; con = re.search(r'<([^>]+)>', hdr(m, 'Contact|m')).group(1)
        s.t.sendto(('%s %s SIP/2.0\r\nVia: SIP/2.0/UDP %s:5060;branch=z9hG4bK%s\r\nMax-Forwards: 70\r\nFrom: %s;tag=%s\r\nTo: %s\r\nCall-ID: %s\r\nCSeq: 1 %s\r\nContact: <sip:op@%s:5060>\r\n%sContent-Length: %d\r\n\r\n%s' % (meth, con, s.ip, rnd(), hdr(m, 'To|t'), c['tag'], hdr(m, 'From|f'), cid, meth, s.ip, 'Content-Type: application/sdp\r\n' if body else '', len(body), body)).encode(), c['a'])
    def bye(s, cid):
        c = s.c.get(cid)
        if not c or c.get('bye'): return
        c['bye'] = 1; m = c['m']; to = hdr(m, 'To|t') + ';tag=' + c['tag']; fr = hdr(m, 'From|f')
        con = re.search(r'<([^>]+)>', hdr(m, 'Contact|m')).group(1)
        s.t.sendto(('BYE %s SIP/2.0\r\nVia: SIP/2.0/UDP %s:5060;branch=z9hG4bK%s\r\nMax-Forwards: 70\r\nFrom: %s\r\nTo: %s\r\nCall-ID: %s\r\nCSeq: 2 BYE\r\nReason: Q.850;cause=16;text="NORMAL_CLEARING"\r\nContent-Length: 0\r\n\r\n' % (con, s.ip, rnd(), to, fr, cid)).encode(), c['a'])
    def datagram_received(s, d, a):
        m = d.decode('latin-1'); L = asyncio.get_running_loop(); cid = hdr(m, 'Call-ID|i'); w = m.split(' ', 2)
        if w[0] == 'INVITE':
            num = re.match(r'sips?:(\d+)', w[1]).group(1); k = num[:2]; tag = rnd()
            if k in ('60', '62'):
                s.n[k] += 1; return
            old = s.c.get(cid)
            if old and (old['m'] == m or (old['k'] == k and k not in ('23',))): return
            if old and k == '23' and 'Proxy-Authorization' not in m: return
            s.c[cid] = c = dict(m=m, a=a, tag=tag, done=0, k=k); s.n[k] += 1
            con = 'Contact: <sip:op@%s:5060>\r\n' % s.ip; net = 0.0004; self_sdp = sdp(s.ip, 20000 + 2 * (s.n['x'] % 5000)); s.n['x'] += 1
            q = lambda x: 'Reason: Q.850;cause=%d\r\n' % x
            L.call_later(net, s.reply, m, a, '100 Trying')
            now = {'10': ('403 Forbidden', q(21)), '11': ('603 Decline', q(21)), '12': ('404 Not Found', q(1)), '13': ('480 Temporarily Unavailable', q(16)), '14': ('480 Temporarily Unavailable', q(31)), '15': ('486 Busy Here', q(17)), '16': ('503 Service Unavailable', q(34))}
            late = {'17': now['13'], '18': now['14'], '19': now['15'], '20': now['10']}
            if k in now: L.call_later(random.uniform(0.003, 0.06), s.final, cid, *now[k])
            elif k in ('21', '22', '24'): L.call_later(random.uniform(0.003, 0.03), s.final, cid, '302 Moved Temporarily', 'Contact: <sip:%s%s@%s:5060>\r\n' % ({'21': '40', '22': '15', '24': '30'}[k], num[2:], s.ip))
            elif k in ('25', '26', '27'): L.call_later(random.uniform(0.003, 0.03), s.final, cid, '302 Moved Temporarily', {'25': 'Contact: <sip:15%s@127.0.0.1:5060>\r\n' % num[2:], '26': 'Contact: <sip:15%s@%s:5060>\r\n' % (num[2:], s.ip), '27': ''}[k])
            elif k == '23' and 'Proxy-Authorization' not in m: L.call_later(0.003, s.final, cid, '407 Proxy Authentication Required', 'Proxy-Authenticate: Digest realm="op", nonce="%s", algorithm=MD5, qop="auth"\r\n' % rnd())
            elif k in late:
                L.call_later(random.uniform(0.01, 0.05), s.reply, m, a, '183 Session Progress', tag, con, self_sdp); L.call_later(random.uniform(0.3, 1.5), s.final, cid, *late[k])
            elif k == '31': L.call_later(0.01, s.reply, m, a, '180 Ringing', tag, con)
            elif k in ('30', '32', '61'): L.call_later(0.01, s.reply, m, a, '183 Session Progress', tag, con, self_sdp)
            elif k in ('33', '34'):
                L.call_later(0.01, s.reply, m, a, '183 Session Progress', tag, con, self_sdp); L.call_later(0.5 + random.uniform(-0.004, 0.004), s.final, cid, *now['13'])
            elif k == '35': c['sdp'] = (con, self_sdp); L.call_later(0.01, s.reply, m, a, '183 Session Progress', tag, con, self_sdp)
            elif k == '70':
                t = 0; R = random.random
                for _ in range(random.choice((0, 0, 1, 1, 2, 3))):
                    t += R() * 0.15; L.call_later(t, s.prov, cid, *(('180 Ringing', con) if R() < 0.4 else ('183 Session Progress', con, self_sdp)))
                t += R() * 0.4; x = R()
                if x < 0.4: L.call_later(t, s.ok, cid, con, self_sdp)
                elif x < 0.55:
                    to = '%s%s' % (random.choice(('70', '15', '40', '12')), num[2:])
                    L.call_later(t, s.final, cid, random.choice(('300 Multiple Choices', '301 Moved Permanently', '302 Moved Temporarily', '305 Use Proxy')), random.choice(('', 'Contact: <sip:%s@127.0.0.1:5060>\r\n' % to, 'Contact: <sip:%s@%s:5060>\r\n' % (to, s.ip))))
                elif x < 0.95: L.call_later(t, s.final, cid, '%d Whatever' % random.choice(CODES))
            elif k in ('40', '41', '42', '44', '45', '23', '63', '64'):
                L.call_later(0.01, s.reply, m, a, '183 Session Progress', tag, con, self_sdp); L.call_later(random.uniform(0.2, 0.5), s.ok, cid, con, self_sdp)
        elif w[0] == 'ACK':
            c = s.c.get(cid)
            if c and c.get('ok') and not c.get('acked'):
                c['acked'] = 1
                if c['k'] in ('41', '63'): L.call_later(random.uniform(0.3, 0.9), s.bye, cid)
                if c['k'] == '42': L.call_later(0.5 + random.uniform(-0.003, 0.003), s.bye, cid)
                if c['k'] == '70':
                    if random.random() < 0.5: L.call_later(random.random() * 0.4, s.bye, cid)
                    if random.random() < 0.3: L.call_later(random.random() * 0.4, s.request, cid, 'INVITE', sdp(s.ip, 20000).replace('sendrecv', 'sendonly'))
                if c['k'] == '44': L.call_later(0.2, s.request, cid, 'INVITE', sdp(s.ip, 20000).replace('sendrecv', 'sendonly'))
        elif w[0] == 'SIP/2.0':
            c = s.c.get(cid)
            if c and w[1] == '200' and hdr(m, 'CSeq').endswith('INVITE') and not c.get('held'): c['held'] = 1; s.request(cid, 'ACK'); c['k'] == '70' or L.call_later(random.uniform(0.2, 0.5), s.bye, cid)
        elif w[0] == 'CANCEL' and s.c.get(cid, {}).get('k') == '35': # the answer was on its way when the CANCEL came
            if not s.c[cid]['done']: x = [lambda: s.reply(m, a, '200 OK', 'x'), lambda: s.answer35(cid, *s.c[cid]['sdp'])]; random.shuffle(x); x[0](); L.call_later(random.uniform(0, 0.002), x[1])
        elif w[0] == 'CANCEL':
            s.reply(m, a, '200 OK', 'x')
            if s.c.get(cid, {}).get('k') != '61': L.call_later(0.0004, s.final, cid, '487 Request Terminated')
        elif w[0] == 'BYE' and s.c.get(cid, {}).get('k') == '64': pass
        elif w[0] in ('BYE', 'OPTIONS', 'INFO', 'UPDATE'):
            if w[0] == 'BYE' and s.c.get(cid, {}).get('k') == '35': s.count('ended by the PBX')
            L.call_later(0.0004, s.reply, m, a, '200 OK', 'x')
    def answer35(s, cid, con, body, n=0): # as the standard wants it: repeats the answer until the ACK; without one it ends the call (here after 4 s, not 32)
        c = s.c[cid]
        if n == 0: s.ok(cid, con, body)
        elif c.get('acked'): s.count('answer confirmed by the PBX'); return
        elif n > 3: s.count('answer never confirmed, the called party ends the call'); s.bye(cid); return
        else: s.reply(c['m'], c['a'], '200 OK', c['tag'], con, body)
        asyncio.get_running_loop().call_later((0.5, 1, 1, 1.5)[n], s.answer35, cid, con, body, n + 1)
    def count(s, what): s.n[what] += 1; open('called.%s' % s.ip, 'w').write(''.join('  called party: %s %d\n' % (k, v) for k, v in s.n.items() if ' ' in k))
    def ok(s, cid, con, body):
        c = s.c[cid]
        if not c['done']: c['done'] = 1; c['ok'] = 1; s.reply(c['m'], c['a'], '200 OK', c['tag'], con, body)

class Dialer(asyncio.DatagramProtocol):
    ip = '127.0.0.3'; port = 5060; fs = FS
    def __init__(s): s.c = {}; s.res = collections.defaultdict(collections.Counter)
    def connection_made(s, t): s.t = t
    def send(s, x): s.t.sendto(x.replace('%s:5060' % s.ip, '%s:%d' % (s.ip, s.port)).encode(), s.fs)
    def invite(s, c, auth=''):
        c['cseq'] += 1; c['br'] = 'z9hG4bK' + rnd(); body = sdp(s.ip, 30000 + 2 * (c['i'] % 8000)); c['tr'] = 'trying'
        s.send('INVITE sip:%s@pbx.test SIP/2.0\r\nVia: SIP/2.0/UDP %s:5060;rport;branch=%s\r\nMax-Forwards: 70\r\nFrom: <sip:10001@pbx.test>;tag=%s\r\nTo: <sip:%s@pbx.test>\r\nContact: <sip:10001@%s:5060>\r\nCall-ID: %s\r\nCSeq: %d INVITE\r\nAllow: OPTIONS, REGISTER, SUBSCRIBE, NOTIFY, PUBLISH, INVITE, ACK, BYE, CANCEL, UPDATE, PRACK, MESSAGE, REFER\r\nSupported: 100rel, timer, replaces, norefersub, histinfo\r\nSession-Expires: 1800\r\nMin-SE: 90\r\nUser-Agent: Asterisk PBX 22.7.0\r\n%sContent-Type: application/sdp\r\nContent-Length: %d\r\n\r\n%s'
               % (c['num'], s.ip, c['br'], c['tag'], c['num'], s.ip, c['cid'], c['cseq'], auth, len(body), body))
    def start(s, k, i):
        num = '%s%07d' % (k, i); cid = 'lk-%s-%s' % (num, rnd()); L = asyncio.get_running_loop(); s.c[cid] = c = dict(k=k, i=i, num=num, user='19999' if k == '52' else '10001', cid=cid, tag=rnd(), cseq=0, tr='', end='', t0=time.time()); s.invite(c)
        if k == '70' and s.port != 5060:
            if random.random() < 0.5: L.call_later(random.random() * 0.8, s.cancel, c)
            L.call_later(2, s.cancel, c)
    def ack(s, c, m, twoxx=False):
        s.send('ACK sip:%s@pbx.test SIP/2.0\r\nVia: SIP/2.0/UDP %s:5060;rport;branch=%s\r\nMax-Forwards: 70\r\nFrom: <sip:10001@pbx.test>;tag=%s\r\nTo: %s\r\nCall-ID: %s\r\nCSeq: %d ACK\r\nContent-Length: 0\r\n\r\n' % (c['num'], s.ip, 'z9hG4bK' + rnd() if twoxx else c['br'], c['tag'], hdr(m, 'To|t'), c['cid'], c['cseq']))
    def cancel(s, c):
        if c['tr'] not in ('trying', 'ringing') or c.get('canc'): return
        c['canc'] = 1
        s.send('CANCEL sip:%s@pbx.test SIP/2.0\r\nVia: SIP/2.0/UDP %s:5060;rport;branch=%s\r\nMax-Forwards: 70\r\nFrom: <sip:10001@pbx.test>;tag=%s\r\nTo: <sip:%s@pbx.test>\r\nCall-ID: %s\r\nCSeq: %d CANCEL\r\nContent-Length: 0\r\n\r\n' % (c['num'], s.ip, c['br'], c['tag'], c['num'], c['cid'], c['cseq']))
    def bye(s, c):
        if c.get('byed') or c['tr'] != 'up': return
        c['byed'] = 1
        s.send('BYE sip:%s@pbx.test SIP/2.0\r\nVia: SIP/2.0/UDP %s:5060;rport;branch=z9hG4bK%s\r\nMax-Forwards: 70\r\nFrom: <sip:10001@pbx.test>;tag=%s\r\nTo: %s\r\nCall-ID: %s\r\nCSeq: %d BYE\r\nContent-Length: 0\r\n\r\n' % (c['num'], s.ip, rnd(), c['tag'], c['to'], c['cid'], c['cseq'] + 1))
    def refer(s, c):
        if c['tr'] != 'up': return
        c['cseq'] += 1
        s.send('REFER sip:%s@pbx.test SIP/2.0\r\nVia: SIP/2.0/UDP %s:5060;rport;branch=z9hG4bK%s\r\nMax-Forwards: 70\r\nFrom: <sip:10001@pbx.test>;tag=%s\r\nTo: %s\r\nContact: <sip:10001@%s:5060>\r\nCall-ID: %s\r\nCSeq: %d REFER\r\nRefer-To: <sip:41%s@pbx.test>\r\nReferred-By: <sip:10001@pbx.test>\r\nContent-Length: 0\r\n\r\n' % (c['num'], s.ip, rnd(), c['tag'], c['to'], s.ip, c['cid'], c['cseq'], c['num'][2:]))
    def fin(s, c, r):
        if c.get('moved'): r += ' after the transfer'
        if not c['end']: c['end'] = r; s.res[c['k']][r] += 1
    def datagram_received(s, d, a):
        m = d.decode('latin-1'); L = asyncio.get_running_loop(); c = s.c.get(hdr(m, 'Call-ID|i')); w = m.split(' ', 2)
        if not c: return
        if w[0] == 'BYE' and c['k'] == '63': c['tr'] = 'done'; s.fin(c, 'BYE from PBX, not answered'); return
        if w[0] == 'BYE':
            s.send('SIP/2.0 200 OK\r\n' + ''.join('Via: %s\r\n' % v for v in hdrs(m, 'Via|v')) + 'From: %s\r\nTo: %s\r\nCall-ID: %s\r\nCSeq: %s\r\nContent-Length: 0\r\n\r\n' % (hdr(m, 'From|f'), hdr(m, 'To|t'), c['cid'], hdr(m, 'CSeq'))); c['tr'] = 'done'; s.fin(c, 'BYE from PBX'); return
        if w[0] in ('NOTIFY', 'INVITE', 'OPTIONS', 'INFO', 'UPDATE'):
            b = sdp(s.ip, 30000) if w[0] == 'INVITE' else ''
            s.send('SIP/2.0 200 OK\r\n' + ''.join('Via: %s\r\n' % v for v in hdrs(m, 'Via|v')) + 'From: %s\r\nTo: %s\r\nCall-ID: %s\r\nCSeq: %s\r\nContact: <sip:10001@%s:5060>\r\n%sContent-Length: %d\r\n\r\n%s' % (hdr(m, 'From|f'), hdr(m, 'To|t'), c['cid'], hdr(m, 'CSeq'), s.ip, 'Content-Type: application/sdp\r\n' if b else '', len(b), b))
            if w[0] == 'NOTIFY' and 'SIP/2.0 200' in m: c['moved'] = 1; L.call_later(random.uniform(0.01, 0.3), s.bye, c)
            return
        if w[0] != 'SIP/2.0': return
        code = int(w[1]); meth = hdr(m, 'CSeq').split()[-1]; cs = int(hdr(m, 'CSeq').split()[0])
        if meth == 'BYE': c['tr'] = 'done'; s.fin(c, 'hung up'); return
        if meth != 'INVITE': return
        if code < 200:
            if c['tr'] == 'trying' and code > 100:
                c['tr'] = 'ringing'
                if c['k'] in ('30', '31', '24', '35', '61'): L.call_later(random.uniform(0.3, 1.5), s.cancel, c)
                if c['k'] == '33': L.call_later(0.49 + random.uniform(-0.004, 0.004), s.cancel, c)
                if c['k'] == '34': L.call_later(0.49 - random.uniform(0, 0.025), s.cancel, c)
            return
        if code < 300:
            s.ack(c, m, True)
            if c['tr'] != 'up':
                c['tr'] = 'up'; c['to'] = hdr(m, 'To|t')
                if c['k'] in ('40', '21', '23', '64') or c.get('canc'): L.call_later(random.uniform(0.3, 0.9), s.bye, c)
                if c['k'] == '42': L.call_later(0.5 + random.uniform(-0.003, 0.003), s.bye, c)
                if c['k'] == '45': L.call_later(random.uniform(0.3, 0.6), s.refer, c); L.call_later(4, s.bye, c)
                if c['k'] == '70':
                    if random.random() < 0.6: L.call_later(random.random() * 0.4, s.bye, c)
                    if random.random() < 0.1: L.call_later(random.random() * 0.3, s.refer, c)
                    L.call_later(2.5, s.bye, c)
            return
        s.ack(c, m)
        if cs != c['cseq']: return
        if code == 407 and c['cseq'] == 1 and c['k'] == '51': c['tr'] = 'done'; s.fin(c, '407, gave up'); return
        if code == 407 and c['cseq'] == 1 and hdr(m, 'Proxy-Authenticate'):
            p = dict(re.findall(r'(\w+)="?([^",]+)"?', hdr(m, 'Proxy-Authenticate'))); h = lambda x: hashlib.md5(x.encode()).hexdigest(); uri = 'sip:%s@pbx.test' % c['num']; cn = rnd()
            r = h(':'.join((h('%s:%s:%s' % (c['user'], p['realm'], 'wrong' if c['k'] == '50' else 'invented-1')), p['nonce'], '00000001', cn, 'auth', h('INVITE:' + uri))))
            s.invite(c, 'Proxy-Authorization: Digest username="%s", realm="%s", nonce="%s", uri="%s", response="%s", algorithm=MD5, cnonce="%s", qop=auth, nc=00000001\r\n' % (c['user'], p['realm'], p['nonce'], uri, r, cn))
            if c['k'] == '32': L.call_later(random.uniform(0.0, 0.03), s.cancel, c)
            if c['k'] == '60': L.call_later(random.uniform(0.3, 1.0), s.cancel, c)
            if c['k'] == '70':
                if random.random() < 0.5: L.call_later(random.random() * 0.8, s.cancel, c)
                L.call_later(2, s.cancel, c)
            return
        c['tr'] = 'done'; s.fin(c, str(code))

async def main():
    L = asyncio.get_running_loop()
    if sys.argv[1] == 'operator':
        Operator.ip = sys.argv[2] if len(sys.argv) > 2 else '127.0.0.9'
        await L.create_datagram_endpoint(Operator, local_addr=(Operator.ip, 5060)); await asyncio.sleep(3600)
    if 'in' in sys.argv[5:]: Dialer.ip, Dialer.port, Dialer.fs = '127.0.0.9', 5062, ('127.0.0.1', 5080)
    n, cps, kinds = int(sys.argv[2]), float(sys.argv[3]), sys.argv[4].split(',') if len(sys.argv) > 4 and sys.argv[4] != 'all' else IN if 'in' in sys.argv[5:] else sorted(set(KIND) - EXTRA)
    tr, p = await L.create_datagram_endpoint(Dialer, local_addr=(Dialer.ip, Dialer.port))
    todo = [(k, i) for i in range(n) for k in kinds]; random.shuffle(todo); t0 = L.time()
    for j, (k, i) in enumerate(todo):
        d = t0 + j / cps - L.time()
        if d > 0: await asyncio.sleep(d)
        p.start(k, i)
    e = L.time() + (6 if not SLOW & set(kinds) else 40)
    while L.time() < e and any(not c['end'] for c in p.c.values()): await asyncio.sleep(0.2)
    print('%d calls in %.0f s' % (len(todo), L.time() - t0))
    ok = lambda c: c['end'] and (c['k'] == '70' or c['end'] == WANT[c['k']] or (isinstance(WANT[c['k']], set) and c['end'] in WANT[c['k']])); bad = [c for c in p.c.values() if not ok(c)]
    print('calls: %d of %d ended as they should%s' % (len(p.c) - len(bad), len(p.c), ', others: ' + ', '.join('%s %s' % (c['num'], c['end'] or 'no end') for c in bad[:5]) if bad else ''))
    for k in kinds: print('  %s %-26s %s  without end: %d' % (k, KIND[k], dict(p.res[k].most_common()), sum(1 for c in p.c.values() if c['k'] == k and not c['end'])))
    return 1 if bad else 0
sys.exit(asyncio.run(main()))
