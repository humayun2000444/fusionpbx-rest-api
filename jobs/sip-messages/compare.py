# compares two sofia.conf files; the only allowed difference is the enable-chat setting; never prints a value of anything else (passwords!)
import sys,collections,xml.etree.ElementTree as E
def load(f):
    s=open(f,errors='replace').read()
    if '<profile ' not in s: print('no SIP profiles in',f.split('/')[-1]); sys.exit(1)
    r=E.fromstring(s[s.index('<'):s.rindex('>')+1]); c=collections.Counter()
    for p in r.iter('profile'):
        n=p.get('name'); c['profile '+n]+=1
        for x in p.findall('settings/param'): c[(n,'setting',x.get('name'),x.get('value'))]+=1
        for g in p.findall('gateways/gateway'):
            for x in g.iter('param'): c[(n,'gateway '+(g.get('name') or '?')[:8],x.get('name'),x.get('value'))]+=1
        for x in p.findall('domains/domain'): c[(n,'domain',x.get('name'),str(sorted(x.attrib.items())))]+=1
    for x in r.iter('global_settings'):
        for y in x.iter('param'): c[('global','setting',y.get('name'),y.get('value'))]+=1
    return c
a,b=load(sys.argv[1]),load(sys.argv[2]); want=sys.argv[3]; chat=lambda k:isinstance(k,tuple) and k[2]=='enable-chat'
off=[k for k in (a-b)+(b-a) if not chat(k)]; new=sorted(k[0] for k in b if chat(k) and k[3]==want); prof=sorted(k[8:] for k in b if isinstance(k,str))
print('compared: %d entries, profiles %s; enable-chat=%s in %s'%(sum(b.values()),' '.join(prof),want,' '.join(new)))
if off: print('other differences (names only):',sorted({(k[0],k[1],k[2]) if isinstance(k,tuple) else k for k in off})[:20])
sys.exit(0 if not off and new==prof and prof else 1)
