#!/bin/bash
#
# A login for RouteSphere in FusionPBX's database. It can read the PBX settings named below and nothing else. See README.md.
#
#   login.sh show                     what the login may read; changes nothing
#   login.sh create <password file>   make the login, or bring its rights in line with the list below
#   login.sh remove                   take the login away
#
# Run it as root on the server that has the database. PGPORT names the database server when there is more than one.
set -euo pipefail
export LC_ALL=C
cd /

ROLE=routesphere_reader

# One line per table: its columns that may be read. No password, no PIN, no mail address. Of the settings of an extension only the names: a value can be anything.
READABLE="
v_domains domain_uuid domain_name domain_enabled
v_destinations destination_uuid domain_uuid dialplan_uuid destination_type destination_number destination_prefix destination_area_code destination_trunk_prefix destination_context destination_enabled
v_dialplans domain_uuid dialplan_uuid app_uuid hostname dialplan_context dialplan_name dialplan_number dialplan_order dialplan_enabled dialplan_xml
v_extensions extension_uuid domain_uuid extension number_alias enabled user_context accountcode call_timeout toll_allow limit_max limit_destination user_record hold_music call_group call_screen_enabled do_not_disturb forward_all_enabled forward_all_destination forward_busy_enabled forward_busy_destination forward_no_answer_enabled forward_no_answer_destination forward_user_not_registered_enabled forward_user_not_registered_destination follow_me_uuid follow_me_enabled effective_caller_id_name effective_caller_id_number outbound_caller_id_name outbound_caller_id_number emergency_caller_id_name emergency_caller_id_number missed_call_app
v_extension_settings extension_setting_uuid domain_uuid extension_uuid extension_setting_type extension_setting_name extension_setting_enabled
v_follow_me follow_me_uuid domain_uuid follow_me_enabled follow_me_ignore_busy cid_name_prefix cid_number_prefix
v_follow_me_destinations follow_me_destination_uuid follow_me_uuid domain_uuid follow_me_destination follow_me_delay follow_me_timeout follow_me_prompt follow_me_order
v_voicemails voicemail_uuid domain_uuid voicemail_id voicemail_enabled greeting_id voicemail_alternate_greet_id
v_ring_groups ring_group_uuid domain_uuid dialplan_uuid ring_group_name ring_group_extension ring_group_enabled ring_group_context ring_group_strategy ring_group_call_timeout ring_group_greeting ring_group_ringback ring_group_distinctive_ring ring_group_timeout_app ring_group_timeout_data ring_group_forward_enabled ring_group_forward_destination ring_group_forward_toll_allow ring_group_call_forward_enabled ring_group_follow_me_enabled ring_group_call_screen_enabled ring_group_caller_id_name ring_group_caller_id_number ring_group_cid_name_prefix ring_group_cid_number_prefix ring_group_missed_call_app
v_ring_group_destinations ring_group_destination_uuid ring_group_uuid domain_uuid destination_number destination_delay destination_timeout destination_prompt destination_enabled
v_ivr_menus ivr_menu_uuid domain_uuid dialplan_uuid ivr_menu_name ivr_menu_extension ivr_menu_enabled ivr_menu_context ivr_menu_parent_uuid ivr_menu_language ivr_menu_dialect ivr_menu_voice ivr_menu_greet_long ivr_menu_greet_short ivr_menu_invalid_sound ivr_menu_exit_sound ivr_menu_confirm_macro ivr_menu_confirm_key ivr_menu_confirm_attempts ivr_menu_timeout ivr_menu_inter_digit_timeout ivr_menu_max_failures ivr_menu_max_timeouts ivr_menu_digit_len ivr_menu_direct_dial ivr_menu_ringback ivr_menu_cid_prefix ivr_menu_exit_app ivr_menu_exit_data
v_ivr_menu_options ivr_menu_option_uuid ivr_menu_uuid domain_uuid ivr_menu_option_digits ivr_menu_option_action ivr_menu_option_param ivr_menu_option_order ivr_menu_option_enabled
v_call_flows call_flow_uuid domain_uuid dialplan_uuid call_flow_name call_flow_extension call_flow_feature_code call_flow_context call_flow_enabled call_flow_status call_flow_sound call_flow_app call_flow_data call_flow_alternate_sound call_flow_alternate_app call_flow_alternate_data
v_call_center_queues call_center_queue_uuid domain_uuid dialplan_uuid queue_name queue_extension queue_context queue_strategy queue_max_wait_time queue_timeout_action
v_conferences conference_uuid domain_uuid dialplan_uuid conference_name conference_extension conference_context conference_enabled conference_profile conference_flags
v_gateways gateway_uuid domain_uuid gateway proxy from_user from_domain outbound_proxy sip_cid_type codec_prefs channels enabled
v_conference_centers conference_center_uuid domain_uuid dialplan_uuid conference_center_name conference_center_extension conference_center_enabled conference_center_greeting
"

die() { echo "$*" >&2; exit 1; }
sql() { sudo -n -u postgres psql -X -q -At -v ON_ERROR_STOP=1 -p "$PGPORT" -d "$DB" "$@"; }

