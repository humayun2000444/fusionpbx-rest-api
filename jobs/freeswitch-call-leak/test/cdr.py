#!/usr/bin/env python3
"""what the call records say, per kind of call and leg:  cdr.py <folder>"""
import sys, os, re, collections, urllib.parse, xml.etree.ElementTree as E
V = ['hangup_cause', 'hangup_cause_q850', 'sip_hangup_disposition', 'sip_term_status', 'proto_specific_hangup_cause', 'bridge_hangup_cause', 'last_bridge_hangup_cause', 'originate_disposition', 'sip_invite_failure_status', 'sip_hangup_phrase', 'endpoint_disposition', 'sip_reason', 'sip_use_gateway']
res = collections.defaultdict(collections.Counter); n = 0
for f in os.listdir(sys.argv[1]):
    try: r = E.fromstring(open(os.path.join(sys.argv[1], f), encoding='latin-1').read().replace('nolocal:', 'nolocal_').split('?>', 1)[-1])
    except E.ParseError: print('unreadable record'); continue
    n += 1; v = {x.tag: urllib.parse.unquote(x.text or '') for x in r.find('variables')}
    num = v.get('sip_req_user') or v.get('sip_to_user') or '?'; k = num[:2]
    if v.get('direction') == 'outbound' and k not in ('40', '15', '30'): num = v.get('sip_to_user') or num; k = num[:2]
    a = 'answered' if v.get('billsec', '0') != '0' or v.get('answer_uepoch', '0') != '0' else 'not answered'
    res[(k, v.get('direction', '?'))][' | '.join([a] + ['%s=%s' % (x, v[x]) for x in V if x in v])] += 1
print('records', n)
for k in sorted(res):
    for t, c in sorted(res[k].items()): print('%s %-8s %5d  %s' % (*k, c, t))
