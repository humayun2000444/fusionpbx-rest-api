# harmless probe, run it on the PBX itself: one text message WITHOUT login to each SIP profile. 407 = text messages are handled after a login, 202 = thrown away at the door
import socket,random,subprocess,re,ssl,sys
rnd=lambda:'%08x'%random.getrandbits(32); st=subprocess.run(['fs_cli','-x','sofia status'],capture_output=True,text=True).stdout
def msg(ip,port,tr,lip,lp): return ('MESSAGE sip:probe@%s:%d SIP/2.0\r\nVia: SIP/2.0/%s %s:%d;rport;branch=z9hG4bK%s\r\nMax-Forwards: 70\r\nFrom: <sip:probe@probe.invalid>;tag=%s\r\nTo: <sip:probe@probe.invalid>\r\nCall-ID: %s\r\nCSeq: 1 MESSAGE\r\nContent-Type: text/plain\r\nContent-Length: 4\r\n\r\ntest'%(ip,port,tr,lip,lp,rnd()+rnd(),rnd(),rnd()+rnd())).encode()
for name,url in re.findall(r'^\s*(\S+)\s+profile\s+(\S+)',st,re.M):
    m=re.search(r'@(\[[^\]]+\]|[\d.]+):(\d+)',url); 
    if not m: print(name,url,'?'); continue
    ip=m[1].strip('[]'); port=int(m[2]); b=re.search(r'BIND-URL.*?maddr=([\d.]+)',subprocess.run(['fs_cli','-x','sofia status profile '+name],capture_output=True,text=True).stdout); ip=b[1] if b and b[1]!='0.0.0.0' and ':' not in ip else ip   # some profiles listen on another address
    v6=':' in ip; fam=socket.AF_INET6 if v6 else socket.AF_INET; tls='transport=tls' in url or port==5061; h='['+ip+']' if v6 else ip
    r='no answer'
    try:
        if tls:
            c=ssl.create_default_context(); c.check_hostname=False; c.verify_mode=ssl.CERT_NONE; s=c.wrap_socket(socket.create_connection((ip,port),4)); l=s.getsockname(); s.sendall(msg(h,port,'TLS',h,l[1])); s.settimeout(4); r=s.recv(4000).decode('latin-1').split('\r\n')[0]
        else:
            s=socket.socket(fam,socket.SOCK_DGRAM); s.connect((ip,port)); l=s.getsockname(); s.settimeout(3); s.send(msg(h,port,'UDP',h,l[1])); r=s.recv(4000).decode('latin-1').split('\r\n')[0]
    except Exception as e: r='no answer (%s)'%type(e).__name__
    print('%-14s %-8s port %d %s: %s'%(name,'TLS' if tls else 'UDP',port,'IPv6' if v6 else 'IPv4',r))
