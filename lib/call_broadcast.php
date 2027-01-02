<?php
/**
 * What the campaign (call broadcast) actions and the scheduler share: the command
 * that places a call, the result of each call, retries, starting by the clock, and
 * closing a campaign.
 *
 * A power campaign hands its whole list to the switch when it starts, each call with
 * its own delay. A lead is 'calling' from then on, and last_attempt_at is the moment
 * of its call: in the future, it is still waiting for its turn. broadcast_leads_now()
 * reads the leads that way.
 *
 * Start, retry and the scheduler each used to build the command themselves, and the
 * copies drifted apart. The scheduler dialled a gateway by a fixed name, which fails
 * on a server without one, and a retry sent no toll_allow, so it matched no outbound
 * route where routes ask for it. There is one now: broadcast_call_command().
 *
 * In a domain where RouteSphere runs the campaigns, it paces and places the calls instead:
 * lib/campaign_calls.php. Everything else here is for both ways.
 *
 * Needs lib/input_validation.php and FusionPBX's database, settings and event_socket
 * classes. All time arithmetic is left to the database: the columns hold its clock,
 * which is not PHP's time zone on every server.
 */

require_once __DIR__ . '/routesphere.php';
require_once __DIR__ . '/campaign_calls.php';

// Broadcast values end up in the originate command that places each call:
// the destination as the extension to dial (for 'playback', a file name in a
// variable), the rest as variables in a {^^:name='value':...} list.
// FreeSWITCH's originate strips those single quotes BEFORE it splits the list
// on ':', so the quoting does not protect a ':' - free text holding one could
// add a variable such as execute_on_answer. Hence the ':' checks on top of
// the shared validators (2026-12 incident). create and update have their own
// copies, hence the function_exists().
if (!function_exists('broadcast_destination_ok')) {
    /** A recording file name for a 'playback' broadcast, otherwise an extension, optionally "<extension> XML <context>". */
    function broadcast_destination_ok($type, $data) {
        if ($type === 'playback') return rest_is_quotable_text($data, 255) && strpos($data, ':') === false;
        return preg_match('/\A(\S+)(?: +XML +(\S+))?\z/', (string) rest_str($data), $m) === 1
            && rest_is_extension($m[1]) && (empty($m[2]) || rest_is_context($m[2]));
    }
}

if (!function_exists('broadcast_field_error')) {
    /**
     * The 400 reply for the first value in $b that may not go into that command,
     * or null. $b holds v_call_broadcasts columns, plus the domain_name /
     * toll_allow a caller resolved for the command. Empty values are skipped:
     * the callers use defaults for those.
     */
    function broadcast_field_error($b) {
        $v = function ($k) use ($b) { return isset($b[$k]) && $b[$k] !== '' ? $b[$k] : null; };
        $type = trim((string) rest_str($v('broadcast_destination_type')));
        if (($x = $v('broadcast_caller_id_name')) !== null && !(rest_is_caller_id_name($x) && strpos($x, ':') === false)) {
            return rest_invalid('broadcast_caller_id_name', 'printable text without quotes, brackets, commas or colons');
        }
        if (($x = $v('broadcast_caller_id_number')) !== null && !rest_is_caller_id_number_list($x)) {
            return rest_invalid('broadcast_caller_id_number', 'comma-separated numbers, digits optionally led by +');
        }
        if (($x = $v('broadcast_destination_data')) !== null && !broadcast_destination_ok($type, $x)) {
            return rest_invalid('broadcast_destination_data', $type === 'playback'
                ? 'a recording file name without quotes, brackets or colons' : 'an extension, or "<extension> XML <context>"');
        }
        if (($x = $v('broadcast_accountcode')) !== null && !(rest_is_quotable_text($x, 255) && strpos($x, ':') === false)) {
            return rest_invalid('broadcast_accountcode', 'printable text without quotes, brackets or colons');
        }
        foreach (array('broadcast_toll_allow', 'toll_allow') as $k) {
            if (($x = $v($k)) !== null && !rest_is_toll_allow($x)) return rest_invalid($k, 'letters, digits, spaces and . _ : , - only');
        }
        foreach (array('call_broadcast_uuid', 'domain_uuid') as $k) {
            if (($x = $v($k)) !== null && !rest_is_uuid($x)) return rest_invalid($k, 'not a UUID');
        }
        if (($x = $v('domain_name')) !== null && !rest_is_domain_name($x)) return rest_invalid('domain_name', 'not a domain name');
        return null;
    }
}

if (!function_exists('broadcast_default_toll_allow')) {
    /**
     * What a broadcast call should present as its dialling permission.
     *
     * An outbound route may gate on ${toll_allow}:
     *
     *     <condition field="${toll_allow}" expression="domestic"/>
     *
     * A registered phone passes that because FreeSWITCH stamps the extension's
     * directory variables onto its channel. The dialler originates a LOOPBACK, so
     * there is no user, no directory lookup and no toll_allow at all - and the call
     * then matches no outbound route, dying with 0s PDD and "No Answer" before an
     * INVITE is ever sent. FusionPBX's own toll_allow_refresh cannot rescue it
     * either: that looks the value up by CALLER extension, and the dialler sets the
     * caller id to the DESTINATION number so the queue shows who is being called.
     *
     * Campaign value wins; otherwise the `call_broadcast.default_toll_allow`
     * setting, otherwise 'domestic'. Deliberately not the full
     * local:domestic:international - a campaign is authorised by whoever created
     * it, but it should not silently acquire international dialling.
     *
     * Inert where no route reads the variable.
     */
    function broadcast_default_toll_allow($database) {
        $row = $database->select(
            "SELECT default_setting_value FROM v_default_settings "
            ."WHERE default_setting_category = 'call_broadcast' "
            ."AND default_setting_subcategory = 'default_toll_allow' "
            ."AND default_setting_enabled = 'true' LIMIT 1",
            array(), "row"
        );
        $value = !empty($row['default_setting_value']) ? trim($row['default_setting_value']) : '';
        return $value !== '' ? $value : 'domestic';
    }
}

if (!function_exists('broadcast_ensure_dialer')) {
    /** The dialer, which paces the predictive campaigns, is started when it does not run. Returns whether it had to be. */
    function broadcast_ensure_dialer() {
        $pid_file = '/var/run/fusionpbx/dialer.pid';
        $pid = file_exists($pid_file) ? trim(file_get_contents($pid_file)) : '';
        if ($pid && file_exists("/proc/$pid")) return false;
        $dialer_script = '/var/www/fusionpbx/app/rest_api/actions/call-broadcast-dialer.php';
        exec("nohup php $dialer_script > /dev/null 2>&1 &");
        return true;
    }
}

