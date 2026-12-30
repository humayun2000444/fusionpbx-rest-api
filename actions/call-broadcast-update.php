<?php

$required_params = array("callBroadcastUuid");

function do_action($body) {
    global $domain_uuid;




    // Use domain_uuid from request if provided, otherwise use global
    $db_domain_uuid = isset($body->domain_uuid) ? $body->domain_uuid : $domain_uuid;

    $call_broadcast_uuid = isset($body->callBroadcastUuid) ? $body->callBroadcastUuid :
                          (isset($body->call_broadcast_uuid) ? $body->call_broadcast_uuid : null);

    if (empty($call_broadcast_uuid)) {
        return array(
            "success" => false,
            "error" => "callBroadcastUuid is required"
        );
    }

    $database = new database;

    // Check if broadcast exists (its destination type / data are needed to check a new destination)
    $sql = "SELECT call_broadcast_uuid, broadcast_destination_type, broadcast_destination_data FROM v_call_broadcasts
            WHERE call_broadcast_uuid = :call_broadcast_uuid
            AND domain_uuid = :domain_uuid";

    $exists = $database->select($sql, array(
        "call_broadcast_uuid" => $call_broadcast_uuid,
        "domain_uuid" => $db_domain_uuid
    ), "row");

    if (empty($exists)) {
        return array(
            "success" => false,
            "error" => "Broadcast not found"
        );
    }

    // Build update query dynamically
    $updates = array();
    $parameters = array(
        "call_broadcast_uuid" => $call_broadcast_uuid,
        "domain_uuid" => $db_domain_uuid
    );

    $field_mappings = array(
        "broadcastName" => "broadcast_name",
        "broadcast_name" => "broadcast_name",
        "broadcastDescription" => "broadcast_description",
        "broadcast_description" => "broadcast_description",
        "broadcastStartTime" => "broadcast_start_time",
        "broadcast_start_time" => "broadcast_start_time",
        "broadcastTimeout" => "broadcast_timeout",
        "broadcast_timeout" => "broadcast_timeout",
        "broadcastConcurrentLimit" => "broadcast_concurrent_limit",
        "broadcast_concurrent_limit" => "broadcast_concurrent_limit",
        "broadcastCallerIdName" => "broadcast_caller_id_name",
        "broadcast_caller_id_name" => "broadcast_caller_id_name",
        "broadcastCallerIdNumber" => "broadcast_caller_id_number",
        "broadcast_caller_id_number" => "broadcast_caller_id_number",
        "broadcastDestinationType" => "broadcast_destination_type",
        "broadcast_destination_type" => "broadcast_destination_type",
        "broadcastDestinationData" => "broadcast_destination_data",
        "broadcast_destination_data" => "broadcast_destination_data",
        "broadcastPhoneNumbers" => "broadcast_phone_numbers",
        "broadcast_phone_numbers" => "broadcast_phone_numbers",
        "broadcastAvmd" => "broadcast_avmd",
        "broadcast_avmd" => "broadcast_avmd",
        "broadcastAccountcode" => "broadcast_accountcode",
        "broadcast_accountcode" => "broadcast_accountcode",
        "broadcastTollAllow" => "broadcast_toll_allow",
        "broadcast_toll_allow" => "broadcast_toll_allow",
        // Schedule fields
        "scheduleEnabled" => "broadcast_schedule_enabled",
        "schedule_enabled" => "broadcast_schedule_enabled",
        "scheduleType" => "broadcast_schedule_type",
        "schedule_type" => "broadcast_schedule_type",
        "scheduleDate" => "broadcast_schedule_date",
        "schedule_date" => "broadcast_schedule_date",
        "scheduleTime" => "broadcast_schedule_time",
        "schedule_time" => "broadcast_schedule_time",
        "scheduleDays" => "broadcast_schedule_days",
        "schedule_days" => "broadcast_schedule_days",
        "scheduleEndDate" => "broadcast_schedule_end_date",
        "schedule_end_date" => "broadcast_schedule_end_date",
        // Retry fields
        "retryEnabled" => "broadcast_retry_enabled",
        "retry_enabled" => "broadcast_retry_enabled",
        "retryMax" => "broadcast_retry_max",
        "retry_max" => "broadcast_retry_max",
        "retryInterval" => "broadcast_retry_interval",
        "retry_interval" => "broadcast_retry_interval",
        "retryCauses" => "broadcast_retry_causes",
        "retry_causes" => "broadcast_retry_causes",
        // Predictive dialer fields
        "broadcastPacingMode" => "broadcast_pacing_mode",
        "broadcast_pacing_mode" => "broadcast_pacing_mode",
        "broadcastDialRatio" => "broadcast_dial_ratio",
        "broadcast_dial_ratio" => "broadcast_dial_ratio",
        "broadcastMaxAbandonRate" => "broadcast_max_abandon_rate",
        "broadcast_max_abandon_rate" => "broadcast_max_abandon_rate"
    );

    // Date/time fields that must be NULL instead of empty string (PostgreSQL rejects "" for date/time types)
    $nullable_fields = array(
        "broadcast_schedule_date", "broadcast_schedule_time",
        "broadcast_schedule_end_date", "broadcast_schedule_days"
    );

    foreach ($field_mappings as $input_field => $db_field) {
        if (isset($body->$input_field)) {
            $value = $body->$input_field;

            // Handle phone numbers as array
            if ($db_field == "broadcast_phone_numbers" && is_array($value)) {
                $value = implode("\n", $value);
            }

            // Handle schedule_days as array
            if ($db_field == "broadcast_schedule_days" && is_array($value)) {
                $value = implode(",", $value);
            }

            // Handle boolean fields
            if ($db_field == "broadcast_schedule_enabled" || $db_field == "broadcast_retry_enabled") {
                $value = ($value === true || $value === 'true') ? 'true' : 'false';
            }

            // Handle retry_causes as array
            if ($db_field == "broadcast_retry_causes" && is_array($value)) {
                $value = implode(",", $value);
            }

            // Convert empty strings to NULL for date/time columns
            if (in_array($db_field, $nullable_fields) && (is_string($value) && trim($value) === '' || (is_array($value) && empty($value)))) {
                $value = null;
            }

            // Keyed by COLUMN: callers send both spellings (broadcastName and
            // broadcast_name — the CRM gateway adds the snake_case twin of every
            // field), and listing the column twice made PostgreSQL refuse the
            // whole update: "multiple assignments to same column".
            $updates[$db_field] = "$db_field = :$db_field";
            $parameters[$db_field] = $value;
        }
    }

    if (empty($updates)) {
        return array(
            "success" => false,
            "error" => "No fields to update"
        );
    }

    // The new values that go into the originate command placing every call: refuse anything that could
    // inject into it (2026-12 incident). A destination is checked against its type, the stored type / data
    // filling in for whichever of the two this request leaves out.
    $new_values = array_intersect_key($parameters, $updates);
    if (isset($new_values['broadcast_destination_type']) || isset($new_values['broadcast_destination_data'])) {
        $new_values += $exists;
    }
    $invalid = broadcast_field_error($new_values);
    if ($invalid !== null) {
        return array("success" => false) + $invalid;
    }

    // Add update_date
    $updates[] = "update_date = NOW()";

    $sql = "UPDATE v_call_broadcasts SET " . implode(", ", $updates) .
           " WHERE call_broadcast_uuid = :call_broadcast_uuid AND domain_uuid = :domain_uuid";

    try {
        $result = $database->execute($sql, $parameters);
        if ($result === false) {
            $msg = isset($database->message['message']) ? $database->message['message'] : 'Unknown database error';
            error_log("BROADCAST_UPDATE_ERROR: " . $msg);
            return array(
                "success" => false,
                "error" => "Failed to update broadcast: " . $msg
            );
        }
    } catch (Exception $e) {
        return array(
            "success" => false,
            "error" => "Failed to update broadcast: " . $e->getMessage()
        );
    }

    // Verify update by checking update_date
    $verify_sql = "SELECT update_date FROM v_call_broadcasts WHERE call_broadcast_uuid = :call_broadcast_uuid";
    $verify_result = $database->select($verify_sql, array("call_broadcast_uuid" => $call_broadcast_uuid), "row");
    if (empty($verify_result) || empty($verify_result['update_date'])) {
        return array(
            "success" => false,
            "error" => "Broadcast update failed - database update did not succeed"
        );
    }

    return array(
        "success" => true,
        "message" => "Broadcast updated successfully",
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
