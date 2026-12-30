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

    // Whatever an earlier run left waiting is over: only the numbers on the list now are called
    broadcast_cancel_calls($call_broadcast_uuid);
    broadcast_drop_waiting($database, $call_broadcast_uuid);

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
                              max_attempts = :max_attempts, hangup_cause = NULL, next_retry_at = NULL, last_attempt_at = NULL,
                              billsec = 0, call_duration = 0, xml_cdr_uuid = NULL, update_date = NOW()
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

    // POWER MODE: the whole list goes to the switch now, spread out by the concurrent limit
    $scheduled_calls = broadcast_place_leads($database, $plan, 'pending', '', $plan['start_seconds']);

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