/**
 * Paced by the free agents of its queue. A playback campaign has no agents, so that
 * would read zero and never dial at all: those are paced by the concurrent limit.
 */
function broadcast_is_predictive($broadcast) {
    return isset($broadcast['broadcast_pacing_mode']) && $broadcast['broadcast_pacing_mode'] === 'predictive'
        && trim((string) $broadcast['broadcast_destination_type']) !== 'playback';
}

/**
 * What all calls of one campaign have in common, checked before any of it goes into
 * a command. Returns array('error' => ...) when the campaign cannot be dialled.
 */
function broadcast_call_plan($database, $broadcast, $domain_uuid, $domain_name) {
    $text = function ($column, $default) use ($broadcast) {
        return !empty($broadcast[$column]) ? $broadcast[$column] : $default;
    };
    $number = function ($column, $default) use ($broadcast) {
        return isset($broadcast[$column]) && is_numeric($broadcast[$column]) ? $broadcast[$column] : $default;
    };

    $toll_allow = isset($broadcast['broadcast_toll_allow']) ? trim((string) $broadcast['broadcast_toll_allow']) : '';
    if ($toll_allow === '') $toll_allow = broadcast_default_toll_allow($database);

    // Stored values go into the originate command for every call, and the row may predate the checks in
    // create/update or have been written straight to the database: refuse anything that could inject (2026-12 incident)
    $invalid = broadcast_field_error(array("domain_uuid" => $domain_uuid, "domain_name" => $domain_name,
        "toll_allow" => $toll_allow) + $broadcast);
    if ($invalid !== null) return $invalid;

    // Several caller IDs may be given, separated by commas: each call takes one at random
    $caller_ids = array_values(array_filter(array_map('trim', explode(',', $text('broadcast_caller_id_number', '0000000000')))));
    if (empty($caller_ids)) $caller_ids = array('0000000000');

    // PLAYBACK destination - the answered party hears a recording instead of
    // being connected to a person. broadcast_destination_data then holds the
    // recording FILENAME rather than an extension, resolved against the domain's
    // recordings directory exactly the way recording-list.php resolves it.
    // Checked here, before anything is dialled, so a missing file fails the
    // start instead of dialling the whole list into silence.
    $destination = $broadcast['broadcast_destination_data'];
    $playback_file = '';
    if (isset($broadcast['broadcast_destination_type']) && trim($broadcast['broadcast_destination_type']) === 'playback') {
        if (empty($destination)) return array("error" => "No recording selected for this broadcast");
        $settings = new settings(array("domain_uuid" => $domain_uuid));
        $recordings = $settings->get('switch', 'recordings', '/var/lib/freeswitch/recordings');
        $playback_file = $recordings . '/' . $domain_name . '/' . basename($destination);
        if (!is_readable($playback_file)) {
            return array("error" => "Recording not found on this server: " . basename($destination));
        }
    } else {
        $destination = preg_replace('/ +/', ' ', (string) $destination);    // "800  XML  <domain>" is allowed too
    }

    $avmd = isset($broadcast['broadcast_avmd']) && $broadcast['broadcast_avmd'] == "true";

    return array(
        "call_broadcast_uuid" => $broadcast['call_broadcast_uuid'],
        "domain_uuid" => $domain_uuid,
        "domain_name" => $domain_name,
        "caller_id_name" => $text('broadcast_caller_id_name', 'Call Broadcast'),
        "caller_ids" => $caller_ids,
        "accountcode" => $text('broadcast_accountcode', $domain_name),
        "toll_allow" => $toll_allow,
        "avmd" => $avmd,
        "destination" => $destination,
        "playback_file" => $playback_file,
        // Where the answered leg goes: a dialplan destination, or the recording.
        // ${broadcast_audio_file} is expanded by FreeSWITCH when the application
        // runs, which keeps a filename containing spaces off the originate command
        // line, where it would be split as an argument.
        "target" => broadcast_target($playback_file !== '', $destination, $domain_name, $avmd),
        "start_seconds" => $number('broadcast_start_time', 3),
        "concurrent" => $number('broadcast_concurrent_limit', 5),
        "spacing" => $number('broadcast_timeout', 30)
    );
}

/**
 * Where a call goes when somebody has answered: the second half of an originate command.
 *
 * $wait_for_silence = not before they have stopped talking. A person says "Hello?" and waits, a machine plays a long
 * greeting. So it takes half a second of silence after some sound, or four seconds in all. This has to be a step of
 * the call. As "execute_on_answer" it ran beside the recording, and in the end the customer heard nothing of it.
 */
function broadcast_target($playback, $destination, $domain_name, $wait_for_silence) {
    $to = strpos($destination, ' ') === false ? "$destination XML $domain_name" : $destination;
    if (!$wait_for_silence) return $playback ? '&playback(${broadcast_audio_file})' : $to;
    return "'m:^:wait_for_silence:200 25 3 4000^" . ($playback ? 'playback:${broadcast_audio_file}' : "transfer:$to") . "' inline";
}

/**
 * The command that places one call of the campaign, $delay seconds from now.
 * Every call waits under the campaign's own id, so that Stop cancels all of them,
 * retries included, with one sched_del.
 */
function broadcast_call_command($plan, $phone, $delay) {
    // For outbound broadcast:
    //   origination_caller_id = what the called party sees (the company's number)
    //   caller_id = what shows in the call center queue (the number being called)
    //   caller_destination = whom the company called, for the call record. Never as destination_number: that is what
    //   the dialplan asks for the extension that a call goes to, and a variable of that name comes first. With the
    //   customer's number in it there was no such extension, and the call ended as soon as the customer had answered
    // The ^^: prefix exports the variables through all legs, including loopback
    $vars = "^^:ignore_early_media=true:ignore_display_updates=true:sip_cid_type=none";
    $vars .= ":origination_number=" . $phone;
    $vars .= ":caller_destination=" . $phone;
    $vars .= ":origination_caller_id_name='" . $plan['caller_id_name'] . "'";
    $vars .= ":origination_caller_id_number=" . $plan['caller_ids'][array_rand($plan['caller_ids'])];
    $vars .= ":caller_id_number=" . $phone;
    $vars .= ":caller_id_name=" . $phone;
    $vars .= ":effective_caller_id_number=" . $phone;
    $vars .= ":effective_caller_id_name=" . $phone;
    $vars .= ":domain_uuid=" . $plan['domain_uuid'];
    $vars .= ":domain=" . $plan['domain_name'];
    $vars .= ":domain_name=" . $plan['domain_name'];
    $vars .= ":accountcode='" . $plan['accountcode'] . "'";
    $vars .= ":call_broadcast_uuid=" . $plan['call_broadcast_uuid'];
    if ($plan['playback_file'] !== '') {
        $vars .= ":broadcast_audio_file='" . $plan['playback_file'] . "'";
    }
    if (!empty($plan['toll_allow'])) {
        $vars .= ":toll_allow='" . $plan['toll_allow'] . "'";
    }
    return "bgapi sched_api +" . $delay . " " . $plan['call_broadcast_uuid'] . " bgapi originate "
        . "{" . $vars . "}loopback/" . $phone . "/" . $plan['domain_name'] . " " . $plan['target'];
}