# config.conf can name the port of pgbouncer. The database server's own port is needed here.
find_database() {
    local conf=/etc/fusionpbx/config.conf ports
    setting() { sed -nE "s/^database\.0\.$1 *= *//p" $conf | tr -d "\r\"'" | head -1; }
    [ -r $conf ] || die "$conf is not here: run this as root on the FusionPBX server"
    DB=$(setting name)
    if [ -z "${PGPORT:-}" ]; then
        ports=$(pg_lsclusters -h | awk '$4 == "online" { print $3 }'); PGPORT=$(setting port)
        grep -qx "$PGPORT" <<< "$ports" || PGPORT=$ports
        [[ $PGPORT =~ ^[0-9]+$ ]] || die "which database server? set PGPORT to one of: $(tr '\n' ' ' <<< "$ports")"
    fi
    [ "$(sql -c "select to_regclass('public.v_dialplans') is not null")" = t ] || die "the database $DB on port $PGPORT is not FusionPBX's"
}
exists() { [ "$(sql -c "select count(*) from pg_roles where rolname = '$ROLE'")" = 1 ]; }

# the list as rows (table, column) for SQL
wanted() { awk -v q="'" 'NF { for (i = 2; i <= NF; i++) printf "%s(" q "%s" q "," q "%s" q ")", (n++ ? "," : ""), $1, $i }' <<< "$READABLE"; }
IN_THIS_VERSION="join information_schema.columns c on c.table_schema = 'public' and c.table_name = w.t and c.column_name = w.c"

show() {
    exists || { echo "the login $ROLE is not there"; return; }
    sql -F '  ' <<SQL
select 'login $ROLE, may open '||rolconnlimit||' connections, superuser: '||rolsuper||', open now: '||(select count(*) from pg_stat_activity where usename = '$ROLE') from pg_roles where rolname = '$ROLE';
select '  '||rpad(table_name, 28)||count(*)||' columns' from information_schema.column_privileges where grantee = '$ROLE' group by table_name order by 1;
select '  this FusionPBX has no column '||w.t||'.'||w.c from (values $(wanted)) w(t, c) left $IN_THIS_VERSION where c.column_name is null;
SQL
    check
}

# Asked of the database, not of the list above: what can this login really read, and can it write?
check() {
    local bad
    bad=$(sql <<SQL
select table_name||'.'||column_name from information_schema.columns where table_schema = 'public' and column_name ~ 'password|pin_number|secret|_key$|mail_to|_email|sms_to'
 and column_name <> 'ivr_menu_confirm_key' and has_column_privilege('$ROLE', format('%I.%I', table_schema, table_name), column_name, 'select')
union all
select 'may write to '||table_name from information_schema.tables where table_schema = 'public' and has_any_column_privilege('$ROLE', format('%I.%I', table_schema, table_name), 'insert, update');
SQL
)
    [ -z "$bad" ] || die "WRONG, the login can do more than it should: $(head -5 <<< "$bad" | tr '\n' ' ')"
    echo "  no password, PIN or key can be read, and nothing can be written"
}

create() {
    local file=$1 password="" set_password=""
    [[ $file == /* ]] || die "name the password file with its full path"
    if ! exists || [ ! -s "$file" ]; then
        password=$(openssl rand -hex 24)
        set_password="alter role $ROLE password '$password';"
        ( umask 077; echo "$password" > "$file" )
        chmod 600 "$file"
    fi
    # the password goes in over stdin and is kept out of the database's log
    sql <<SQL
begin;
set local log_statement = 'none'; set local log_min_duration_statement = -1; set local log_min_error_statement = 'panic';
do \$\$ begin
    if not exists (select from pg_roles where rolname = '$ROLE') then create role $ROLE; end if;
end \$\$;
alter role $ROLE login nosuperuser nocreatedb nocreaterole noreplication nobypassrls connection limit 5;
$set_password
alter role $ROLE set default_transaction_read_only = on;
alter role $ROLE set statement_timeout = '10s';
alter role $ROLE set lock_timeout = '2s';
alter role $ROLE set idle_in_transaction_session_timeout = '10s';
-- On a server with many domains PostgreSQL takes a question for a long one and compiles it first (JIT). That takes longer than the question itself. Versions before 11 do not do that.
do \$\$ begin
    if exists (select from pg_settings where name = 'jit') then alter role $ROLE set jit = off; end if;
end \$\$;
revoke all on all tables in schema public from $ROLE;
-- xmin is PostgreSQL's own column: which transaction wrote the row. By it config-manager sees which domain has changed.
do \$\$
declare r record;
begin
    for r in select w.t, string_agg(quote_ident(w.c), ', ') || ', xmin' columns from (values $(wanted)) w(t, c) $IN_THIS_VERSION group by w.t loop
        execute format('grant select (%s) on public.%I to $ROLE', r.columns, r.t);
    end loop;
end \$\$;
commit;
SQL
    show
    PGPASSWORD=$(cat "$file") psql -X -q -At -h 127.0.0.1 -p "$PGPORT" -U $ROLE -d "$DB" -c "select '  it can log in and sees '||count(*)||' domains' from public.v_domains" \
        || die "the login is made, but it cannot log in over 127.0.0.1:$PGPORT"
    [ -z "$password" ] && echo "  the password in $file stays as it was" || echo "  its new password is in $file"
}

remove() {
    exists || { echo "the login $ROLE is not there"; return; }
    sql -c "select pg_terminate_backend(pid) from pg_stat_activity where usename = '$ROLE'" > /dev/null
    sql -c "drop owned by $ROLE" -c "drop role $ROLE"
    echo "the login $ROLE is gone. Delete its password file yourself."
}

[ "${BASH_SOURCE[0]:-$0}" = "$0" ] || return 0       # dump.sh takes the list and find_database from here

case "${1:-}:$#" in
    show:1)   find_database; show ;;
    create:2) find_database; create "$2" ;;
    remove:1) find_database; remove ;;
    *) sed -n '3,10s/^# \{0,1\}//p' "$0"; exit 1 ;;
esac
