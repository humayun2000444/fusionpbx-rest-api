# profile-files.py show|true|false <files>: shows or sets enable-chat in SIP profile files.
# Every other byte stays, also owner and rights. If one file is not understood, none is changed.
import sys,re,os
val,files=sys.argv[1],sys.argv[2:]; new=[]
for f in files:
    f=os.path.realpath(f); s=open(f,'rb').read(); n=os.path.basename(f)
    com=[m.span() for m in re.finditer(rb'<!--.*?-->',s,re.S)]; live=lambda r:[m for m in re.finditer(r,s) if not any(a<=m.start()<b for a,b in com)]
    top=live(rb'<settings\s*>'); par=live(rb'<param\s[^>]*\bname\s*=\s*"enable-chat"[^>]*>'); v=[re.search(rb'\bvalue\s*=\s*"([^"]*)"',m[0]) for m in par]
    if len(top)!=1 or len(par)>1 or not all(v): print('%s: not understood (%d settings blocks, %d enable-chat lines)'%(n,len(top),len(par))); sys.exit(1)
    if val=='show': print('%-26s enable-chat=%s'%(n,v[0][1].decode('latin-1') if v else 'not set = on')); continue
    b=val.encode()
    if par: a=par[0].start()+v[0].start(1); t=s[:a]+b+s[a+len(v[0][1]):]
    else: e=top[0].end(); w=re.match(rb'[ \t]*(\r?\n)([ \t]*)',s[e:]); t=s[:e]+(w[1]+w[2] if w else b'')+b'<param name="enable-chat" value="'+b+b'"/>'+s[e:]
    if t!=s: new.append((f,n,t))
for f,n,t in new:
    x=os.path.join(os.path.dirname(f),'.'+n+'.new'); o=os.stat(f)
    with open(x,'wb') as h: h.write(t)
    os.chown(x,o.st_uid,o.st_gid); os.chmod(x,o.st_mode&0o7777); os.replace(x,f)
if val!='show': print('files changed: %d of %d'%(len(new),len(files)))
