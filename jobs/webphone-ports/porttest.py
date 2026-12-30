# porttest.py --ready | <from-to>: asks the Janus of this machine for five calls to a listener on 127.0.0.1 and looks which sound ports it offers.
# No account, nobody is called, nothing leaves the machine.
import json,socket,urllib.request,random,re,sys,time
API='http://127.0.0.1:8088/janus'; rnd=lambda:'%012x'%random.getrandbits(48); get=lambda u,t:json.load(urllib.request.urlopen(API+u,timeout=t))
def post(path,**m): m['transaction']=rnd(); return json.load(urllib.request.urlopen(urllib.request.Request(API+path,json.dumps(m).encode(),{'Content-Type':'application/json'}),timeout=5))
info=get('/info',3)
if 'janus.plugin.sip' not in info.get('plugins',{}): print('the SIP part of Janus is not loaded'); sys.exit(1)
if sys.argv[1]=='--ready': print('ready, version',info.get('version_string')); sys.exit(0)
a,b=map(int,sys.argv[1].split('-'))
SDP='v=0\r\no=- 1 1 IN IP4 127.0.0.1\r\ns=-\r\nt=0 0\r\na=group:BUNDLE 0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 8 0\r\nc=IN IP4 0.0.0.0\r\na=ice-ufrag:abcd\r\na=ice-pwd:'+'a'*24+'\r\na=fingerprint:sha-256 '+':'.join(['AB']*32)+'\r\na=setup:actpass\r\na=mid:0\r\na=sendrecv\r\na=rtcp-mux\r\na=rtpmap:8 PCMA/8000\r\na=rtpmap:0 PCMU/8000\r\n'
def event(s,want):
    end=time.time()+5
    while time.time()<end:
        x=get(s+'?maxev=1',6).get('plugindata',{}).get('data',{}); r=x.get('result',{}).get('event') or ''
        if 'error' in x: raise RuntimeError('Janus says '+str(x['error']))
        if r==want: return
    raise RuntimeError('no event "%s"'%want)
def calls(n):
    # every call with a test phone of its own: after a call Janus needs a moment before the same phone can call again
    L=socket.socket(socket.AF_INET,socket.SOCK_DGRAM); L.bind(('127.0.0.1',0)); L.settimeout(4); got=[]; s='/%d'%post('',janus='create')['data']['id']
    try:
        ph=[s+'/%d'%post(s,janus='attach',plugin='janus.plugin.sip')['data']['id'] for i in range(n)]
        for i,h in enumerate(ph): post(h,janus='message',body={'request':'register','type':'guest','username':'sip:porttest%d@127.0.0.1'%i,'outbound_proxy':'sip:127.0.0.1:%d'%L.getsockname()[1]}); event(s,'registered')
        time.sleep(1)
        for i,h in enumerate(ph):
            post(h,janus='message',body={'request':'call','uri':'sip:to%d@127.0.0.1:%d'%(i,L.getsockname()[1])},jsep={'type':'offer','sdp':SDP})
            while True:
                m,x=L.recvfrom(9000); m=m.decode('latin-1')
                if m.startswith('INVITE sip:to%d@'%i): break
            got.append(int(re.search(r'(?m)^m=audio (\d+)',m)[1])); H=lambda n:'\r\n'.join(re.findall(r'(?im)^%s:.*?(?=\r?$)'%n,m))
            L.sendto(('SIP/2.0 486 Busy Here\r\n%s\r\n%s\r\n%s;tag=t%s\r\n%s\r\n%s\r\nContent-Length: 0\r\n\r\n'%(H('Via'),H('From'),H('To'),rnd(),H('Call-ID'),H('CSeq'))).encode(),x); event(s,'hangup')
        return got
    finally: L.close(); post(s,janus='destroy')
for k in range(3):
    try: got=calls(5); break
    except Exception as e: err='%s %s'%(type(e).__name__,e); time.sleep(1)
else: print('the test phone does not work:',err); sys.exit(1)
ok=all(a<=p<=b and p%2==0 for p in got); print('%s: offered ports %s, wanted %d-%d'%('OK' if ok else 'WRONG',' '.join(map(str,got)),a,b)); sys.exit(0 if ok else 1)