/** After this many seconds a call without a record never took place: longer than any conversation. */
const BROADCAST_OVERDUE = 7200;

/**
 * How a call nobody took is filed, by its hangup_cause (SQL). Many carriers end a call
 * that rang and was not picked up with "normal clearing" or "normal, unspecified".
 */
const BROADCAST_UNANSWERED = "CASE WHEN hangup_cause = 'USER_BUSY' THEN 'busy'
    WHEN hangup_cause IN ('NO_ANSWER', 'NO_USER_RESPONSE', 'ORIGINATOR_CANCEL', 'CALL_REJECTED', 'NORMAL_CLEARING', 'NORMAL_UNSPECIFIED') THEN 'no_answer'
    ELSE 'failed' END";

/** The network or the carrier could not connect the call just then. Nothing is wrong with the number. */
const BROADCAST_NOT_CONNECTED = array('DESTINATION_OUT_OF_ORDER', 'NORMAL_CIRCUIT_CONGESTION', 'NETWORK_OUT_OF_ORDER', 'SWITCH_CONGESTION', 'REQUESTED_CHAN_UNAVAIL');

/** Whether a call nobody took, ended by $cause, is one the campaign calls again. $causes: its own list, comma separated. */
function broadcast_retry_cause($cause, $causes) {
    $causes = array_map('trim', explode(',', !empty($causes) ? $causes : 'NO_ANSWER,USER_BUSY'));
    if (in_array($cause, array('NORMAL_CLEARING', 'NORMAL_UNSPECIFIED'), true)) $cause = 'NO_ANSWER'; // see BROADCAST_UNANSWERED
    // No page offers these by name. Through FusionPBX's rows such a call ends with "normal clearing", because our routes go on after it
    if (in_array($cause, BROADCAST_NOT_CONNECTED, true)) $cause = in_array('NO_ANSWER', $causes, true) ? 'NO_ANSWER' : 'NORMAL_TEMPORARY_FAILURE';
    return in_array($cause, $causes, true);
}

/**
 * The leads as they stand, for use in place of the table: FROM broadcast_leads_now().
 * One whose turn has not come is pending, and its call is not an attempt yet. Times
 * carry their UTC offset; the table holds the database's own clock without saying
 * which that is, and a browser took it for its own.
 */
function broadcast_leads_now() {
    $waiting = "(lead_status = 'calling' AND COALESCE(last_attempt_at > NOW(), false))";
    return "(SELECT call_broadcast_lead_uuid, call_broadcast_uuid, domain_uuid, phone_number, hangup_cause, max_attempts,
                    call_duration, billsec, xml_cdr_uuid, call_uuid, insert_date, update_date,
                    CASE WHEN NOT $waiting THEN lead_status WHEN attempts > 1 THEN 'retry_pending' ELSE 'pending' END AS lead_status,
                    CASE WHEN $waiting THEN attempts - 1 ELSE attempts END AS attempts,
                    CASE WHEN NOT $waiting THEN CAST(last_attempt_at AS timestamptz) END AS last_attempt_at,
                    CASE WHEN $waiting AND attempts > 1 THEN CAST(last_attempt_at AS timestamptz)
                         ELSE CAST(next_retry_at AS timestamptz) END AS next_retry_at
             FROM v_call_broadcast_leads) AS leads";
}

/** How many numbers of the campaign wait for their first call. */
function broadcast_waiting($database, $call_broadcast_uuid) {
    $row = $database->select("SELECT COUNT(*) AS waiting FROM " . broadcast_leads_now() . "
        WHERE call_broadcast_uuid = :uuid AND lead_status = 'pending'", array("uuid" => $call_broadcast_uuid), "row");
    return empty($row) ? 0 : intval($row['waiting']);
}

/**
 * Leave out the numbers of the company's Do Not Disturb list: "we will not call them".
 *
 * The switch's own block rule does not hold for a campaign. It turns a call down with
 * a SIP reply, which means nothing to the internal channel a campaign calls through:
 * the rule counted the call as blocked and the customer was rung all the same.
 *
 * Like that rule, an entry covers every number that begins with it, with or without its
 * country code. A mobile number is the same number however either side wrote it.
 */
function broadcast_skip_blocked($database, $call_broadcast_uuid, $domain_uuid) {
    $mobile = "'^[+]?(?:00)?(?:880|0)?(1[3-9][0-9]{8})$'";
    $database->execute(
        "WITH blocked AS MATERIALIZED (
             SELECT call_block_number AS number, concat(call_block_country_code, call_block_number) AS whole,
                    substring(concat(call_block_country_code, call_block_number) from $mobile) AS mobile
             FROM v_call_block
             WHERE (domain_uuid = :domain_uuid OR domain_uuid IS NULL) AND extension_uuid IS NULL
               AND call_block_enabled = 'true' AND call_block_direction = 'outbound' AND call_block_number <> ''
         )
         UPDATE v_call_broadcast_leads l
         SET lead_status = 'skipped', hangup_cause = 'DO_NOT_DISTURB', next_retry_at = NULL, update_date = NOW()
         WHERE l.call_broadcast_uuid = :uuid AND l.lead_status IN ('pending', 'retry_pending')
           AND (substring(l.phone_number from $mobile) IN (SELECT mobile FROM blocked WHERE mobile IS NOT NULL)
                OR EXISTS (SELECT 1 FROM blocked b WHERE b.mobile IS NULL
                           AND (l.phone_number LIKE b.number || '%' OR l.phone_number LIKE b.whole || '%')))",
        array("uuid" => $call_broadcast_uuid, "domain_uuid" => $domain_uuid)
    );
}

