<?php

$required_params = array("callBroadcastUuid");

function do_action($body) {
    global $domain_uuid, $domain_name;

    // Use domain_uuid from request if provided, otherwise use global
    $db_domain_uuid = isset($body->domain_uuid) ? $body->domain_uuid :
                     (isset($body->domainUuid) ? $body->domainUuid : $domain_uuid);

    $call_broadcast_uuid = isset($body->callBroadcastUuid) ? $body->callBroadcastUuid :
                          (isset($body->call_broadcast_uuid) ? $body->call_broadcast_uuid : null);

    if (empty($call_broadcast_uuid)) {
        return array(
            "success" => false,
            "error" => "callBroadcastUuid is required"
        );
    }

    $database = new database;

    // Get domain name
    $db_domain_name = $domain_name;
    $sql = "SELECT domain_name FROM v_domains WHERE domain_uuid = :domain_uuid";
    $domain_row = $database->select($sql, array("domain_uuid" => $db_domain_uuid), "row");
    if ($domain_row) {
        $db_domain_name = $domain_row['domain_name'];
    }

    // Get broadcast details
    $sql = "SELECT * FROM v_call_broadcasts
            WHERE call_broadcast_uuid = :call_broadcast_uuid
            AND domain_uuid = :domain_uuid";

    $broadcast = $database->select($sql, array(
        "call_broadcast_uuid" => $call_broadcast_uuid,
        "domain_uuid" => $db_domain_uuid
    ), "row");

    if (empty($broadcast)) {
        return array(
            "success" => false,
            "error" => "Broadcast not found"
        );
    }

    // Check if there are phone numbers
    if (empty($broadcast['broadcast_phone_numbers'])) {
        return array(
            "success" => false,
            "error" => "No phone numbers in broadcast"
        );
    }

    // Get broadcast settings
    $broadcast_name = $broadcast['broadcast_name'];
    $broadcast_start_time = is_numeric($broadcast['broadcast_start_time']) ? $broadcast['broadcast_start_time'] : 3;
    $broadcast_timeout = is_numeric($broadcast['broadcast_timeout']) ? $broadcast['broadcast_timeout'] : 30;
    $broadcast_concurrent_limit = is_numeric($broadcast['broadcast_concurrent_limit']) ? $broadcast['broadcast_concurrent_limit'] : 5;
    $broadcast_caller_id_name = !empty($broadcast['broadcast_caller_id_name']) ? $broadcast['broadcast_caller_id_name'] : 'Call Broadcast';
    // Support multiple caller IDs (comma-separated) - random pick per call
    $broadcast_caller_id_raw = !empty($broadcast['broadcast_caller_id_number']) ? $broadcast['broadcast_caller_id_number'] : '0000000000';
    $broadcast_caller_id_pool = array_filter(array_map('trim', explode(',', $broadcast_caller_id_raw)));
    if (empty($broadcast_caller_id_pool)) $broadcast_caller_id_pool = array('0000000000');
    $broadcast_destination_data = $broadcast['broadcast_destination_data'];
    $broadcast_avmd = $broadcast['broadcast_avmd'];
    $broadcast_accountcode = !empty($broadcast['broadcast_accountcode']) ? $broadcast['broadcast_accountcode'] : $db_domain_name;
    $broadcast_toll_allow = isset($broadcast['broadcast_toll_allow']) ? trim((string) $broadcast['broadcast_toll_allow']) : '';
    if ($broadcast_toll_allow === '') {
        $broadcast_toll_allow = broadcast_default_toll_allow($database);
    }
    $broadcast_destination_type = isset($broadcast['broadcast_destination_type']) ? trim($broadcast['broadcast_destination_type']) : '';

    // Stored values go into the originate command for every call, and the row may predate the checks in
    // create/update or have been written straight to the database: refuse anything that could inject (2026-12 incident)
    $invalid = broadcast_field_error(array("call_broadcast_uuid" => $call_broadcast_uuid, "domain_uuid" => $db_domain_uuid,
        "domain_name" => $db_domain_name, "toll_allow" => $broadcast_toll_allow) + $broadcast);
    if ($invalid !== null) {
        return array("success" => false) + $invalid;
    }

    // PLAYBACK destination - the answered party hears a recording instead of
    // being connected to a person. broadcast_destination_data then holds the
    // recording FILENAME rather than an extension, resolved against the domain's
    // recordings directory exactly the way recording-list.php resolves it.
    // Checked here, before the broadcast is marked running, so a missing file
    // fails the start instead of dialling the whole list into silence.
    $broadcast_playback_file = '';
    if ($broadcast_destination_type === 'playback') {
        if (empty($broadcast_destination_data)) {
            return array(
                "success" => false,
                "error" => "No recording selected for this broadcast"
            );
        }
        $broadcast_settings = new settings(array("domain_uuid" => $db_domain_uuid));
        $switch_recordings = $broadcast_settings->get('switch', 'recordings', '/var/lib/freeswitch/recordings');
        $broadcast_playback_file = $switch_recordings.'/'.$db_domain_name.'/'.basename($broadcast_destination_data);
        if (!is_readable($broadcast_playback_file)) {
            return array(
                "success" => false,
                "error" => "Recording not found on this server: ".basename($broadcast_destination_data)
            );
        }
    }

    // Update status to 'running' first
    $update_sql = "UPDATE v_call_broadcasts SET broadcast_status = 'running', broadcast_last_run = NOW(), update_date = NOW()
                   WHERE call_broadcast_uuid = :call_broadcast_uuid AND domain_uuid = :domain_uuid";
    try {
        $database->execute($update_sql, array(
            "call_broadcast_uuid" => $call_broadcast_uuid,
            "domain_uuid" => $db_domain_uuid
        ));
    } catch (Exception $e) {
        return array(
            "success" => false,
            "error" => "Failed to update broadcast status: " . $e->getMessage()
        );
    }

    // Verify status was updated
    $verify_sql = "SELECT broadcast_status FROM v_call_broadcasts WHERE call_broadcast_uuid = :call_broadcast_uuid";
    $verify_result = $database->select($verify_sql, array("call_broadcast_uuid" => $call_broadcast_uuid), "row");
    if (empty($verify_result) || $verify_result['broadcast_status'] !== 'running') {
        return array(
            "success" => false,
            "error" => "Failed to update broadcast status"
        );
    }

    // Try to create event socket connection
    $fp = null;
    $esl_available = false;
    if (class_exists('event_socket')) {
        $fp = @event_socket::create();
        $esl_available = ($fp !== false && $fp !== null);
    }

    if (!$esl_available) {
        // Update status back to idle if ESL not available
        $database->execute("UPDATE v_call_broadcasts SET broadcast_status = 'idle' WHERE call_broadcast_uuid = :call_broadcast_uuid",
            array("call_broadcast_uuid" => $call_broadcast_uuid));
        return array(
            "success" => false,
            "error" => "Failed to connect to Event Socket - FreeSWITCH may not be running"
        );
    }

    // Retry settings
    $retry_enabled = isset($broadcast['broadcast_retry_enabled']) && $broadcast['broadcast_retry_enabled'] === 'true';
    $retry_max = isset($broadcast['broadcast_retry_max']) ? intval($broadcast['broadcast_retry_max']) : 0;
    $max_attempts = $retry_enabled ? ($retry_max + 1) : 1; // +1 for initial attempt

    // Check pacing mode
    $pacing_mode = isset($broadcast['broadcast_pacing_mode']) ? $broadcast['broadcast_pacing_mode'] : 'power';

    // Predictive pacing counts free AGENTS in the destination queue. A playback
    // campaign has no agents, so predictive would read zero and never dial at
    // all. Pace those by the concurrent limit instead.
    if ($broadcast_playback_file !== '' && $pacing_mode === 'predictive') {
        $pacing_mode = 'power';
    }

    // Where the answered leg goes: a dialplan destination, or the recording.
    // ${broadcast_audio_file} is expanded by FreeSWITCH when the application
    // runs, which keeps a filename containing spaces off the originate command
    // line, where it would be split as an argument.
    $dial_target = ($broadcast_playback_file !== '')
        ? '&playback(${broadcast_audio_file})'
        : $broadcast_destination_data." XML ".$db_domain_name;

    // Parse phone numbers
    $phone_numbers = array_filter(explode("\n", trim($broadcast['broadcast_phone_numbers'])));
    $sched_seconds = $broadcast_start_time;
    $count = 1;
    $scheduled_calls = 0;

    // Insert leads into tracking table (skip duplicates)
    foreach ($phone_numbers as $phone_line) {
        $phone_line_clean = str_replace(";", "|", $phone_line);
        $phone_parts_clean = explode("|", $phone_line_clean);
        $phone_clean = preg_replace('/\D/', '', trim($phone_parts_clean[0]));
        if (!empty($phone_clean) && is_numeric($phone_clean)) {
            // Check if lead already exists for this broadcast
            $check_sql = "SELECT call_broadcast_lead_uuid FROM v_call_broadcast_leads
                          WHERE call_broadcast_uuid = :broadcast_uuid AND phone_number = :phone";
            $existing = $database->select($check_sql, array(
                "broadcast_uuid" => $call_broadcast_uuid,
                "phone" => $phone_clean
            ), "row");

            if (empty($existing)) {
                $lead_uuid = uuid();
                $insert_lead_sql = "INSERT INTO v_call_broadcast_leads
                    (call_broadcast_lead_uuid, call_broadcast_uuid, domain_uuid, phone_number, lead_status, attempts, max_attempts, insert_date)
                    VALUES (:lead_uuid, :broadcast_uuid, :domain_uuid, :phone, 'pending', 0, :max_attempts, NOW())";
                try {
                    $database->execute($insert_lead_sql, array(
                        "lead_uuid" => $lead_uuid,
                        "broadcast_uuid" => $call_broadcast_uuid,
                        "domain_uuid" => $db_domain_uuid,
                        "phone" => $phone_clean,
                        "max_attempts" => $max_attempts
                    ));
                } catch (Exception $e) {
                    // Skip duplicate or error, continue
                }
            } else {
                // Reset existing lead for re-run
                $reset_sql = "UPDATE v_call_broadcast_leads SET lead_status = 'pending', attempts = 0,
                              max_attempts = :max_attempts, hangup_cause = NULL, next_retry_at = NULL, update_date = NOW()
                              WHERE call_broadcast_lead_uuid = :lead_uuid";
                $database->execute($reset_sql, array(
                    "lead_uuid" => $existing['call_broadcast_lead_uuid'],
                    "max_attempts" => $max_attempts
                ));
            }
        }
    }

    // PREDICTIVE MODE: Don't fire calls here - the dialer daemon handles pacing
    if ($pacing_mode === 'predictive') {
        // Reset current dial ratio to base ratio
        $base_ratio = isset($broadcast['broadcast_dial_ratio']) ? floatval($broadcast['broadcast_dial_ratio']) : 1.50;
        $database->execute(
            "UPDATE v_call_broadcasts SET broadcast_current_dial_ratio = :ratio, broadcast_total_answered = 0,
             broadcast_total_abandoned = 0 WHERE call_broadcast_uuid = :uuid",
            array("ratio" => $base_ratio, "uuid" => $call_broadcast_uuid)
        );

        // Start the dialer daemon if not already running
        $pid_file = '/var/run/fusionpbx/dialer.pid';
        $dialer_running = false;
        if (file_exists($pid_file)) {
            $pid = trim(file_get_contents($pid_file));
            if ($pid && file_exists("/proc/$pid")) {
                $dialer_running = true;
            }
        }
        if (!$dialer_running) {
            $dialer_script = '/var/www/fusionpbx/app/rest_api/actions/call-broadcast-dialer.php';
            exec("nohup php $dialer_script > /dev/null 2>&1 &");
        }

        return array(
            "success" => true,
            "message" => "Predictive broadcast started - dialer engine will pace calls based on agent availability",
            "callBroadcastUuid" => $call_broadcast_uuid,
            "broadcastName" => $broadcast_name,
            "pacingMode" => "predictive",
            "dialRatio" => $base_ratio,
            "totalLeads" => count($phone_numbers),
            "destination" => $broadcast_destination_data,
            "status" => "running"
        );
    }

    // POWER MODE: Fire all calls at once with batch scheduling (original behavior)
    foreach ($phone_numbers as $phone_line) {
        // Parse phone number (may contain other data separated by | or ;)
        $phone_line = str_replace(";", "|", $phone_line);
        $phone_parts = explode("|", $phone_line);
        $phone_number = preg_replace('/\D/', '', trim($phone_parts[0]));

        if (!empty($phone_number) && is_numeric($phone_number)) {
            // Randomly pick a caller ID from the pool for this call
            $broadcast_caller_id_number = $broadcast_caller_id_pool[array_rand($broadcast_caller_id_pool)];

            // Build channel variables
            // For outbound broadcast:
            //   origination_caller_id = what called party sees (company caller ID)
            //   caller_id = what shows in call center queue (destination number being called)
            // Use ^^: prefix to export variables through all legs including loopback
            $channel_variables = "^^:ignore_early_media=true:ignore_display_updates=true:sip_cid_type=none";
            $channel_variables .= ":origination_number=" . $phone_number;
            $channel_variables .= ":destination_number=" . $phone_number;
            $channel_variables .= ":origination_caller_id_name='" . $broadcast_caller_id_name . "'";
            $channel_variables .= ":origination_caller_id_number=" . $broadcast_caller_id_number;
            // Set caller_id to destination number for queue display (both Name and Number)
            $channel_variables .= ":caller_id_number=" . $phone_number;
            $channel_variables .= ":caller_id_name=" . $phone_number;
            $channel_variables .= ":effective_caller_id_number=" . $phone_number;
            $channel_variables .= ":effective_caller_id_name=" . $phone_number;
            $channel_variables .= ":domain_uuid=" . $db_domain_uuid;
            $channel_variables .= ":domain=" . $db_domain_name;
            $channel_variables .= ":domain_name=" . $db_domain_name;
            $channel_variables .= ":accountcode='" . $broadcast_accountcode . "'";
            $channel_variables .= ":call_broadcast_uuid=" . $call_broadcast_uuid;
            if ($broadcast_playback_file !== '') {
                $channel_variables .= ":broadcast_audio_file='" . $broadcast_playback_file . "'";
            }

            if (!empty($broadcast_toll_allow)) {
                $channel_variables .= ":toll_allow='" . $broadcast_toll_allow . "'";
            }

            // AMD (Answering Machine Detection) settings
            // If AMD is enabled, use silence detection to filter machines
            if ($broadcast_avmd == "true") {
                // Use wait_for_silence to detect answering machines
                // Human: says "Hello?" then waits (quick silence)
                // Machine: plays long greeting (no quick silence)
                // Parameters: silence_thresh silence_hits listen_hits timeout_ms
                if ($broadcast_playback_file === '') {
                    // quoted: "<extension> XML <context>" holds spaces, which would split the originate arguments
                    $channel_variables .= ":amd_destination='" . $broadcast_destination_data . "'";
                }
                $channel_variables .= ":execute_on_answer='wait_for_silence 200 25 3 4000'";

                // Build origination URL
                $origination_url = "{" . $channel_variables . "}loopback/" . $phone_number . "/" . $db_domain_name;

                // Get context
                $context = $db_domain_name;

                // After wait_for_silence, transfer to destination
                // If silence detected = human, if timeout = machine (but we'll transfer anyway for simplicity)
                $cmd = "bgapi sched_api +" . $sched_seconds . " " . $call_broadcast_uuid . " bgapi originate " .
                       $origination_url . " " . $dial_target;
            } else {
                // No AMD - direct transfer to destination
                $origination_url = "{" . $channel_variables . "}loopback/" . $phone_number . "/" . $db_domain_name;

                // Get context
                $context = $db_domain_name;

                // Schedule the call
                $cmd = "bgapi sched_api +" . $sched_seconds . " " . $call_broadcast_uuid . " bgapi originate " .
                       $origination_url . " " . $dial_target;
            }

            @event_socket::command($cmd);
            $scheduled_calls++;

            // Update lead status to 'calling'
            $update_lead_sql = "UPDATE v_call_broadcast_leads SET lead_status = 'calling',
                                attempts = attempts + 1, last_attempt_at = NOW(), update_date = NOW()
                                WHERE call_broadcast_uuid = :broadcast_uuid AND phone_number = :phone AND lead_status IN ('pending', 'retry_pending')";
            try {
                $database->execute($update_lead_sql, array(
                    "broadcast_uuid" => $call_broadcast_uuid,
                    "phone" => $phone_number
                ));
            } catch (Exception $e) {
                // non-critical, continue
            }

            // Spread calls out based on concurrent limit
            if ($broadcast_concurrent_limit > 0 && $broadcast_timeout > 0) {
                if ($count >= $broadcast_concurrent_limit) {
                    $sched_seconds = $sched_seconds + $broadcast_timeout;
                    $count = 0;
                }
            }

            $count++;
        }
    }

    return array(
        "success" => true,
        "message" => "Broadcast started successfully",
        "callBroadcastUuid" => $call_broadcast_uuid,
        "broadcastName" => $broadcast_name,
        "scheduledCalls" => $scheduled_calls,
        "totalNumbers" => count($phone_numbers),
        "destination" => $broadcast_destination_data,
        "status" => "running"
    );
}

/**
 * What a broadcast call should present as its dialling permission.
 *
 * An outbound route may gate on ${toll_allow} - every BTCL domain does:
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
 * Inert where no route reads the variable, which is the case on CCL.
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

// Broadcast values end up in the originate command that places each call:
// the destination as the extension to dial (for 'playback', a file name in a
// variable), the rest as variables in a {^^:name='value':...} list.
// FreeSWITCH's originate strips those single quotes BEFORE it splits the list
// on ':', so the quoting does not protect a ':' - free text holding one could
// add a variable such as execute_on_answer. Hence the ':' checks on top of
// the shared validators (2026-12 incident). Defined in each call-broadcast
// file that needs them: those files are loaded independently.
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
