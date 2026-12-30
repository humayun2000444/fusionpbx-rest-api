# cdrcmp.py <a> <b> : the same call records in both runs? Compares what a call report shows (answered, causes, SIP code, who ended it),
# per kind and direction. The files are run/<part>/cdr.txt of two parts with CDR=1
import sys,re,collections
KEEP=('answered','not answered','hangup_cause=','hangup_cause_q850=','sip_hangup_disposition=','sip_term_status=','proto_specific_hangup_cause=')
def rd(f):
    d=collections.defaultdict(collections.Counter)
    for l in open(f):
        m=re.match(r'(\S+) (\S+)\s+(\d+)  (.*)',l)
        if m: d[(m[1],m[2])][' | '.join(x for x in m[4].split(' | ') if x.startswith(KEEP))]+=int(m[3])
    return d
a,b=rd(sys.argv[1]),rd(sys.argv[2]); same=0
for k in sorted(set(a)|set(b)):
    if a[k]==b[k]: same+=1; continue
    print('kind %s %s:'%k)
    for t in sorted(set(a[k])|set(b[k])): print('   %4d %4d  %s'%(a[k][t],b[k][t],t))
print('groups with exactly the same counts: %d of %d'%(same,len(set(a)|set(b))))
