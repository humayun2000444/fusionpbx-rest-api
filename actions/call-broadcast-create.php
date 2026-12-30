<?php

$required_params = array("broadcastName");

function do_action($body) {
    global $domain_uuid, $domain_name;

    // Use domain_uuid from request if provided, otherwise use global
    $db_domain_uuid = isset($body->domain_uuid) ? $body->domain_uuid :
                     (isset($body->domainUuid) ? $body->domainUuid : $domain_uuid);

    $broadcast_name = isset($body->broadcastName) ? $body->broadcastName :
                     (isset($body->broadcast_name) ? $body->broadcast_name : null);

    if (empty($broadcast_name)) {
        return array(
            "success" => false,
            "error" => "broadcastName is required"
        );
    }

    // Get optional parameters
    $broadcast_description = isset($body->broadcastDescription) ? $body->broadcastDescription :
                            (isset($body->broadcast_description) ? $body->broadcast_description : '');

    $broadcast_start_time = isset($body->broadcastStartTime) ? $body->broadcastStartTime :
                           (isset($body->broadcast_start_time) ? $body->broadcast_start_time : 3);

    $broadcast_timeout = isset($body->broadcastTimeout) ? $body->broadcastTimeout :
                        (isset($body->broadcast_timeout) ? $body->broadcast_timeout : 30);

    $broadcast_concurrent_limit = isset($body->broadcastConcurrentLimit) ? $body->broadcastConcurrentLimit :
                                 (isset($body->broadcast_concurrent_limit) ? $body->broadcast_concurrent_limit : 5);

    $broadcast_caller_id_name = isset($body->broadcastCallerIdName) ? $body->broadcastCallerIdName :
                               (isset($body->broadcast_caller_id_name) ? $body->broadcast_caller_id_name : 'Call Broadcast');

    $broadcast_caller_id_number = isset($body->broadcastCallerIdNumber) ? $body->broadcastCallerIdNumber :
                                 (isset($body->broadcast_caller_id_number) ? $body->broadcast_caller_id_number : '0000000000');

    $broadcast_destination_type = isset($body->broadcastDestinationType) ? $body->broadcastDestinationType :
                                 (isset($body->broadcast_destination_type) ? $body->broadcast_destination_type : 'extension');

    $broadcast_destination_data = isset($body->broadcastDestinationData) ? $body->broadcastDestinationData :
                                 (isset($body->broadcast_destination_data) ? $body->broadcast_destination_data : '');

    $broadcast_phone_numbers = isset($body->broadcastPhoneNumbers) ? $body->broadcastPhoneNumbers :
                              (isset($body->broadcast_phone_numbers) ? $body->broadcast_phone_numbers : '');

    $broadcast_avmd = isset($body->broadcastAvmd) ? $body->broadcastAvmd :
                     (isset($body->broadcast_avmd) ? $body->broadcast_avmd : 'false');

    $broadcast_accountcode = isset($body->broadcastAccountcode) ? $body->broadcastAccountcode :
                            (isset($body->broadcast_accountcode) ? $body->broadcast_accountcode : $domain_name);
    //Dialling permission asserted on the call. Left empty the dialler falls
    //back to call_broadcast.default_toll_allow, because an outbound route may
    //gate on ${toll_allow} and a loopback leg carries none of its own.
    $broadcast_toll_allow = isset($body->broadcastTollAllow) ? $body->broadcastTollAllow :
                            (isset($body->broadcast_toll_allow) ? $body->broadcast_toll_allow : '');

    // Schedule parameters
    $schedule_enabled = isset($body->scheduleEnabled) ? ($body->scheduleEnabled === true || $body->scheduleEnabled === 'true') :
                       (isset($body->schedule_enabled) ? ($body->schedule_enabled === true || $body->schedule_enabled === 'true') : false);

    $schedule_type = isset($body->scheduleType) ? $body->scheduleType :
                    (isset($body->schedule_type) ? $body->schedule_type : 'one_time');

    $schedule_date = isset($body->scheduleDate) ? $body->scheduleDate :
                    (isset($body->schedule_date) ? $body->schedule_date : null);

    $schedule_time = isset($body->scheduleTime) ? $body->scheduleTime :
                    (isset($body->schedule_time) ? $body->schedule_time : null);

    $schedule_days = isset($body->scheduleDays) ? $body->scheduleDays :
                    (isset($body->schedule_days) ? $body->schedule_days : null);

    // Handle schedule_days as array
    if (is_array($schedule_days)) {
        $schedule_days = implode(',', $schedule_days);
    }

    $schedule_end_date = isset($body->scheduleEndDate) ? $body->scheduleEndDate :
                        (isset($body->schedule_end_date) ? $body->schedule_end_date : null);

    // Retry parameters
    $retry_enabled = isset($body->retryEnabled) ? ($body->retryEnabled === true || $body->retryEnabled === 'true') :
                    (isset($body->retry_enabled) ? ($body->retry_enabled === true || $body->retry_enabled === 'true') : false);

    $retry_max = isset($body->retryMax) ? intval($body->retryMax) :
                (isset($body->retry_max) ? intval($body->retry_max) : 0);

    $retry_interval = isset($body->retryInterval) ? intval($body->retryInterval) :
                     (isset($body->retry_interval) ? intval($body->retry_interval) : 300);

    $retry_causes = isset($body->retryCauses) ? $body->retryCauses :
                   (isset($body->retry_causes) ? $body->retry_causes :
                   'NO_ANSWER,ORIGINATOR_CANCEL,USER_BUSY,NO_USER_RESPONSE,CALL_REJECTED,NORMAL_TEMPORARY_FAILURE');

    // Handle retry_causes as array
    if (is_array($retry_causes)) {
        $retry_causes = implode(',', $retry_causes);
    }

    // Predictive dialer parameters
    $pacing_mode = isset($body->broadcastPacingMode) ? $body->broadcastPacingMode :
                  (isset($body->broadcast_pacing_mode) ? $body->broadcast_pacing_mode : 'power');

    $dial_ratio = isset($body->broadcastDialRatio) ? floatval($body->broadcastDialRatio) :
                 (isset($body->broadcast_dial_ratio) ? floatval($body->broadcast_dial_ratio) : 1.50);

    $max_abandon_rate = isset($body->broadcastMaxAbandonRate) ? floatval($body->broadcastMaxAbandonRate) :
                       (isset($body->broadcast_max_abandon_rate) ? floatval($body->broadcast_max_abandon_rate) : 3.00);

    // These go into the originate command that places every call: refuse anything that could inject into it (2026-12 incident)
    $invalid = broadcast_field_error(array(
        "broadcast_caller_id_name" => $broadcast_caller_id_name,
        "broadcast_caller_id_number" => $broadcast_caller_id_number,
        "broadcast_destination_type" => $broadcast_destination_type,
        "broadcast_destination_data" => $broadcast_destination_data,
        "broadcast_accountcode" => $broadcast_accountcode,
        "broadcast_toll_allow" => $broadcast_toll_allow
    ));
    if ($invalid !== null) {
        return array("success" => false) + $invalid;
    }

    // Handle phone numbers as array or string
    if (is_array($broadcast_phone_numbers)) {
        $broadcast_phone_numbers = implode("\n", $broadcast_phone_numbers);
    }

    // Generate UUID
    $call_broadcast_uuid = uuid();

    $database = new database;

    // Build dynamic SQL with only non-null values
    $columns = array(
        "call_broadcast_uuid", "domain_uuid", "broadcast_name",
        "broadcast_start_time", "broadcast_timeout", "broadcast_concurrent_limit",
        "broadcast_caller_id_name", "broadcast_caller_id_number",
        "broadcast_destination_type", "broadcast_avmd",
        "broadcast_schedule_enabled", "broadcast_schedule_type",
        "broadcast_status", "insert_date"
    );

    $values = array(
        ":call_broadcast_uuid", ":domain_uuid", ":broadcast_name",
        ":broadcast_start_time", ":broadcast_timeout", ":broadcast_concurrent_limit",
        ":broadcast_caller_id_name", ":broadcast_caller_id_number",
        ":broadcast_destination_type", ":broadcast_avmd",
        ":broadcast_schedule_enabled", ":broadcast_schedule_type",
        "'idle'", "NOW()"
    );

    $parameters = array(
        "call_broadcast_uuid" => $call_broadcast_uuid,
        "domain_uuid" => $db_domain_uuid,
        "broadcast_name" => $broadcast_name,
        "broadcast_start_time" => $broadcast_start_time,
        "broadcast_timeout" => $broadcast_timeout,
        "broadcast_concurrent_limit" => $broadcast_concurrent_limit,
        "broadcast_caller_id_name" => $broadcast_caller_id_name,
        "broadcast_caller_id_number" => $broadcast_caller_id_number,
        "broadcast_destination_type" => $broadcast_destination_type,
        "broadcast_avmd" => $broadcast_avmd,
        "broadcast_schedule_enabled" => $schedule_enabled ? 'true' : 'false',
        "broadcast_schedule_type" => $schedule_type
    );

    // Add optional fields only if they have values
    $optional_fields = array(
        "broadcast_description" => $broadcast_description,
        "broadcast_destination_data" => $broadcast_destination_data,
        "broadcast_phone_numbers" => $broadcast_phone_numbers,
        "broadcast_accountcode" => $broadcast_accountcode,
        "broadcast_toll_allow" => $broadcast_toll_allow,
        "broadcast_schedule_date" => $schedule_date,
        "broadcast_schedule_time" => $schedule_time,
        "broadcast_schedule_days" => $schedule_days,
        "broadcast_schedule_end_date" => $schedule_end_date,
        "broadcast_retry_causes" => $retry_causes
    );

    // Always add retry fields (they have defaults)
    $columns[] = "broadcast_retry_enabled";
    $values[] = ":broadcast_retry_enabled";
    $parameters["broadcast_retry_enabled"] = $retry_enabled ? 'true' : 'false';

    $columns[] = "broadcast_retry_max";
    $values[] = ":broadcast_retry_max";
    $parameters["broadcast_retry_max"] = $retry_max;

    $columns[] = "broadcast_retry_interval";
    $values[] = ":broadcast_retry_interval";
    $parameters["broadcast_retry_interval"] = $retry_interval;

    // Predictive dialer fields
    $columns[] = "broadcast_pacing_mode";
    $values[] = ":broadcast_pacing_mode";
    $parameters["broadcast_pacing_mode"] = $pacing_mode;

    $columns[] = "broadcast_dial_ratio";
    $values[] = ":broadcast_dial_ratio";
    $parameters["broadcast_dial_ratio"] = $dial_ratio;

    $columns[] = "broadcast_max_abandon_rate";
    $values[] = ":broadcast_max_abandon_rate";
    $parameters["broadcast_max_abandon_rate"] = $max_abandon_rate;

    $columns[] = "broadcast_current_dial_ratio";
    $values[] = ":broadcast_current_dial_ratio";
    $parameters["broadcast_current_dial_ratio"] = $dial_ratio;

    foreach ($optional_fields as $field => $value) {
        if (!empty($value)) {
            $columns[] = $field;
            $values[] = ":" . $field;
            $parameters[$field] = $value;
        }
    }

    $sql = "INSERT INTO v_call_broadcasts (" . implode(", ", $columns) . ") VALUES (" . implode(", ", $values) . ")";

    try {
        $database->execute($sql, $parameters);
    } catch (Exception $e) {
        return array(
            "success" => false,
            "error" => "Failed to create broadcast: " . $e->getMessage()
        );
    }

    // Verify the broadcast was actually created
    $verify_sql = "SELECT call_broadcast_uuid FROM v_call_broadcasts WHERE call_broadcast_uuid = :call_broadcast_uuid";
    $verify_result = $database->select($verify_sql, array("call_broadcast_uuid" => $call_broadcast_uuid), "row");
    if (empty($verify_result)) {
        return array(
            "success" => false,
            "error" => "Broadcast creation failed - database insert did not succeed"
        );
    }

    return array(
        "success" => true,
        "message" => "Broadcast created successfully",
        "callBroadcastUuid" => $call_broadcast_uuid
    );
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
