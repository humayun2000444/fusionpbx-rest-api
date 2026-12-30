#!/usr/bin/env python3
"""which entries stayed behind, per kind of call; with a trace also: why"""
import collections, os, re, struct, sys
sys.path.insert(0, '/mnt'); W = '/mnt/'
KIND = eval(re.search(r'(?s)KIND = (\{.*?\})', open(W + 'ua.py').read()).group(1))
left = {}
for port, name in (('5060', 'internal'), ('5080', 'external')):
    n = collections.Counter(); f = W + 'cnt/list.' + port
    last = open(W + 'cnt/count.' + port).read().split('\n')[-2].split()
    if not os.path.exists(f): print(name, 'no list'); continue
    for l in open(f):
        p = int(l.split()[0], 16); loc, rem = re.search(r'local=(\S+) remote=(\S+)', l).groups(); num = loc if re.fullmatch(r'\d{9}', loc) else rem
        if not re.fullmatch(r'\d{9}', num): n['other: ' + loc + ' ' + rem] += 1; continue
        n[num[:2]] += 1; left[p] = (name, num, l.strip())
    print('%s: %s entries left (all created so far %s, freed %s)' % (name, last[1], last[2], last[3]))
    for k, v in sorted(n.items()): print('   %5d  %s %s' % (v, k, KIND.get(k, '')))
print('memory: %d entries not freed that are no longer in a list' % (int(last[2]) - int(last[3]) - len(left)))
T = W + 'r/trace.bin'
if not os.path.exists(T): sys.exit()
ev = {}; i = None
for l in open('/usr/local/include/sofia-sip-1.13/sofia-sip/nua.h', errors='replace'):
    if 'typedef enum nua_event_e' in l: i = -1; continue
    if i is not None:
        m = re.match(r'\s*(nua_\w+)\s*(=\s*(-?\d+))?', l)
        if m: i = int(m.group(3)) if m.group(3) else i; ev[i] = m.group(1)[4:]; i += 1
        if '}' in l: break
W_ = dict(enumerate('- EV QSESS QMSG RUN NOSESS DOWN END HUP HUPEND NEW DESTROY BIND SDEST HNH NOPVT'.split()))
rec = struct.Struct('<QQQIHhiI'); tr = collections.defaultdict(list)
data = open(T, 'rb').read()
dl = collections.Counter(); term = collections.Counter(); lastrun = {}; tn = next(k for k, v in ev.items() if v == 'i_terminated'); un = collections.Counter()
for o in range(0, len(data) - rec.size + 1, rec.size):
    ts, nh, p, tid, w, e, st, _ = rec.unpack_from(data, o)
    if W_[w] == 'DESTROY': dl[st] += 1
    if W_[w] == 'RUN' and e == tn: term['handled'] += 1; lastrun[tid] = nh
    elif W_[w] in ('NOSESS', 'DOWN') and e == tn: term[{'NOSESS': 'session not reachable', 'DOWN': 'channel already down'}[W_[w]]] += 1
    if W_[w] in ('QSESS', 'QMSG'): un[(nh, e, st)] += 1
    if W_[w] == 'RUN' and un[(nh, e, st)] > 0: un[(nh, e, st)] -= 1
    if nh in left: tr[nh].append((ts, W_[w], ev.get(e, str(e)) if w in (1, 2, 3, 4, 5, 6, 7) else e, st, tid, p))
lost = collections.Counter(ev.get(k[1], str(k[1])) for k, v in un.items() if v > 0 for _ in range(v))
print('last events:', dict(term), '| events never handled:', dict(lost))
src = {}
for f in ('sofia.c', 'mod_sofia.c', 'sofia_reg.c', 'sofia_glue.c', 'sofia_presence.c'):
    try:
        for i, l in enumerate(open(os.path.dirname(os.path.dirname(os.environ.get('MOD', ''))) + '/' + f, errors='replace'), 1):
            if 'nua_handle_destroy(' in l and '#define' not in l: src.setdefault(i, f)
    except OSError: pass
print('entries removed at:', ', '.join('%s:%d %d x' % (src.get(k, '?'), k, v) for k, v in sorted(dl.items())))
if not left: sys.exit()
def life(r):  # only the last life of this address
    s = 0
    for j, x in enumerate(r):
        if x[1] == 'NEW' or (x[1] == 'EV' and x[2] == 'i_invite' and x[5] == 0): s = j
    return r[s:]
sig = collections.Counter(); ex = {}
def what(r, name):
    a = [j for j, x in enumerate(r) if x[1] == 'EV' and x[2] == name]
    if not a: return name + ': never came'
    j = a[-1]; q = next((x[1] for x in r[j + 1:] if x[1] in ('QSESS', 'QMSG') and x[2] == name and x[4] == r[j][4]), 'none')
    run = next((k for k in range(j + 1, len(r)) if r[k][1] == 'RUN' and r[k][2] == name and r[k][3] == r[j][3]), None)
    if run is None: return '%s(%s): %s, never handled' % (name, r[j][3], q)
    o = []
    for x in r[run + 1:]:
        if x[4] != r[run][4]: continue
        if x[1] in ('NOSESS', 'DOWN', 'NOPVT', 'DESTROY'): o.append(x[1])
        if x[1] == 'BIND' and x[5] == 0: o.append('UNBIND')
        if x[1] in ('END', 'NOSESS'): 
            if x[1] == 'END': o.append('end')
            continue
        if x[1] in ('RUN', 'EV', 'HUP', 'QMSG', 'QSESS'): break
    he = next((k for k, x in enumerate(r) if x[1] == 'HUPEND'), None); hs = next((k for k, x in enumerate(r) if x[1] == 'HUP'), None)
    when = 'no hangup handler' if hs is None else 'before hangup handler' if run < hs else 'DURING hangup handler' if he is None or run < he else 'after hangup handler'
    return '%s(%s): %s, handled %s -> %s' % (name, r[j][3], q, when, '+'.join(o) or 'nothing')
for nh, r in tr.items():
    r = life(r); s = '%s | %s | %s' % (left[nh][0], what(r, 'i_state'), what(r, 'i_terminated'))
    s = re.sub(r'\(\d+\)', '', s); sig[s] += 1; ex.setdefault(s, (nh, r))
print('\nwhy they stayed (traced entries: %d of %d)' % (len(tr), len(left)))
for s, v in sig.most_common(14): print('   %5d  %s' % (v, s))
nex = int(os.environ.get('EX', '2'))
for s, v in sig.most_common(nex):
    nh, r = ex[s]; print('\nexample: %s %s\n   %s' % (left[nh][1], KIND.get(left[nh][1][:2]), left[nh][2])); t0 = r[0][0]
    for x in r[-int(os.environ.get('ROWS', '26')):]: print('   %10.3f ms  thread %-7d %-8s %s %s%s' % ((x[0] - t0) / 1e6, x[4], x[1], x[2], x[3], '' if x[5] else '  (no magic)' if x[1] in ('RUN', 'EV', 'BIND') else ''))