/** The number goes into the originate command: a lead that is not a plain number is failed, not dialled. */
function broadcast_refuse_number($database, $lead) {
    if (rest_is_phone_number($lead['phone_number'])) return false;
    $database->execute(
        "UPDATE v_call_broadcast_leads SET lead_status = 'failed', hangup_cause = 'INVALID_NUMBER_FORMAT',
         next_retry_at = NULL, update_date = NOW() WHERE call_broadcast_lead_uuid = :lead",
        array("lead" => $lead['call_broadcast_lead_uuid'])
    );
    return true;
}

/**
 * Mark a waiting lead as being called, $delay seconds from now, in one step that also checks that the campaign still runs.
 * Returns which attempt it is, or null: somebody else has it, or the campaign does not run. $call_uuid: the id of a call
 * that RouteSphere places, and of its record.
 */
function broadcast_take_lead($database, $lead, $state, $delay, $call_uuid = null) {
    $mine = $database->select(
        "UPDATE v_call_broadcast_leads l
         SET lead_status = 'calling', attempts = COALESCE(l.attempts, 0) + 1, next_retry_at = NULL, update_date = NOW(),
             last_attempt_at = NOW() + make_interval(secs => " . floatval($delay) . "),
             call_uuid = CAST(:call AS uuid), xml_cdr_uuid = COALESCE(CAST(:record AS uuid), l.xml_cdr_uuid)
         FROM v_call_broadcasts b
         WHERE l.call_broadcast_lead_uuid = :lead AND l.lead_status = :state
           AND b.call_broadcast_uuid = l.call_broadcast_uuid AND b.broadcast_status = 'running'
         RETURNING l.attempts",
        array("lead" => $lead['call_broadcast_lead_uuid'], "state" => $state, "call" => $call_uuid, "record" => $call_uuid), "row"
    );
    return empty($mine) ? null : intval($mine['attempts']);
}

/**
 * Hand leads to the switch, the first call $delay seconds from now, 'concurrent' calls
 * together and the next group 'spacing' seconds later. $state is the lead_status to
 * take, $due an extra condition. Returns how many calls were placed.
 *
 * Each lead is marked before its call is placed, in one step that also checks that the
 * campaign still runs. So no number is called twice, and Stop and Pause work even while
 * a long list is still being placed.
 *
 * Where RouteSphere runs the campaigns, nothing is placed here: RouteSphere is told, and takes
 * the numbers when their turn comes. Returned is how many wait for it.
 */
function broadcast_place_leads($database, $plan, $state, $due = '', $delay = 3) {
    $uuid = $plan['call_broadcast_uuid'];
    broadcast_skip_blocked($database, $uuid, $plan['domain_uuid']);
    $leads = $database->select(
        "SELECT call_broadcast_lead_uuid, phone_number FROM v_call_broadcast_leads
         WHERE call_broadcast_uuid = :uuid AND lead_status = :state $due
         ORDER BY insert_date, call_broadcast_lead_uuid",
        array("uuid" => $uuid, "state" => $state), "all"
    );
    if (!is_array($leads)) return 0;

    $routesphere = routesphere_runs_campaigns($database, $plan['domain_uuid']);
    $placed = 0;
    $group = 0;
    foreach ($leads as $lead) {
        if (broadcast_refuse_number($database, $lead)) continue;
        if ($routesphere) {
            $placed++;
            continue;
        }
        if (broadcast_take_lead($database, $lead, $state, $delay) === null) {
            $row = $database->select("SELECT broadcast_status FROM v_call_broadcasts WHERE call_broadcast_uuid = :uuid",
                array("uuid" => $uuid), "row");
            if (empty($row) || $row['broadcast_status'] !== 'running') break;
            continue;
        }
        @event_socket::command(broadcast_call_command($plan, $lead['phone_number'], $delay));
        $placed++;
        // Spread calls out based on the concurrent limit
        if ($plan['concurrent'] > 0 && $plan['spacing'] > 0 && ++$group >= $plan['concurrent']) {
            $delay += $plan['spacing'];
            $group = 0;
        }
    }
    if ($routesphere) routesphere_wake($uuid);
    return $placed;
}

/** What becomes of a lead whose call was not placed after all: it waits again, and that was not an attempt (SQL). */
const BROADCAST_WAITS_AGAIN = "lead_status = CASE WHEN attempts > 1 THEN 'retry_pending' ELSE 'pending' END,
    next_retry_at = CASE WHEN attempts > 1 THEN NOW() END, attempts = attempts - 1, last_attempt_at = NULL, update_date = NOW()";

/**
 * Take back the calls whose turn has not come: they are waiting leads again, for Resume.
 * Cancel them at the switch as well, with broadcast_cancel_calls().
 */
function broadcast_take_back($database, $call_broadcast_uuid) {
    $database->execute(
        "UPDATE v_call_broadcast_leads SET " . BROADCAST_WAITS_AGAIN . "
         WHERE call_broadcast_uuid = :uuid AND lead_status = 'calling' AND last_attempt_at > NOW()",
        array("uuid" => $call_broadcast_uuid)
    );
    campaign_take_back($database, $call_broadcast_uuid);
}

/**
 * Give up the leads that still wait. Never called is 'skipped'; called before without an
 * answer is filed by how that call ended. A call that is going on keeps its lead, and the
 * scheduler writes down how it ended.
 */
function broadcast_drop_waiting($database, $call_broadcast_uuid) {
    broadcast_take_back($database, $call_broadcast_uuid);
    $database->execute(
        "UPDATE v_call_broadcast_leads
         SET lead_status = CASE WHEN lead_status = 'pending' THEN 'skipped' ELSE " . BROADCAST_UNANSWERED . " END,
             hangup_cause = CASE WHEN lead_status = 'pending' THEN 'STOPPED' ELSE hangup_cause END,
             next_retry_at = NULL, update_date = NOW()
         WHERE call_broadcast_uuid = :uuid AND lead_status IN ('pending', 'retry_pending')",
        array("uuid" => $call_broadcast_uuid)
    );
}

/** Cancel the calls of a campaign that still wait at the switch. "retry_": placed by a scheduler from before this file. */
function broadcast_cancel_calls($call_broadcast_uuid) {
    $result = event_socket::api("sched_del " . $call_broadcast_uuid);
    event_socket::api("sched_del retry_" . $call_broadcast_uuid);
    return $result;
}

