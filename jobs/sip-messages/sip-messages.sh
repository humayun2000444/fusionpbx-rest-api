#!/bin/bash
# Switches SIP text messages (SIP MESSAGE) off in all SIP profiles of this FusionPBX server. Calls and registrations stay; no restart.
#   sudo bash sip-messages.sh          only looks, changes nothing
#   sudo bash sip-messages.sh --off    switches text messages off
#   sudo bash sip-messages.sh --on     switches them on again
# On a standby node without a running FreeSWITCH only the database is changed; it counts from the next start.
set -euo pipefail; umask 077; D=$(cd "$(dirname "$0")" && pwd); export LC_ALL=C HOME=/root; cd /
B=/var/backups/sip-messages; C=/var/cache/fusionpbx
stop() { echo "ABORT: $*"; exit 1; }
[ "$(id -u)" = 0 ] || stop "run it with sudo"
case "${1:-}" in '') M=look;; --off) M=off; V=false;; --on) M=on; V=true;; *) stop "usage: sip-messages.sh [--off|--on]";; esac
q() { sudo -u postgres psql -X -v ON_ERROR_STOP=1 -At -F' ' fusionpbx -c "set statement_timeout='10s'" -c "$1" | grep -v '^SET$' || true; }
show() { q "select p.sip_profile_name, 'enabled='||p.sip_profile_enabled, 'enable-chat='||coalesce((select string_agg(s.sip_profile_setting_value||'('||s.sip_profile_setting_enabled||')',',') from v_sip_profile_settings s where s.sip_profile_uuid=p.sip_profile_uuid and s.sip_profile_setting_name='enable-chat'),'not set = on') from v_sip_profiles p order by 1"; }
profiles() { fs_cli -x 'sofia status' | awk '$2=="profile" && /RUNNING/{print $1}' | sort; }
state() { echo "calls $(fs_cli -x 'show calls count' | tr -dc 0-9), registrations $(fs_cli -x 'show registrations count' | tr -dc 0-9), profiles running $(profiles | wc -l), gateways $(fs_cli -x 'sofia status' | grep -c gateway || true)"; }
stored() { ls $C/configuration.sofia.conf.* 2>/dev/null | head -1 || true; }
config() { fs_cli -x 'xml_locate configuration configuration name sofia.conf' || true; }

systemctl is-active -q freeswitch && RUN=1 || RUN=0
echo "--- database"; show
if [ $RUN = 1 ]; then echo "--- now"; state; else echo "FreeSWITCH does not run on this node"; fi
if [ $M = look ]; then [ $RUN = 0 ] || python3 -I "$D/probe.py"; exit 0; fi
[ "$(q "select count(*) from v_sip_profiles")" -gt 0 ] || stop "no SIP profiles in the database"
if [ "$(q "select current_setting('transaction_read_only')")" = on ]; then
  echo "this database is a read-only copy of another server: run the script there, the setting arrives here by itself"
  n=$(q "select count(*) from v_sip_profiles p where not exists (select 1 from v_sip_profile_settings s where s.sip_profile_uuid=p.sip_profile_uuid and s.sip_profile_setting_name='enable-chat' and s.sip_profile_setting_value='$V' and s.sip_profile_setting_enabled::text='true')")
  [ "$n" = 0 ] && { echo "it is already here, nothing to do"; exit 0; } || stop "it is not here yet ($n profiles)"
fi

# save everything first; if anything goes wrong before the new config is accepted, all of it is put back
t=$(date +%Y%m%d-%H%M%S); install -d -m 700 $B $B/$t; f=$(stored)
[ -n "$f" ] || echo "note: no stored config on this server, so the comparison is with the database, not with the running state"
if [ $RUN = 1 ]; then config > $B/$t/config-before.xml; grep -q '<profile ' $B/$t/config-before.xml || stop "cannot read the config"; f=$(stored); fi
[ -z "$f" ] || cp -p "$f" $B/$t/cache-before
sudo -u postgres psql -X -At fusionpbx -c "copy (select * from v_sip_profile_settings where sip_profile_setting_name='enable-chat') to stdout" > $B/$t/rows-before.txt
back() {
  echo "going back to the state before"
  sudo -u postgres psql -X -q -v ON_ERROR_STOP=1 fusionpbx -c begin -c "delete from v_sip_profile_settings where sip_profile_setting_name='enable-chat'" -c "copy v_sip_profile_settings from stdin" -c commit < $B/$t/rows-before.txt
  [ -z "$f" ] || cp -p $B/$t/cache-before "$f"
}
UNDO=1; trap '[ $UNDO = 0 ] || back' EXIT
sudo -u postgres psql -X -q -v ON_ERROR_STOP=1 fusionpbx <<SQL
begin; set local statement_timeout='10s';
update v_sip_profile_settings set sip_profile_setting_value='$V', sip_profile_setting_enabled='true', update_date=now() where sip_profile_setting_name='enable-chat';
insert into v_sip_profile_settings (sip_profile_setting_uuid, sip_profile_uuid, sip_profile_setting_name, sip_profile_setting_value, sip_profile_setting_enabled, sip_profile_setting_description, insert_date)
 select gen_random_uuid(), p.sip_profile_uuid, 'enable-chat', '$V', 'true', 'SIP text messages between phones', now() from v_sip_profiles p
 where not exists (select 1 from v_sip_profile_settings s where s.sip_profile_uuid=p.sip_profile_uuid and s.sip_profile_setting_name='enable-chat');
commit;
SQL
[ -z "$f" ] || rm -f "$f"
if [ $RUN = 0 ]; then UNDO=0; show; echo "stored, counts from the next start of FreeSWITCH; backup: $B/$t"; exit 0; fi
config > $B/$t/config-after.xml
python3 -I "$D/compare.py" $B/$t/config-before.xml $B/$t/config-after.xml "$V" || stop "the new config is not the old one plus this setting, nothing went live"
UNDO=0

echo "--- live"; for p in $(profiles); do echo "$p: $(fs_cli -x "sofia profile $p rescan" | tr '\n' ' ')"; done
sleep 1; state; python3 -I "$D/probe.py"; show; echo "backup: $B/$t"
