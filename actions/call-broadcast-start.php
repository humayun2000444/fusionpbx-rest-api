<?php

require_once dirname(__DIR__) . '/lib/call_broadcast.php';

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

    $broadcast_name = $broadcast['broadcast_name'];
    $broadcast_destination_data = $broadcast['broadcast_destination_data'];

    // What every call carries, and whether it can be dialled at all: checked before the broadcast is marked running
    $plan = broadcast_call_plan($database, $broadcast, $db_domain_uuid, $db_domain_name);
    if (isset($plan['error'])) {
        return array("success" => false) + $plan;
    }
    $switch_error = broadcast_switch_error();
    if ($switch_error !== null) {
        return array("success" => false) + $switch_error;
    }

    // Running from now on, for one of those who press Start. A second click finds the campaign running and leaves it
    // alone: it used to set back all numbers, also those that had answered, and everybody was called again.
    $mine = $database->select(
        "UPDATE v_call_broadcasts SET broadcast_status = 'running', broadcast_last_run = NOW(), update_date = NOW()
         WHERE call_broadcast_uuid = :call_broadcast_uuid AND domain_uuid = :domain_uuid
           AND COALESCE(broadcast_status, 'idle') <> 'running'
         RETURNING call_broadcast_uuid",
        array("call_broadcast_uuid" => $call_broadcast_uuid, "domain_uuid" => $db_domain_uuid), "row"
    );
    $starts = !empty($mine);

    // Verify status was updated
    $verify_sql = "SELECT broadcast_status FROM v_call_broadcasts WHERE call_broadcast_uuid = :call_broadcast_uuid";
    $verify_result = $database->select($verify_sql, array("call_broadcast_uuid" => $call_broadcast_uuid), "row");
    if (empty($verify_result) || $verify_result['broadcast_status'] !== 'running') {
        return array(
            "success" => false,
            "error" => "Failed to update broadcast status"
        );
    }

    // Whatever an earlier run left waiting is over: only the numbers on the list now are called
    if ($starts) {
        broadcast_cancel_calls($call_broadcast_uuid);
        broadcast_drop_waiting($database, $call_broadcast_uuid);
        broadcast_cancel_calls($call_broadcast_uuid); // one that was being placed at that very moment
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
    if ($plan['playback_file'] !== '' && $pacing_mode === 'predictive') {
        $pacing_mode = 'power';
    }

    // Parse phone numbers
    $phone_numbers = array_filter(explode("\n", trim($broadcast['broadcast_phone_numbers'])));

    // Insert leads into tracking table (skip duplicates)
    $seen = array();
    foreach ($starts ? $phone_numbers : array() as $phone_line) {
        $phone_line_clean = str_replace(";", "|", $phone_line);
        $phone_parts_clean = explode("|", $phone_line_clean);
        $phone_clean = preg_replace('/\D/', '', trim($phone_parts_clean[0]));
        if (!empty($phone_clean) && is_numeric($phone_clean) && !isset($seen[$phone_clean])) {
            $seen[$phone_clean] = true;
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
                // Reset existing lead for re-run. Not one that is being called for this run already: the campaign counts as
                // running since a moment, and whoever places calls may have been quick.
                $reset_sql = "UPDATE v_call_broadcast_leads SET lead_status = 'pending', attempts = 0,
                              max_attempts = :max_attempts, hangup_cause = NULL, next_retry_at = NULL, last_attempt_at = NULL,
                              billsec = 0, call_duration = 0, xml_cdr_uuid = NULL, abandoned = false, update_date = NOW()
                              WHERE call_broadcast_lead_uuid = :lead_uuid
                                AND NOT COALESCE(lead_status = 'calling' AND last_attempt_at >= (SELECT broadcast_last_run
                                    FROM v_call_broadcasts WHERE call_broadcast_uuid = :broadcast_uuid), false)";
                $database->execute($reset_sql, array(
                    "lead_uuid" => $existing['call_broadcast_lead_uuid'],
                    "broadcast_uuid" => $call_broadcast_uuid,
                    "max_attempts" => $max_attempts
                ));
            }
        }
    }

    // PREDICTIVE MODE: Don't fire calls here - the dialer daemon handles pacing
    if ($pacing_mode === 'predictive') {
        // Reset current dial ratio to base ratio
        $base_ratio = isset($broadcast['broadcast_dial_ratio']) ? floatval($broadcast['broadcast_dial_ratio']) : 1.50;
        if ($starts) {
            $database->execute(
                "UPDATE v_call_broadcasts SET broadcast_current_dial_ratio = :ratio, broadcast_total_answered = 0,
                 broadcast_total_abandoned = 0 WHERE call_broadcast_uuid = :uuid",
                array("ratio" => $base_ratio, "uuid" => $call_broadcast_uuid)
            );
        }

        if (routesphere_runs_campaigns($database, $db_domain_uuid)) {
            routesphere_wake($call_broadcast_uuid);
        } else {
            broadcast_ensure_dialer();
        }

        return array(
            "success" => true,
            "message" => $starts ? "Predictive broadcast started - dialer engine will pace calls based on agent availability" : "Broadcast is running already",
            "callBroadcastUuid" => $call_broadcast_uuid,
            "broadcastName" => $broadcast_name,
            "pacingMode" => "predictive",
            "dialRatio" => $base_ratio,
            "totalLeads" => count($phone_numbers),
            "destination" => $broadcast_destination_data,
            "status" => "running"
        );
    }

    // POWER MODE: the whole list goes to the switch now, spread out by the concurrent limit
    $scheduled_calls = $starts ? broadcast_place_leads($database, $plan, 'pending', '', $plan['start_seconds'])
                               : broadcast_waiting($database, $call_broadcast_uuid);

    return array(
        "success" => true,
        "message" => $starts ? "Broadcast started successfully" : "Broadcast is running already",
        "callBroadcastUuid" => $call_broadcast_uuid,
        "broadcastName" => $broadcast_name,
        "scheduledCalls" => $scheduled_calls,
        "totalNumbers" => count($phone_numbers),
        "destination" => $broadcast_destination_data,
        "status" => "running"
    );
}