/**
 * Start the campaigns whose time has come. $start is start's do_action(), so the
 * clock does exactly what the Start button does; $log takes one line of text.
 *
 * Due: the scheduled moment was in the last five minutes, so that a minute lost to a
 * busy server or a restart does not lose the day, and the campaign has not been
 * started since that moment. One that ran earlier the same day still gets its
 * scheduled run. A schedule saved after its own time waits for the next one, and a
 * paused campaign is held.
 */
function broadcast_start_due($database, $start, $log) {
    $due = $database->select(
        "SELECT b.call_broadcast_uuid, b.domain_uuid, b.broadcast_name, b.broadcast_schedule_type, b.broadcast_last_run
         FROM v_call_broadcasts b
         CROSS JOIN (SELECT NOW() AT TIME ZONE 'Asia/Dhaka' AS local) clock
         CROSS JOIN LATERAL (
             SELECT (CAST(clock.local AS date) + b.broadcast_schedule_time) AT TIME ZONE 'Asia/Dhaka' AS at
         ) moment
         WHERE b.broadcast_schedule_enabled = true
           AND COALESCE(b.broadcast_status, 'idle') NOT IN ('running', 'paused')
           AND (b.broadcast_schedule_end_date IS NULL OR b.broadcast_schedule_end_date >= CAST(clock.local AS date))
           AND CASE b.broadcast_schedule_type
                   WHEN 'one_time' THEN b.broadcast_schedule_date = CAST(clock.local AS date)
                   WHEN 'daily' THEN true
                   WHEN 'weekly' THEN to_char(clock.local, 'dy')
                       = ANY (string_to_array(replace(lower(b.broadcast_schedule_days), ' ', ''), ','))
                   ELSE false
               END
           AND moment.at <= NOW() AND moment.at > NOW() - INTERVAL '5 minutes'
           AND (b.broadcast_last_run IS NULL OR b.broadcast_last_run < CAST(moment.at AS timestamp))
           AND COALESCE(b.update_date, b.insert_date, '-infinity') < moment.at",
        array(), "all"
    );
    if (!is_array($due)) {
        $log("Could not read the schedules");
        return 0;
    }

    $started = 0;
    foreach ($due as $b) {
        $uuid = $b['call_broadcast_uuid'];

        // The next run of the scheduler comes a minute later, perhaps while this one is still placing a long
        // list: whoever moves last_run first has the campaign.
        $mine = $database->select(
            "UPDATE v_call_broadcasts SET broadcast_last_run = NOW()
             WHERE call_broadcast_uuid = :uuid AND broadcast_last_run IS NOT DISTINCT FROM CAST(:was AS timestamp)
               AND COALESCE(broadcast_status, 'idle') NOT IN ('running', 'paused')
             RETURNING call_broadcast_uuid",
            array("uuid" => $uuid, "was" => $b['broadcast_last_run']), "row"
        );
        if (empty($mine)) continue;

        $log("Starting broadcast '{$b['broadcast_name']}' ($uuid)");
        try {
            $result = $start((object) array("callBroadcastUuid" => $uuid, "domainUuid" => $b['domain_uuid']));
        } catch (Throwable $e) {
            $result = array("success" => false, "error" => $e->getMessage());
        }

        if (!empty($result['success'])) {
            $started++;
            $log("Broadcast '{$b['broadcast_name']}' started: " . (isset($result['scheduledCalls'])
                ? $result['scheduledCalls'] . " calls placed" : $result['message']));
            if ($b['broadcast_schedule_type'] === 'one_time') {
                $database->execute("UPDATE v_call_broadcasts SET broadcast_schedule_enabled = false WHERE call_broadcast_uuid = :uuid",
                    array("uuid" => $uuid));
            }
        } else {
            // Shown as failed in the list. last_run goes back, so the next minutes try again while the campaign is due.
            $log("Broadcast '{$b['broadcast_name']}' did not start: " . (isset($result['error']) ? $result['error'] : 'unknown'));
            $database->execute(
                "UPDATE v_call_broadcasts SET broadcast_status = 'failed', broadcast_last_run = CAST(:was AS timestamp)
                 WHERE call_broadcast_uuid = :uuid",
                array("uuid" => $uuid, "was" => $b['broadcast_last_run'])
            );
        }
    }
    return $started;
}

/** How a call that nobody took is filed: busy, no_answer or failed. */
function broadcast_unanswered($database, $cause) {
    $row = $database->select("SELECT " . BROADCAST_UNANSWERED . " AS unanswered FROM (SELECT CAST(:cause AS text) AS hangup_cause) AS ended",
        array("cause" => $cause), "row");
    return empty($row) ? 'failed' : $row['unanswered'];
}

/**
 * So many seconds after a call nobody took, the number is called again. The scheduler comes by once a minute. A shorter wait
 * would also let the record of the attempt before count twice.
 */
function broadcast_retry_interval($broadcast) {
    return isset($broadcast['broadcast_retry_interval']) ? max(60, intval($broadcast['broadcast_retry_interval'])) : 300;
}

/**
 * Write down how one call ended. $call is the lead as it was read, with how its call ended: hangup_cause, billsec, duration,
 * xml_cdr_uuid, unanswered (see BROADCAST_UNANSWERED) and overdue.
 * Returns whether the lead still waited for this: a call placed in the meantime keeps its own state.
 */
function broadcast_settle($database, $broadcast, $call) {
    $status = isset($broadcast['broadcast_status']) ? $broadcast['broadcast_status'] : '';
    $may_retry = isset($broadcast['broadcast_retry_enabled']) && $broadcast['broadcast_retry_enabled'] === 'true'
        && intval($broadcast['broadcast_retry_max']) > 0 && in_array($status, array('running', 'paused'), true);
    $causes = isset($broadcast['broadcast_retry_causes']) ? $broadcast['broadcast_retry_causes'] : '';
    $interval = broadcast_retry_interval($broadcast);

    $cause = $call['hangup_cause'];
    if (intval($call['billsec']) > 0) {
        $result = 'answered';
    } elseif ($may_retry && !intval($call['overdue']) && intval($call['attempts']) < intval($call['max_attempts'])
              && broadcast_retry_cause($cause, $causes)) {
        $result = 'retry_pending';
    } else {
        $result = $call['unanswered'];
    }
    $done = $database->select(
        "UPDATE v_call_broadcast_leads
         SET lead_status = :result, hangup_cause = :hangup, billsec = :billsec, call_duration = :duration, xml_cdr_uuid = :cdr,
             next_retry_at = " . ($result === 'retry_pending' ? "NOW() + make_interval(secs => $interval)" : "NULL") . ",
             update_date = NOW()
         WHERE call_broadcast_lead_uuid = :lead AND lead_status = 'calling' AND attempts = :attempts
           AND call_uuid IS NOT DISTINCT FROM CAST(:call AS uuid)
         RETURNING call_broadcast_lead_uuid",
        array("result" => $result, "hangup" => $cause, "billsec" => intval($call['billsec']),
              "duration" => intval($call['duration']), "cdr" => $call['xml_cdr_uuid'],
              "lead" => $call['call_broadcast_lead_uuid'], "attempts" => $call['attempts'], "call" => $call['call_uuid']),
        "row"
    );
    return !empty($done);
}

