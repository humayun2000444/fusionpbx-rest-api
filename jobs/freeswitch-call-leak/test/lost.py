# entries that were created but never freed and are in no list:  lost.py <run folder>
import sys,struct,collections,re
R=sys.argv[1]; live={}
for l in open(R+'/cnt/handles.log'):
    a=l.split()
    if len(a)<3: continue
    if a[0]=='+': live[a[1]]=int(a[2])
    else: live.pop(a[1],None)
inlist=set()
for p in ('5060','5080'): inlist|={l.split()[0] for l in open(R+'/cnt/list.'+p)}
lost=[(t,h) for h,t in live.items() if h not in inlist]; end=max(int(l.split()[2]) for l in open(R+'/cnt/handles.log') if len(l.split())>2)
print('lost:',len(lost))
W=dict(enumerate('- EV QSESS QMSG RUN NOSESS DOWN END HUP HUPEND NEW DESTROY BIND SDEST HNH NOPVT'.split()))
rec=struct.Struct('<QQQIHhiI'); d=open(R+'/r/trace.bin','rb').read()
for t,h in lost[:3]:
    print(h,'created %.1f s before the end'%((end-t)/1e6)); n=0; want=int(h,16); t0=None; rows=[]
    for o in range(0,len(d)-rec.size+1,rec.size):
        ts,nh,p,tid,w,e,st,_=rec.unpack_from(d,o)
        if nh==want: rows.append((ts,tid,W[w],e,st))
    rows=[r for r in rows if r[0]/1000>=t-1000]
    for r in rows[-26:]: print('   %9.3f ms thread %d %-8s ev=%d st=%d'%((r[0]/1000-t)/1000,r[1]%1000,*r[2:]))
