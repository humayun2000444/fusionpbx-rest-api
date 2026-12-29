#!/usr/bin/env python3
"""The FreeSWITCH files for SIP over TLS on the switch (see README.md).

install.sh and rollback.sh run this.

  conf.py plan       what apply would do; changes nothing
  conf.py apply      write the profile and the two dial settings
  conf.py rollback   take them out again
  conf.py status     which of the four places have the change (exit 1 if not all)
  conf.py verify     compares, for every phone registered now, what would be
                     dialled with and without the change; changes nothing

The profile internal-tls is a copy of the settings of internal, with the
differences in OVERRIDES and without the ones in DROP. It has no trunks and no
domain alias, so nothing that uses internal today changes.

The switch dials a phone with ${sofia_contact(*/user@domain)}, the list of its
registrations on every profile. The change puts [rtp_secure_media_outbound=
mandatory] in front of each one on internal-tls. Without a phone on TLS the
result is, letter by letter, the same as before.
"""
import os
import re
import subprocess
import sys
import xml.etree.ElementTree as ET

CONF = os.environ.get('FS_CONF', '/usr/local/freeswitch/conf')
FS_CLI = os.environ.get('FS_CLI', '/usr/local/freeswitch/bin/fs_cli')
CERT_DIR = os.environ.get('SIP_TLS_DST', '/etc/sip-tls/internal-tls')
DOMAIN = os.environ.get('SIP_DOMAIN', '103.95.96.98')

SOURCE = CONF + '/sip_profiles/internal.xml'
PROFILE = CONF + '/sip_profiles/internal-tls.xml'
MADE_BY = 'made by jobs/switch-sip-tls'

OVERRIDES = [
    ('sip-port', '5062'),               # FreeSWITCH wants one; tls-only does not open it
    ('tls', 'true'),
    ('tls-only', 'true'),
    ('tls-sip-port', '5061'),
    ('tls-cert-dir', CERT_DIR),         # agent.pem and cafile.pem
    ('tls-version', 'tlsv1.2,tlsv1.3'),
    ('tls-bind-params', 'transport=tls'),
    ('tls-verify-policy', 'none'),      # phones need no certificate of their own
    ('tcp-keepalive', '25000'),         # keeps the connection open through NAT (ms)
    ('auth-calls', 'true'),             # always a password ...
    ('accept-blind-reg', 'false'),
    ('accept-blind-auth', 'false'),
]
DROP = {
    'apply-inbound-acl',                # ... also for the trunk addresses in "domains"
    'apply-register-acl',
    'ws-binding', 'wss-binding',        # 5066 and 7443 belong to internal
    'tls-passphrase',
}
STOP = {'dbname', 'odbc-dsn'}           # two profiles must not share a registration table

PASSES = 3                              # TLS phones one account can have
MARK = '[rtp_secure_media_outbound=mandatory]'
IN_DIRECTORY = '${sofia_contact(*/${dialed_user}@${dialed_domain})}'
IN_DIALPLAN = '${sofia_contact(*/${destination_number}@' + DOMAIN + ')}'
# TelcoREST writes default.xml from defaultHelper.xml after each dialplan change in
# the portal, so the template has to have it too. It goes first.
EDITS = [
    (CONF + '/directory/default.xml', IN_DIRECTORY),
    (CONF + '/dialplan/defaultHelper.xml', IN_DIALPLAN),
    (CONF + '/dialplan/default.xml', IN_DIALPLAN),
]


def wrap(s):
    for _ in range(PASSES):
        s = '${regex(' + s + '|^((?:.*,)?)sofia/internal-tls/(.*)$|%1' + MARK + 'sofia/internal-tls/%2)}'
    return s


def abort(why):
    print('ABORT:    ' + why)
    sys.exit(1)


def read(path):
    with open(path, encoding='utf-8', newline='') as f:
        return f.read()


def write(path, text, like, before):
    """Replace the file in one step, with the owner and mode of `like`."""
    ET.fromstring(text)
    st = os.stat(like)
    tmp = path + '.tls-new'
    with open(tmp, 'w', encoding='utf-8', newline='') as f:
        f.write(text)
    os.chown(tmp, st.st_uid, st.st_gid)
    os.chmod(tmp, st.st_mode & 0o777 if path == like else 0o644)
    now = read(path) if os.path.exists(path) else None
    if now != before:
        os.unlink(tmp)
        abort(path + ' was changed by somebody else just now; run this again')
    os.rename(tmp, path)