/**
 * Write down how the campaign's calls ended. Returns how many have.
 *
 * A call leaves two records: the leg to the customer, with their number as the
 * destination, and, once answered, the leg to the queue, menu or recording, with
 * their number as the caller. Only records from this attempt on count. It used to be
 * any record of the last 24 hours, so an earlier run, the attempt before, or the
 * customer's own call to the company settled a call that had not been made yet: the
 * report showed the wrong talk time and the number was not called again.
 *
 * A call of RouteSphere has one record, with an id that is known: campaign_sync().
 */
function broadcast_sync_leads($database, $broadcast) {
    $synced = campaign_sync($database, $broadcast);

    // A call to the same number weeks later is not this one, and neither is the attempt before: somebody can click on Retry a
    // few seconds after it. The lead still names the record of that attempt, and this one began after its end.
    $late = "make_interval(secs => " . BROADCAST_OVERDUE . ")";

    $ended = $database->select(
        "WITH placed AS (
             SELECT l.call_broadcast_lead_uuid, l.phone_number, l.attempts, l.max_attempts, l.last_attempt_at, l.call_uuid, b.end_stamp AS end_before
             FROM v_call_broadcast_leads l LEFT JOIN v_xml_cdr b ON b.xml_cdr_uuid = l.xml_cdr_uuid
             WHERE l.call_broadcast_uuid = :uuid AND l.lead_status = 'calling' AND l.last_attempt_at <= NOW()
               AND (l.call_uuid = l.xml_cdr_uuid) IS NOT TRUE
         ), ended AS (
             SELECT xml_cdr_uuid, direction, caller_id_number, destination_number, hangup_cause, billsec, duration, start_stamp
             FROM v_xml_cdr
             WHERE domain_uuid = :domain_uuid
               AND start_stamp >= (SELECT MIN(last_attempt_at) - INTERVAL '10 seconds' FROM placed)
               AND start_stamp < (SELECT MAX(last_attempt_at) + $late FROM placed)
         ), hit AS (
             SELECT p.*, r.xml_cdr_uuid, r.hangup_cause, r.billsec, r.duration, r.start_stamp
             FROM placed p JOIN ended r ON r.destination_number = p.phone_number
             WHERE r.start_stamp >= p.last_attempt_at - INTERVAL '10 seconds' AND r.start_stamp < p.last_attempt_at + $late
               AND (r.start_stamp > p.end_before) IS NOT FALSE
             UNION ALL
             SELECT p.*, r.xml_cdr_uuid, r.hangup_cause, r.billsec, r.duration, r.start_stamp
             FROM placed p JOIN ended r ON r.caller_id_number = p.phone_number
             WHERE r.start_stamp >= p.last_attempt_at - INTERVAL '10 seconds' AND r.start_stamp < p.last_attempt_at + $late
               AND (r.start_stamp > p.end_before) IS NOT FALSE
               AND r.direction IS DISTINCT FROM 'inbound'
         )
         SELECT DISTINCT ON (call_broadcast_lead_uuid)
                call_broadcast_lead_uuid, attempts, max_attempts, call_uuid, xml_cdr_uuid, hangup_cause, billsec, duration,
                " . BROADCAST_UNANSWERED . " AS unanswered,
                CASE WHEN last_attempt_at < LOCALTIMESTAMP - make_interval(secs => " . BROADCAST_OVERDUE . ") THEN 1 ELSE 0 END AS overdue
         FROM hit
         ORDER BY call_broadcast_lead_uuid, billsec DESC NULLS LAST, start_stamp DESC",
        array("uuid" => $broadcast['call_broadcast_uuid'], "domain_uuid" => $broadcast['domain_uuid']), "all"
    );
    foreach (is_array($ended) ? $ended : array() as $call) {
        if (broadcast_settle($database, $broadcast, $call)) $synced++;
    }
    return $synced;
}

/** FreeSWITCH can be reached: array('error' => ...) otherwise, before anything is marked as being called. */
function broadcast_switch_error() {
    $esl = class_exists('event_socket') ? @event_socket::create() : null;
    if (!$esl || (method_exists($esl, 'is_connected') && !$esl->is_connected())) {
        return array("error" => "Failed to connect to Event Socket - FreeSWITCH may not be running");
    }
    return null;
}

/**
 * Call the numbers again whose wait is over. Returns how many, or array('error' => ...).
 *
 * Only while the campaign runs: Pause holds the retries back, Stop ends them. After an
 * outage nobody expects a call that was due hours ago, so those are left out, unless
 * the campaign was resumed just now.
 */
