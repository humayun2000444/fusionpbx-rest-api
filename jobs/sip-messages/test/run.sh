#!/bin/bash
# test with a private PostgreSQL in a temporary folder and invented data: off, off again, on, a foreign difference, standby
set -uo pipefail; export LC_ALL=C; H=$(cd "$(dirname "$0")/.." && pwd); T=$(mktemp -d); chmod 755 "$T"; I=$(ls -d /usr/lib/postgresql/*/bin | tail -1); ok=0; bad=0
[ "$(id -u)" != 0 ] || { echo "run it as a normal user"; exit 2; }
trap '"$I/pg_ctl" -D "$T/db" -m immediate stop >/dev/null 2>&1; rm -rf "$T"' EXIT
"$I/initdb" -D "$T/db" -A trust -U postgres >/dev/null && "$I/pg_ctl" -D "$T/db" -o "-k $T -c listen_addresses=''" -l "$T/log" -w start >/dev/null || { cat "$T/log"; exit 1; }
sql() { psql -X -q -At -h "$T" -U postgres -d fusionpbx "$@"; }
mkdir -p "$T/bin" "$T/cache" "$T/backup"
# the real programs are replaced by small stand-ins; the config comes from the private database like the Lua script does it
cat > "$T/bin/sudo" <<X
#!/bin/bash
[ "\$1" = -u ] && shift 2; p=\$1; shift; exec \$p -h "$T" -U postgres "\$@"
X
printf '#!/bin/bash\n[ "$1" = -u ] && { echo 0; exit; }; exec /usr/bin/id "$@"\n' > "$T/bin/id"
printf '#!/bin/bash\n[ -e "%s/running" ]\n' "$T" > "$T/bin/systemctl"
cat > "$T/bin/fs_cli" <<X
#!/bin/bash
c="$T/cache/configuration.sofia.conf.test"
case "\$2" in
 xml_locate*) [ -s "\$c" ] || { [ -e "$T/broken" ] || python3 -I "$T/mk.py" > "\$c"; }; cat "\$c" 2>/dev/null;;
 "sofia status") psql -X -At -h "$T" -U postgres -d fusionpbx -c "select distinct sip_profile_name from v_sip_profiles order by 1" | sed 's/.*/   &  profile  sip:x@127.0.0.1:1  RUNNING (0)/';;
 *rescan) echo "\$2" >> "$T/rescans"; echo "+OK scan complete";;
 *) echo "7 total.";;
esac
X
cat > "$T/mk.py" <<X
import subprocess
q=lambda s:[l.split('|') for l in subprocess.run(['psql','-X','-At','-h','$T','-U','postgres','-d','fusionpbx','-c',s],capture_output=True,text=True).stdout.splitlines()]
print('<configuration name="sofia.conf"><profiles>')
for u,n in q("select sip_profile_uuid,sip_profile_name from v_sip_profiles order by 2"):
    print('<profile name="%s"><gateways><gateway name="g1"><param name="password" value="invented"/></gateway></gateways><settings>'%n+''.join('<param name="%s" value="%s"/>'%(a,b) for a,b in q("select sip_profile_setting_name,sip_profile_setting_value from v_sip_profile_settings where sip_profile_uuid='%s' and sip_profile_setting_enabled::text='true' order by 1"%u))+'</settings></profile>')
