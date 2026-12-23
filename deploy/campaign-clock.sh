#!/bin/bash
#
# The clock for campaigns: runs actions/call-broadcast-scheduler.php every minute.
#
# Without it no campaign starts by its schedule, no number is called again, and a
# finished campaign stays "running". Nothing says so: such a server accepts schedules
# and quietly ignores them. A cron entry proves nothing: without the folder of its log
# the shell gives up on ">> log" and never starts PHP. That is why this goes by what the
# job itself writes, and waits for its first run.
#
#   campaign-clock.sh                  say whether it runs, and what would call by itself
#   campaign-clock.sh --apply          switch it on, unless something would call by itself
#   campaign-clock.sh --apply --all    switch it on, and let those campaigns call
#
# "By itself": schedules people gave up on, and predictive campaigns left running, start
# dialling customers as soon as there is a clock. Look at the list before using --all.
#
# Undo: rm /etc/cron.d/campaign-scheduler, or take the line out of the crontab it names
set -euo pipefail
[ "$(id -u)" = 0 ] || { echo "run as root"; exit 2; }
APPLY=0; ALL=0
for a in "$@"; do case "$a" in --apply) APPLY=1 ;; --all) ALL=1 ;; *) echo "unknown option $a"; exit 2 ;; esac; done
API=/var/www/fusionpbx/app/rest_api; JOB=$API/actions/call-broadcast-scheduler.php
CRON=/etc/cron.d/campaign-scheduler; LOG=/var/log/fusionpbx/call_broadcast_scheduler.log
[ -f "$JOB" ] && [ -f "$API/lib/call_broadcast.php" ] || { echo "the campaign files are not installed here yet: run sync-rest-api.sh first"; exit 2; }

entry=$(grep -rlsE '^[^#]*call-broadcast-scheduler\.php' /var/spool/cron/crontabs /etc/crontab /etc/cron.d |
    grep -v '\.[^/]*$' | head -1 || true) # cron skips files with a dot in their name, such as backups
# Its own closing line, in its own time zone: a broken PHP writes to the same log every minute.
last() { grep -F 'Scheduler completed' "$LOG" 2>/dev/null | tail -n 1 | cut -c2-20 || true; }
runs() { [[ "$(last)" > "$(TZ=Asia/Dhaka date -d '3 minutes ago' '+%F %T')" ]]; }
if runs; then echo "clock:   on, last run $(last)"; exit 0; fi
if [ -z "$entry" ]; then echo "clock:   off, there is no cron entry"
elif [ ! -d "$(dirname "$LOG")" ]; then echo "clock:   off: $entry has the entry, but $(dirname "$LOG") is missing, so the job never starts"
else echo "clock:   off: $entry has the entry, but the job has not finished a run lately, see $LOG"; fi

calls=$(runuser -u postgres -- psql -X -q -At -F ' | ' -d "${FUSIONPBX_DB:-fusionpbx}" -v ON_ERROR_STOP=1 <<'SQL'
WITH now_here AS (SELECT now() AT TIME ZONE 'Asia/Dhaka' AS t),
open_leads AS (
    SELECT call_broadcast_uuid, count(*) AS n,
           count(*) FILTER (WHERE lead_status = 'retry_pending' AND next_retry_at > localtimestamp - interval '2 hours') AS again
    FROM v_call_broadcast_leads WHERE lead_status IN ('pending', 'retry_pending') GROUP BY 1
)
SELECT d.domain_name, b.broadcast_name,
       CASE WHEN b.broadcast_status = 'running' AND b.broadcast_pacing_mode = 'predictive' THEN 'predictive, left running, ' || l.n || ' numbers to dial'
            WHEN b.broadcast_status = 'running' AND l.again > 0 THEN l.again || ' numbers to call again'
            ELSE b.broadcast_schedule_type || ' at ' || to_char(b.broadcast_schedule_time, 'HH24:MI')
                 || CASE b.broadcast_schedule_type WHEN 'weekly' THEN ' on ' || b.broadcast_schedule_days
                                                   WHEN 'one_time' THEN ' on ' || b.broadcast_schedule_date ELSE '' END END,
       'last run ' || coalesce(to_char(b.broadcast_last_run, 'YYYY-MM-DD'), 'never')
FROM v_call_broadcasts b JOIN v_domains d ON d.domain_uuid = b.domain_uuid CROSS JOIN now_here
LEFT JOIN open_leads l ON l.call_broadcast_uuid = b.call_broadcast_uuid
WHERE (b.broadcast_status = 'running' AND ((b.broadcast_pacing_mode = 'predictive' AND l.n > 0) OR (b.broadcast_retry_enabled = 'true' AND l.again > 0)))
   OR (b.broadcast_schedule_enabled AND coalesce(b.broadcast_status, 'idle') <> 'paused' AND b.broadcast_schedule_time IS NOT NULL
       AND (b.broadcast_schedule_end_date IS NULL OR b.broadcast_schedule_end_date >= t::date)
       AND (b.broadcast_schedule_type = 'daily' OR (b.broadcast_schedule_type = 'weekly' AND b.broadcast_schedule_days <> '')
            OR (b.broadcast_schedule_type = 'one_time' AND b.broadcast_schedule_date + b.broadcast_schedule_time > t - interval '5 minutes')))
ORDER BY 1, 2;
SQL
) || { echo "clock:   could not read the campaigns, so it stays off"; exit 1; }

if [ -n "$calls" ]; then
    echo "clock:   with it on, these start calling by themselves:"
    echo "$calls" | sed 's/^/  /'
    [ $ALL = 1 ] || { echo "clock:   left OFF. Switch those off in the campaign list, or run this again with --apply --all"; exit 3; }
else
    echo "clock:   nothing would call by itself"
fi
[ $APPLY = 1 ] || { echo "rerun with --apply to switch it on"; exit 0; }

install -d -o www-data -g www-data -m 755 "$(dirname "$LOG")"
[ ! -e "$LOG" ] || chown www-data:www-data "$LOG"
cat > /etc/logrotate.d/campaign-scheduler <<LR
$(dirname "$LOG")/call_broadcast_*.log {
    weekly
    rotate 4
    compress
    missingok
    notifempty
    su www-data www-data
}
LR
if [ -z "$entry" ]; then # never a second one: the job would run twice
    t=$(mktemp) # cron ignores a file others can write to, and must never read half of one
    printf '%s\n' "# Campaigns: schedules, retries, results. See rest_api deploy/campaign-clock.sh" \
        "* * * * *   www-data  /usr/bin/php $JOB >> $LOG 2>&1" > "$t"
    install -o root -g root -m 644 "$t" "$CRON"; rm -f "$t"; entry=$CRON
fi
echo "clock:   switched on, waiting for its first run (a minute at most)"
for i in $(seq 1 15); do
    sleep 5
    if runs; then echo "clock:   it runs, last run $(last)"; echo "undo:    take the line out of $entry"; exit 0; fi
done
echo "clock:   STILL NOT RUNNING"
if [ -s "$LOG" ]; then tail -n 5 "$LOG" | sed 's/^/  /'; else echo "  nothing in $LOG: is cron running?"; fi
exit 1
