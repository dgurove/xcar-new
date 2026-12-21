"""Разбор приветствий TLS из pcap (stdin): сколько с постквантовым ключом дошли целиком, по операторам (21.12.2026).

    ssh xcar-next "timeout 300 tcpdump -U -ni eth0 -s 300 -w - 'tcp dst port 443 and (tcp[tcpflags] & tcp-syn != 0 or len > 100)'" \
      | python3 deploy/hello-agg.py ops.json подпись      # ops.json — /var/lib/xcar/ops.json с прода
"""
import struct,sys,json,ipaddress
from collections import defaultdict
nets=[(ipaddress.ip_network(p),n) for p,n in json.load(open(sys.argv[1])).items()]
def op(ip):
    a=ipaddress.ip_address(ip)
    for n,name in nets:
        if a in n: return name
    return 'прочие'
data=sys.stdin.buffer.read(); off=24
link=struct.unpack('<I',data[20:24])[0] if len(data)>=24 else 1
hdr=16 if link==113 else 14
fl=defaultdict(lambda:{'decl':None,'got':0,'pq':False,'syn':False})
while off+16<=len(data):
    ts,us,incl,orig=struct.unpack('<IIII',data[off:off+16]); pkt=data[off+16:off+16+incl]; off+=16+incl
    ip=pkt[hdr:]
    if len(ip)<40 or ip[0]>>4!=4: continue
    ihl=(ip[0]&15)*4; tot=struct.unpack('>H',ip[2:4])[0]; tcp=ip[ihl:]; doff=(tcp[12]>>4)*4; pl=tcp[doff:]; plen=tot-ihl-doff
    src='.'.join(map(str,ip[12:16])); sp=struct.unpack('>H',tcp[:2])[0]; f=fl[(src,sp)]
    if tcp[13]&2: f['syn']=True
    if plen>0:
        if f['decl'] is None and len(pl)>=5 and pl[0]==0x16: f['decl']=struct.unpack('>H',pl[3:5])[0]+5; f['pq']=b'\x11\xec' in pl
        f['got']+=plen
agg=defaultdict(lambda:[0,0,0,0])
for (ip,_),v in fl.items():
    if not (v['syn'] and v['decl']): continue
    a=agg[op(ip)]; i=0 if v['pq'] else 2
    a[i]+=1; a[i+1]+= v['got']>=v['decl']
print(sys.argv[2], 'оператор: ML-KEM дошло/всего | без PQ дошло/всего')
for o,(p,pok,n,nok) in sorted(agg.items(), key=lambda x:-(x[1][0]+x[1][2])): print(f'  {o:<12} {pok}/{p} | {nok}/{n}')