def profile_text():
    settings = ET.parse(SOURCE).getroot().find('settings')
    params = [(p.get('name'), p.get('value')) for p in settings.iter('param')]
    names = [n for n, _ in params]
    if STOP & set(names):
        abort(SOURCE + ' has ' + ', '.join(sorted(STOP & set(names))) + '; look at that first')
    if dict(params).get('force-register-domain') != DOMAIN:
        abort(SOURCE + ' does not register phones as ' + DOMAIN)
    new = dict(OVERRIDES)
    out, seen = [], set()
    for n, v in params:
        if n in DROP or n in seen:
            continue
        seen.add(n)
        out.append((n, new.get(n, v)))
    out += [(n, v) for n, v in OVERRIDES if n not in seen]
    esc = lambda s: s.replace('&', '&amp;').replace('<', '&lt;').replace('"', '&quot;')
    return ('<!-- SIP over TLS for phones, port 5061. ' + MADE_BY + ' from internal.xml;\n'
            '     a change in internal.xml does not come here by itself: run install.sh again. -->\n'
            '<profile name="internal-tls">\n  <aliases/>\n  <gateways/>\n  <domains/>\n  <settings>\n'
            + ''.join('    <param name="%s" value="%s"/>\n' % (esc(n), esc(v)) for n, v in out)
            + '  </settings>\n</profile>\n')


def state(path, plain):
    """'new', 'old', or None when the file is not as this job knows it."""
    t = read(path)
    if t.count(wrap(plain)) == 1 and t.count(plain) == 1:
        return 'new'
    if t.count(plain) == 1 and MARK not in t:
        return 'old'
    return None


def fs(cmd):
    r = subprocess.run([FS_CLI, '-x', cmd], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=10)
    return r.stdout.decode('utf-8', 'replace').strip()


def registered():
    rows = [l.split('|') for l in fs('show registrations as delim |').splitlines()]
    if not rows or 'reg_user' not in rows[0]:
        return []
    u, d = rows[0].index('reg_user'), rows[0].index('realm')
    keys = {r[u] + '@' + r[d] for r in rows[1:] if len(r) == len(rows[0])}
    return sorted(k for k in keys if re.match(r'^[\w.+-]+@[\w.-]+$', k))


def verify():
    users, tls, bad = registered(), 0, []
    for k in users:
        for _ in range(3):              # a phone can register again in between
            a = fs('sofia_contact */' + k)
            b = fs('expand echo ' + wrap('${sofia_contact(*/' + k + ')}'))
            good = b == a.replace('sofia/internal-tls/', MARK + 'sofia/internal-tls/')
            if good:
                break
        tls += 'sofia/internal-tls/' in a
        if not good:
            bad.append(k)
    live = sum(MARK in fs('user_data ' + k + ' param dial-string') for k in users[:5])
    print('compare:  %d registered phones, %d on TLS: %s' % (
        len(users), tls, '%d WRONG: %s' % (len(bad), ' '.join(bad[:5])) if bad else 'all as expected'))
    print('live:     %d of %d looked at use the new dial setting' % (live, len(users[:5])))
    return 1 if bad or live != len(users[:5]) else 0


def main():
    cmd = sys.argv[1] if len(sys.argv) == 2 else ''
    if cmd == 'verify':
        return verify()
    if cmd not in ('plan', 'apply', 'rollback', 'status'):
        print(__doc__)
        return 2

    have = read(PROFILE) if os.path.exists(PROFILE) else None
    if have is not None and MADE_BY not in have:
        abort(PROFILE + ' exists and is not from this job')
    states = [(p, plain, state(p, plain)) for p, plain in EDITS]

    if cmd == 'status':
        print('profile:  ' + ('there' if have else 'MISSING'))
        for p, _, s in states:
            print('dial:     %s %s' % (p, {'new': 'has the change', 'old': 'does NOT have the change', None: 'is NOT as expected'}[s]))
        return 0 if have and all(s == 'new' for _, _, s in states) else 1

    for p, plain, s in states:
        if s is None:
            abort(p + ' does not have the dial setting this job knows (once): ' + plain)

    if cmd == 'rollback':
        for p, plain, s in reversed(states):
            if s == 'new':
                t = read(p)
                write(p, t.replace(wrap(plain), plain), p, t)
            print('dial:     ' + p + ' is as before')
        if have is not None:
            os.unlink(PROFILE)
        print('profile:  internal-tls.xml removed')
        return 0

    text = profile_text()
    if cmd == 'plan':
        src = {p.get('name'): p.get('value') for p in ET.parse(SOURCE).getroot().find('settings').iter('param')}
        new = {p.get('name'): p.get('value') for p in ET.fromstring(text).find('settings').iter('param')}
        print('profile:  ' + ('up to date' if have == text else 'would write ' + PROFILE) + ', internal with these differences:')
        for n in sorted(set(src) | set(new)):
            if src.get(n) != new.get(n):
                print('            %-20s %s -> %s' % (n, src.get(n, '(not set)'), new.get(n, '(not set)')))
        for p, _, s in states:
            print('dial:     ' + p + (' has the change already' if s == 'new' else ' would get encrypted audio for phones on TLS'))
        return 0

    if have != text:
        write(PROFILE, text, SOURCE, have)
    print('profile:  ' + PROFILE)
    for p, plain, s in states:
        if s == 'old':
            t = read(p)
            write(p, t.replace(plain, wrap(plain)), p, t)
        print('dial:     ' + p + ' has the change')
    return 0


sys.exit(main())