function broadcast_place_retries($database, $broadcast, $domain_name) {
    $uuid = $broadcast['call_broadcast_uuid'];
    $due = "AND next_retry_at <= NOW()
            AND (next_retry_at > LOCALTIMESTAMP - make_interval(secs => " . BROADCAST_OVERDUE . ")
                 OR EXISTS (SELECT 1 FROM v_call_broadcasts b WHERE b.call_broadcast_uuid = v_call_broadcast_leads.call_broadcast_uuid
                            AND b.update_date > NOW() - INTERVAL '10 minutes'))";
    $row = $database->select("SELECT COUNT(*) AS due FROM v_call_broadcast_leads
        WHERE call_broadcast_uuid = :uuid AND lead_status = 'retry_pending' $due", array("uuid" => $uuid), "row");
    if (empty($row) || intval($row['due']) === 0) return 0;

    $plan = broadcast_call_plan($database, $broadcast, $broadcast['domain_uuid'], $domain_name);
    if (isset($plan['error'])) return $plan;
    $error = broadcast_switch_error();
    if ($error !== null) return $error;
    return broadcast_place_leads($database, $plan, 'retry_pending', $due);
}

/**
 * Close what will not move any more. Returns true when this finished the campaign.
 *
 * A power campaign places its whole list at the start, and nothing used to end it: it
 * stayed "running", and a daily or weekly schedule, which waits for the run before it
 * to end, ran once and never again.
 *
 * With RouteSphere ($routesphere: see campaign_is_routespheres) the numbers wait here until their
 * turn comes, and a long list takes hours. So nothing that waits is over before two hours have gone
 * by in which nobody was called and no call has ended: the customer has no balance, for one. When
 * they pay at midnight, nobody expects the rest of the calls any more, and the run of the next day
 * has to begin. A predictive campaign waits for its agents, however long.
 */
function broadcast_close_finished($database, $broadcast, $routesphere = false) {
    $uuid = $broadcast['call_broadcast_uuid'];
    $before = function ($seconds) { return "LOCALTIMESTAMP - make_interval(secs => $seconds)"; };
    $since = $before(BROADCAST_OVERDUE);
    $retry_over = "l.next_retry_at < $since";
    $first_over = "b.broadcast_last_run < $since";
    if ($routesphere) {
        $quiet = function ($seconds) use ($before) {
            return "NOT EXISTS (SELECT 1 FROM v_call_broadcast_leads m WHERE m.call_broadcast_uuid = b.call_broadcast_uuid AND m.last_attempt_at IS NOT NULL
                    AND (m.last_attempt_at > {$before($seconds)} OR (m.update_date > {$before($seconds)} AND m.hangup_cause IS DISTINCT FROM 'NO_CALL_RECORD')))";
        };
        // A retry that is given back is due from then on, so its own time does not say how long it waits. But each one was due
        // one interval after a call had ended.
        $retry_over = broadcast_is_predictive($broadcast) ? "false" : "l.next_retry_at <= LOCALTIMESTAMP AND " . $quiet(BROADCAST_OVERDUE + broadcast_retry_interval($broadcast));
        $first_over = broadcast_is_predictive($broadcast) ? "false" : "$first_over AND " . $quiet(BROADCAST_OVERDUE);
    }

    // No call took place, or its record was lost (FreeSWITCH restarted, for one)
    $database->execute(
        "UPDATE v_call_broadcast_leads SET lead_status = 'failed', hangup_cause = 'NO_CALL_RECORD', update_date = NOW()
         WHERE call_broadcast_uuid = :uuid AND lead_status = 'calling' AND last_attempt_at < $since",
        array("uuid" => $uuid)
    );
    if (!isset($broadcast['broadcast_status']) || $broadcast['broadcast_status'] !== 'running') return false;

    // Retries nobody expects any more, and numbers that were never placed. update_date: resuming places them now.
    $database->execute(
        "UPDATE v_call_broadcast_leads l
         SET lead_status = CASE WHEN l.lead_status = 'pending' THEN 'failed' ELSE " . BROADCAST_UNANSWERED . " END,
             hangup_cause = CASE WHEN l.lead_status = 'pending' THEN 'NO_CALL_RECORD' ELSE l.hangup_cause END,
             next_retry_at = NULL, update_date = NOW()
         FROM v_call_broadcasts b
         WHERE l.call_broadcast_uuid = :uuid AND b.call_broadcast_uuid = l.call_broadcast_uuid
           AND COALESCE(b.update_date, '-infinity') < NOW() - make_interval(secs => " . BROADCAST_OVERDUE . ")
           AND ((l.lead_status = 'retry_pending' AND $retry_over) OR (l.lead_status = 'pending' AND $first_over))",
        array("uuid" => $uuid)
    );

    // Two minutes: start marks the campaign running before it touches the leads of the run before.
    // update_date stays as it is: it says when somebody last changed the campaign, and the schedule goes by that.
    $done = $database->select(
        "UPDATE v_call_broadcasts b SET broadcast_status = 'completed'
         WHERE b.call_broadcast_uuid = :uuid AND b.broadcast_status = 'running'
           AND b.broadcast_last_run < LOCALTIMESTAMP - INTERVAL '2 minutes'
           AND EXISTS (SELECT 1 FROM v_call_broadcast_leads l WHERE l.call_broadcast_uuid = b.call_broadcast_uuid)
           AND NOT EXISTS (SELECT 1 FROM v_call_broadcast_leads l WHERE l.call_broadcast_uuid = b.call_broadcast_uuid
                           AND l.lead_status IN ('pending', 'calling', 'retry_pending'))
         RETURNING b.call_broadcast_uuid",
        array("uuid" => $uuid), "row"
    );
    return !empty($done);
}

/**
 * The same for the dialer, which has looked at the leads already. Start marks a campaign running before it fills the list, so an
 * empty list is no end yet: somebody has to have been called since then, or two minutes have to be over. update_date stays as it is,
 * as above.
 */
function broadcast_close_predictive($database, $call_broadcast_uuid) {
    $done = $database->select(
        "UPDATE v_call_broadcasts b SET broadcast_status = 'completed'
         WHERE b.call_broadcast_uuid = :uuid AND b.broadcast_status = 'running'
           AND (b.broadcast_last_run < LOCALTIMESTAMP - INTERVAL '2 minutes' OR EXISTS (SELECT 1 FROM v_call_broadcast_leads l
                WHERE l.call_broadcast_uuid = b.call_broadcast_uuid AND l.last_attempt_at >= b.broadcast_last_run))
         RETURNING b.call_broadcast_uuid",
        array("uuid" => $call_broadcast_uuid), "row"
    );
    return !empty($done);
}

/**
 * The numbers that were left waiting: RouteSphere is not there any more, or may not run the campaign any more (it may not have
 * called anybody yet), or a start ended in the middle of its list. They are placed as without RouteSphere. Returns how many, or
 * array('error' => ...).
 *
 * Not before nobody has called a number of the campaign for two minutes and one 'spacing': somebody may still be at it, and
 * RouteSphere is often back by then.
 */
