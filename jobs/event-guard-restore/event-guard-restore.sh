#!/bin/bash
#
# Keep Event Guard's blocks across a reboot.
#
# Event Guard (app/event_guard) blocks an address with
#   iptables -I sip-auth-ip|sip-auth-fail -s <ip> -j DROP
# and records it in v_event_guard_logs, but it never re-applies the records
# when it starts. The rules live only in the running kernel, and
# netfilter-persistent loads whatever rules.v4 was last saved by hand. On
# 2026-12-09 a BTCL reboot silently dropped 18 of them, all still "blocked" in
# the database.
#
# Restoring every "blocked" row is NOT the answer: that same day BTCL had 409
# such rows with no rule (lost in earlier rebuilds), 352 of them over 90 days
# old, and most of the password-failure ones Bangladeshi dynamic addresses that
# may belong to someone else by now. So this restores what the firewall held:
#
#   --save   (at shutdown, and every 15 min from cron for crashes) writes the
#            current Event Guard DROP rules to $SNAP
#   (none)   (at boot) re-adds the snapshot plus every address the database
#            blocked in the last RESTORE_DAYS days (default 7)
#
# Either way an address is skipped when its newest row for that chain on this
# host is no longer 'blocked' (it was unblocked), when an access-control
# "allow" node covers it (Event Guard never blocks those), or when it is not a
# plain IPv4 address (Event Guard only drives iptables).
#
#   event-guard-restore.sh               restore
#   event-guard-restore.sh --check       list what a restore would add, change nothing
#   event-guard-restore.sh --days N      restore, taking database blocks from the last N days
#   event-guard-restore.sh --save        snapshot the current blocks
set -u

MODE=restore; DAYS=${RESTORE_DAYS:-7}
while [ $# -gt 0 ]; do
    case "$1" in
        --check) MODE=check ;;
        --save) MODE=save ;;
        --days) DAYS=${2:-}; shift ;;
        *) echo "usage: $0 [--check] [--days N] | --save"; exit 2 ;;
    esac
    shift
done
[[ $DAYS =~ ^[0-9]+$ ]] || { echo "--days needs a number"; exit 2; }
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }

CHAINS="sip-auth-ip sip-auth-fail"
SNAP=${EGR_SNAP:-/var/lib/event-guard-restore/blocks}
DONE=${EGR_DONE:-/run/event-guard-restore.done}     # tmpfs: gone after every reboot
LOG=${EGR_LOG:-/var/log/event-guard-restore.log}    # (EGR_* only to test it elsewhere)
HOST=$(hostname)                        # the daemon stores gethostname(), which is this
IPT=$(command -v iptables) || { echo "no iptables"; exit 2; }
IPV4='^[0-9]{1,3}(\.[0-9]{1,3}){3}$'
log() { echo "$*"; [ "$MODE" = check ] || echo "$(date -Is) $*" >> "$LOG"; }

# --- save ----------------------------------------------------------------------
if [ "$MODE" = save ]; then
    # Until this boot's restore has run, the firewall is missing the very blocks
    # the snapshot holds; saving then would overwrite it with the reduced set.
    [ -f "$DONE" ] || { echo "restore has not run since boot -- not saving"; exit 0; }
    tmp=$(mktemp) || exit 1
    for chain in $CHAINS; do
        "$IPT" -S "$chain" 2>/dev/null | awk -v c="$chain" '$1=="-A" && $3=="-s" && $NF=="DROP" {sub(/\/32$/, "", $4); print c, $4}'
    done | sort -u > "$tmp"
    mkdir -p "$(dirname "$SNAP")"
    chmod 600 "$tmp" && mv -f "$tmp" "$SNAP"
    exit 0
fi

# --- restore / check -------------------------------------------------------------
# PostgreSQL may still be starting at boot: wait up to 2.5 minutes.
psql_q() { runuser -u postgres -- psql -d fusionpbx -X -q -At -F ' ' -v ON_ERROR_STOP=1 -c "$1"; }
for i in $(seq 1 30); do
    psql_q "select 1" >/dev/null 2>&1 && break
    if [ "$i" = 30 ]; then
        log "database not reachable after 150 s -- nothing restored"
        logger -t event-guard-restore -p daemon.err "database not reachable, nothing restored"
        exit 1
    fi
    sleep 5
done

# The snapshot as SQL values, each field checked before it goes near SQL.
values=""
if [ -r "$SNAP" ]; then
    while read -r chain ip; do
        case " $CHAINS " in *" $chain "*) ;; *) continue ;; esac
        [[ $ip =~ $IPV4 ]] || continue
        values="$values${values:+,}('$chain','$ip')"
    done < "$SNAP"
fi
[ -n "$values" ] || values="(null::text, null::text)"
host_sql=$(printf %s "$HOST" | sed "s/'/''/g")

ROWS=$(psql_q "
    with latest as (
        select distinct on (ip_address, filter) ip_address, filter, log_status, log_date
        from v_event_guard_logs
        where hostname = '$host_sql' and filter in ('sip-auth-ip', 'sip-auth-fail')
        order by ip_address, filter, log_date desc
    ),
    snap(filter, ip) as (values $values),
    cand as (
        select filter, ip from snap where ip is not null
        union
        select filter, ip_address from latest
        where log_status = 'blocked' and log_date > now() - interval '$DAYS days'
    )
    select c.filter, c.ip
    from cand c
    left join latest l on l.ip_address = c.ip and l.filter = c.filter
    where coalesce(l.log_status, 'blocked') = 'blocked'
      and c.ip ~ '^[0-9]{1,3}(\.[0-9]{1,3}){3}\$'
      and not exists (
          select 1 from v_access_control_nodes n
          where n.node_type = 'allow'
            and n.node_cidr ~ '^[0-9]{1,3}(\.[0-9]{1,3}){3}(/[0-9]{1,2})?\$'
            and c.ip::inet <<= n.node_cidr::cidr
      )
    order by c.filter, c.ip") || { log "query failed -- nothing restored"; exit 1; }

added=0; present=0; made=""
while read -r chain ip; do
    [ -n "$chain" ] || continue
    # the chain and its INPUT jump, the way the daemon creates them
    if ! "$IPT" -n -L "$chain" >/dev/null 2>&1; then
        if [ "$MODE" = check ]; then echo "would create chain $chain"
        else "$IPT" --new "$chain" && "$IPT" -I INPUT -j "$chain" && made="$made $chain"; fi
    fi
    if "$IPT" -C "$chain" -s "$ip" -j DROP 2>/dev/null; then present=$((present + 1)); continue; fi
    if [ "$MODE" = check ]; then echo "missing: $chain $ip"
    else "$IPT" -I "$chain" -s "$ip" -j DROP && log "restored: $chain $ip"; fi
    added=$((added + 1))
done <<< "$ROWS"

if [ "$MODE" = check ]; then
    echo "host $HOST: $present in place, $added would be restored (snapshot: $( [ -r "$SNAP" ] && wc -l < "$SNAP" || echo none ), database window: $DAYS days)"
else
    log "host $HOST: $present already in place, $added restored${made:+, created chain(s)$made} (database window $DAYS days)"
    [ "$added" -gt 0 ] && logger -t event-guard-restore -p daemon.notice "restored $added Event Guard block(s)"
    touch "$DONE"
    "$0" --save
fi
exit 0
