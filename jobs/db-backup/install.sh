#!/bin/bash
#
# Working database backups on both CCL PBX nodes (see README.md). Run it on both,
# in any order.
#
#   install.sh --check   show the state and what would change; changes nothing
#   install.sh           do it
#
# Undo with rollback.sh.
set -euo pipefail
HERE=$(dirname "$(readlink -f "$0")")     # before the cd: it may be called by a relative path
cd /

DAILY=/etc/cron.daily
check=0
case "${1:-}" in
    --check) check=1 ;;
    "") ;;
    *) sed -n '2,10p' "$0"; exit 2 ;;
esac
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
node=$(ip -4 -o addr show | grep -oE '103\.95\.96\.(105|109)/' | head -1 | tr -d / || true)
[ -n "$node" ] || { echo "ABORT: this is neither .105 nor .109"; exit 1; }

pg() { runuser -u postgres -- psql -X -Atc "$1"; }
case "$(pg 'select pg_is_in_recovery()')" in t) role=standby ;; f) role=primary ;; *) echo "ABORT: cannot ask Postgres"; exit 1 ;; esac
echo "node:     $node, $role"

# The line both daily scripts get in place of their own copy of the password
LINE='export PGPASSWORD="$(sed -n '\''s/^[[:space:]]*database\.0\.password[[:space:]]*=[[:space:]]*//p'\'' /etc/fusionpbx/config.conf | head -1 | sed '\''s/[[:space:]]*$//'\'')"'
works() { ( eval "$1"; psql -X -h 127.0.0.1 -p 5432 -U fusionpbx fusionpbx -Atc 'select 1' 2>/dev/null ) | grep -qx 1; }
works "$LINE" || { echo "ABORT: the password in /etc/fusionpbx/config.conf does not work either"; exit 1; }
for f in fusionpbx-backup fusionpbx-maintenance; do
    [ -f "$DAILY/$f" ] || { echo "ABORT: no $DAILY/$f"; exit 1; }
    own=$(grep -m1 '^export PGPASSWORD=' "$DAILY/$f" || true)
    if ! grep -q '^export PGPASSWORD="[^$]' <<< "$own"; then echo "password: $f reads it from the configuration already"
    elif works "$own"; then echo "password: $f has its own copy, which still works"
    else echo "password: $f has its own copy, and Postgres refuses it"; fi
done

# keep doing, or not doing, the file backup
if grep -q '^package=' "$DAILY/fusionpbx-backup"; then
    package=$(sed -n 's/^package=//p' "$DAILY/fusionpbx-backup")
elif grep -qE '^[[:space:]]*tar ' "$DAILY/fusionpbx-backup"; then package=true; else package=false; fi
echo "files:    packed into a .tgz as well: $package (as before)"
echo "dumps:    $(find /var/backups/fusionpbx/postgresql -name 'fusionpbx_pgsql_*' -size +0 2>/dev/null | wc -l) good, $(find /var/backups/fusionpbx/postgresql -name 'fusionpbx_pgsql_*' -size 0 2>/dev/null | wc -l) empty"

confd=$(dirname "$(pg 'show config_file')")/conf.d
[ -d "$confd" ] && grep -qE "^\s*include_dir\s*=\s*'conf.d'" "$(dirname "$confd")/postgresql.conf" \
    || { echo "ABORT: Postgres does not read $confd"; exit 1; }
[ "$(pg 'select count(*) from pg_file_settings where error is not null')" = 0 ] \
    || { echo "ABORT: there is an error in the Postgres configuration files already (pg_file_settings)"; exit 1; }
echo "standby:  a query may hold up replication for $(pg 'show max_standby_streaming_delay'); $confd/standby-dump.conf makes that 15min"

[ "$check" = 0 ] || { echo "--check:  nothing was changed"; exit 0; }

B=/var/backups/fusionpbx-patches/$(date +%Y%m%d-%H%M%S)-db-backup
install -d -m 700 "$B"
cp -p "$DAILY/fusionpbx-backup" "$DAILY/fusionpbx-maintenance" "$B/"
echo "$confd" > "$B/confd"
echo "backup:   $B"

# Written next to the backup, not in cron.daily: run-parts would run a half-made file
sed "s/^package=.*/package=$package/" "$HERE/fusionpbx-backup" > "$B/new-backup"
LINE="$LINE" awk '/^export PGPASSWORD=/ { print ENVIRON["LINE"]; next } { print }' "$B/fusionpbx-maintenance" > "$B/new-maintenance"
bash -n "$B/new-backup" && sh -n "$B/new-maintenance"
[ "$(diff "$B/fusionpbx-maintenance" "$B/new-maintenance" | grep -c '^>')" -le 1 ] || { echo "ABORT: unexpected change in fusionpbx-maintenance"; exit 1; }
install -o root -g root -m 755 "$B/new-backup" "$DAILY/fusionpbx-backup"
install -o root -g root -m 755 "$B/new-maintenance" "$DAILY/fusionpbx-maintenance"
echo "scripts:  $DAILY/fusionpbx-backup and fusionpbx-maintenance installed"

install -o postgres -g postgres -m 644 "$HERE/standby-dump.conf" "$confd/standby-dump.conf"
if [ "$(pg 'select count(*) from pg_file_settings where error is not null')" != 0 ]; then
    unlink "$confd/standby-dump.conf"; echo "ABORT: Postgres does not accept standby-dump.conf; removed again"; exit 1
fi
if [ "$role" = standby ]; then
    pg 'select pg_reload_conf()' > /dev/null; sleep 1
    echo "standby:  a query may now hold up replication for $(pg 'show max_standby_streaming_delay')"
else
    # Not reloaded: it means nothing on a primary, and a reload would also apply
    # whatever else was edited in the configuration files.
    echo "standby:  the setting is in place for the day this node is the standby"
fi
echo "Done. It runs daily at 06:25. To see it work now (about 3 minutes): $DAILY/fusionpbx-backup"
echo "Undo: bash $HERE/rollback.sh $B"