function broadcast_place_left($database, $broadcast, $domain_name) {
    $quiet = "LOCALTIMESTAMP - make_interval(secs => " . (120 + intval($broadcast['broadcast_timeout'])) . ")";
    $row = $database->select(
        "SELECT b.call_broadcast_uuid FROM v_call_broadcasts b
         WHERE b.call_broadcast_uuid = :uuid AND GREATEST(b.broadcast_last_run, b.update_date) < $quiet
           AND EXISTS (SELECT 1 FROM v_call_broadcast_leads l WHERE l.call_broadcast_uuid = b.call_broadcast_uuid AND l.lead_status = 'pending')
           AND NOT EXISTS (SELECT 1 FROM v_call_broadcast_leads l WHERE l.call_broadcast_uuid = b.call_broadcast_uuid AND l.last_attempt_at > $quiet)",
        array("uuid" => $broadcast['call_broadcast_uuid']), "row"
    );
    if (empty($row)) return 0;

    $plan = broadcast_call_plan($database, $broadcast, $broadcast['domain_uuid'], $domain_name);
    if (isset($plan['error'])) return $plan;
    $error = broadcast_switch_error();
    if ($error !== null) return $error;
    return broadcast_place_leads($database, $plan, 'pending');
}

/**
 * Results, retries and closing, every minute, for each campaign with something open.
 * The dialer does all three for a running predictive campaign. RouteSphere does the first two
 * for a campaign that it runs; the clock writes down what RouteSphere could not report, and tells
 * it that a retry is due.
 * $log takes one line of text.
 */
function broadcast_follow_up($database, $log) {
    $open = $database->select(
        "SELECT b.*, d.domain_name FROM v_call_broadcasts b JOIN v_domains d ON d.domain_uuid = b.domain_uuid
         WHERE (b.broadcast_status = 'running' OR EXISTS (SELECT 1 FROM v_call_broadcast_leads l
                WHERE l.call_broadcast_uuid = b.call_broadcast_uuid AND l.lead_status = 'calling'))",
        array(), "all"
    );
    if (!is_array($open)) {
        $log("Could not read the open campaigns");
        return;
    }
    foreach ($open as $b) {
        try {
            $runs = $b['broadcast_status'] === 'running';
            $routesphere = $runs && routesphere_runs_campaigns($database, $b['domain_uuid']);
            if ($runs && !$routesphere && $b['broadcast_pacing_mode'] === 'predictive') {
                campaign_sync($database, $b); // the dialer knows nothing of the calls that RouteSphere has placed
                continue;
            }
            $ended = broadcast_sync_leads($database, $b);
            $its = campaign_is_routespheres($database, $b);
            $again = $left = 0;
            if ($runs && $b['broadcast_retry_enabled'] === 'true') $again = broadcast_place_retries($database, $b, $b['domain_name']);
            $completed = broadcast_close_finished($database, $b, $its);
            // after that: what nobody has called for two hours is over, and nobody is called so late
            if ($runs && !$routesphere && !$completed) $left = broadcast_place_left($database, $b, $b['domain_name']);
        } catch (Throwable $e) {
            $log("Broadcast '{$b['broadcast_name']}' ({$b['call_broadcast_uuid']}): " . $e->getMessage());
            continue;
        }
        if ($ended || $again || $left || $completed) {
            $log("Broadcast '{$b['broadcast_name']}' ({$b['call_broadcast_uuid']}): $ended calls ended, "
                . (is_array($again) ? "retry failed: {$again['error']}" : "$again " . ($routesphere ? "wait for RouteSphere to call again" : "called again"))
                . ($left ? ", without RouteSphere: " . (is_array($left) ? $left['error'] : "$left called") : "") . ($completed ? ", completed" : ""));
        }
    }
}

// ---- predictive campaigns: for the dialer (actions/call-broadcast-dialer.php) and for RouteSphere

/**
 * Get available (idle) agent count for a queue
 * Queries FreeSWITCH call center module via ESL
 */
function get_available_agents($queue_name, $domain_name) {
    // Build full queue name: queue_name@domain_name
    $full_queue_name = $queue_name . '@' . $domain_name;

    $response = (string) event_socket::api("callcenter_config queue list agents $full_queue_name");

    $available = 0;
    $total = 0;
    $on_call = 0;

    $lines = explode("\n", $response);
    foreach ($lines as $line) {
        $line = trim($line);
        if (empty($line) || strpos($line, '+OK') !== false || strpos($line, '-ERR') !== false) continue;
        if (strpos($line, 'Content-') !== false || strpos($line, 'Reply-') !== false) continue;

        // Format: name|system|uuid|type|contact|status|state|max_no_answer|wrap_up_time|reject_delay_time|busy_delay_time|...
        $fields = explode('|', $line);
        if (count($fields) < 7) continue;

        $total++;
        $status = trim($fields[5]); // Available, Logged Out, On Break
        $state = trim($fields[6]);  // Waiting, Receiving, In a queue call

        if ($status === 'Available' && $state === 'Waiting') {
            $available++;
        } elseif ($status === 'Available' && $state === 'In a queue call') {
            $on_call++;
        }
    }

    return array(
        'available' => $available,
        'on_call' => $on_call,
        'total' => $total
    );
}

/**
 * Calculate current abandon rate for a broadcast
 */
function get_abandon_rate($database, $call_broadcast_uuid) {
    $sql = "SELECT
                COUNT(*) FILTER (WHERE lead_status = 'answered' OR abandoned = true) as total_connected,
                COUNT(*) FILTER (WHERE abandoned = true) as total_abandoned
            FROM v_call_broadcast_leads
            WHERE call_broadcast_uuid = :uuid";
    $row = $database->select($sql, array("uuid" => $call_broadcast_uuid), "row");

    if (!$row || intval($row['total_connected']) == 0) return 0.0;

    return (floatval($row['total_abandoned']) / floatval($row['total_connected'])) * 100.0;
}

/**
 * Adjust dial ratio based on abandon rate
 * If abandon rate > max, reduce ratio
 * If abandon rate < max * 0.5, increase ratio (slowly)
 */
function adjust_dial_ratio($current_ratio, $abandon_rate, $max_abandon_rate, $base_ratio) {
    if ($abandon_rate > $max_abandon_rate) {
        // Too many abandons - reduce aggressively
        $new_ratio = $current_ratio * 0.85;
        // Don't go below 1.0 (at least 1 call per agent)
        return max(1.0, round($new_ratio, 2));
    } elseif ($abandon_rate < $max_abandon_rate * 0.5 && $current_ratio < $base_ratio) {
        // Low abandon rate - slowly increase back towards base
        $new_ratio = $current_ratio * 1.05;
        return min($base_ratio, round($new_ratio, 2));
    }
    return $current_ratio;
}