print('</profiles></configuration>')
X
chmod 755 "$T"/bin/*
sed -e "s#/var/backups/sip-messages#$T/backup#" -e "s#/var/cache/fusionpbx#$T/cache#" "$H/sip-messages.sh" > "$T/sip-messages.sh"; cp "$H/compare.py" "$T/"; echo 'print("probe")' > "$T/probe.py"
run() { PATH="$T/bin:$PATH" bash "$T/sip-messages.sh" "$@" > "$T/out" 2>&1; echo $?; }
chat() { sql -c "select string_agg(v,',' order by v) from (select p.sip_profile_name||'='||coalesce(s.sip_profile_setting_value,'-') v from v_sip_profiles p left join v_sip_profile_settings s on s.sip_profile_uuid=p.sip_profile_uuid and s.sip_profile_setting_name='enable-chat') x"; }
is() { if [ "$2" = "$3" ]; then ok=$((ok+1)); else bad=$((bad+1)); echo "WRONG ($kind) $1: got [$2] want [$3]"; tail -5 "$T/out"; fi; }
for kind in text boolean; do
  psql -X -q -h "$T" -U postgres -d postgres -c "drop database if exists fusionpbx" -c "create database fusionpbx"
  sql -c "create table v_sip_profiles (sip_profile_uuid uuid primary key, sip_profile_name text, sip_profile_enabled $kind)" -c "create table v_sip_profile_settings (sip_profile_setting_uuid uuid primary key, sip_profile_uuid uuid, sip_profile_setting_name text, sip_profile_setting_value text, sip_profile_setting_enabled $kind, sip_profile_setting_description text, insert_date timestamptz, insert_user uuid, update_date timestamptz, update_user uuid)" \
      -c "insert into v_sip_profiles select gen_random_uuid(), n, 'true' from unnest(array['external','internal']) n" -c "insert into v_sip_profile_settings select gen_random_uuid(), sip_profile_uuid, 'sip-port', '5060', 'true' from v_sip_profiles"
  rm -f "$T"/cache/* "$T/rescans" "$T/broken"; touch "$T/running"; dump() { sql -c "select * from v_sip_profile_settings order by 1" | md5sum; }
  a=$(dump); is "look" "$(run)" 0; is "look changes nothing" "$(dump)" "$a"
  is "off" "$(run --off)" 0; is "off is stored" "$(chat)" "external=false,internal=false"; is "both profiles re-read" "$(wc -l < "$T/rescans")" 2; is "running config" "$(grep -c 'enable-chat" value="false"' "$T"/cache/*)" 2
  is "off again" "$(run --off)" 0; is "still one row each" "$(sql -c "select count(*) from v_sip_profile_settings where sip_profile_setting_name='enable-chat'")" 2
  is "on" "$(run --on)" 0; is "on is stored" "$(chat)" "external=true,internal=true"
  rm -f "$T/rescans"; b=$(dump); c=$(md5sum < "$T/cache/configuration.sofia.conf.test"); sql -c "update v_sip_profile_settings set sip_profile_setting_value='5999' where sip_profile_setting_name='sip-port'"; b=$(dump)
  is "foreign difference: refuses" "$(run --off)" 1; is "foreign difference: database as before" "$(dump)" "$b"; is "foreign difference: stored config as before" "$(md5sum < "$T/cache/configuration.sofia.conf.test")" "$c"; is "foreign difference: nothing re-read" "$([ -e "$T/rescans" ] && echo yes || echo no)" no; is "names the setting" "$(grep -c 'sip-port' "$T/out")" 1; is "shows no value" "$(grep -cE '5999|invented' "$T/out")" 0
  sql -c "update v_sip_profile_settings set sip_profile_setting_value='5060' where sip_profile_setting_name='sip-port'"; b=$(dump); touch "$T/broken"
  is "no config comes: refuses" "$(run --off)" 1; is "no config comes: database as before" "$(dump)" "$b"; is "no config comes: stored config as before" "$(md5sum < "$T/cache/configuration.sofia.conf.test")" "$c"; rm -f "$T/broken" "$T/running"
  rm -f "$T"/cache/*; touch "$T/running"; is "stored config missing at the start: off" "$(run --off)" 0; is "stored config missing: stored" "$(chat)" "external=false,internal=false"; is "stored config missing: on" "$(run --on)" 0
  rm -f "$T/rescans" "$T/running"
  is "standby: off" "$(run --off)" 0; is "standby: stored" "$(chat)" "external=false,internal=false"; is "standby: nothing re-read" "$([ -e "$T/rescans" ] && echo yes || echo no)" no; is "wrong option" "$(run --abc)" 1
  b=$(dump); sql -c "alter database fusionpbx set default_transaction_read_only=on"; is "read-only copy, setting there: nothing to do" "$(run --off)" 0; is "read-only copy, setting not there: refuses" "$(run --on)" 1; is "read-only copy: look" "$(run)" 0; is "read-only copy: database as before" "$(dump)" "$b"
  is "read-only copy: no errors shown" "$(run --off >/dev/null; grep -c ERROR "$T/out")" 0; psql -X -q -h "$T" -U postgres -d postgres -c "set default_transaction_read_only=off" -c "alter database fusionpbx reset default_transaction_read_only"
done
is "backups only for the owner" "$(find "$T/backup" -perm /077 | wc -l)" 0
echo "right: $ok  wrong: $bad"; [ $bad = 0 ]
