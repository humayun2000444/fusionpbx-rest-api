<?php

require_once dirname(__DIR__) . '/lib/call_broadcast.php';

$required_params = array("callBroadcastUuid");

function do_action($body) {
    global $domain_uuid;

    $db_domain_uuid = isset($body->domain_uuid) ? $body->domain_uuid :
                     (isset($body->domainUuid) ? $body->domainUuid : $domain_uuid);

    $call_broadcast_uuid = isset($body->callBroadcastUuid) ? $body->callBroadcastUuid :
                          (isset($body->call_broadcast_uuid) ? $body->call_broadcast_uuid : null);

    if (empty($call_broadcast_uuid)) {
        return array("success" => false, "error" => "callBroadcastUuid is required");
    }

    $database = new database;

    // Get current status
    $sql = "SELECT b.*, d.domain_name FROM v_call_broadcasts b JOIN v_domains d ON d.domain_uuid = b.domain_uuid
            WHERE b.call_broadcast_uuid = :call_broadcast_uuid AND b.domain_uuid = :domain_uuid";
    $broadcast = $database->select($sql, array(
        "call_broadcast_uuid" => $call_broadcast_uuid,
        "domain_uuid" => $db_domain_uuid
    ), "row");

    if (empty($broadcast)) {
        return array("success" => false, "error" => "Broadcast not found");
    }

    $current_status = $broadcast['broadcast_status'];
    $predictive = $broadcast['broadcast_pacing_mode'] === 'predictive';
    $switch_error = broadcast_switch_error();
    if ($switch_error !== null) {
        return array("success" => false) + $switch_error;
    }

    // Toggle: running -> paused, paused -> running
    if ($current_status === 'running') {
        $new_status = 'paused';
    } elseif ($current_status === 'paused') {
        $new_status = 'running';

        // If predictive mode, ensure dialer daemon is running
        if ($predictive) {
            if (!routesphere_runs_campaigns($database, $db_domain_uuid)) broadcast_ensure_dialer();
        } else {
            $plan = broadcast_call_plan($database, $broadcast, $db_domain_uuid, $broadcast['domain_name']);
            if (isset($plan['error'])) {
                return array("success" => false) + $plan;
            }
        }
    } else {
        return array(
            "success" => false,
            "error" => "Cannot pause/resume broadcast in '$current_status' state. Must be 'running' or 'paused'."
        );
    }

    $update_sql = "UPDATE v_call_broadcasts SET broadcast_status = :status, update_date = NOW()
                   WHERE call_broadcast_uuid = :uuid AND domain_uuid = :domain_uuid";
    $result = $database->execute($update_sql, array(
        "status" => $new_status,
        "uuid" => $call_broadcast_uuid,
        "domain_uuid" => $db_domain_uuid
    ));

    if ($result === false) {
        return array("success" => false, "error" => "Failed to update broadcast status");
    }

    // A power campaign has its whole list waiting at the switch, where the status alone holds nothing back:
    // Pause takes the waiting calls away, Resume places them again. Retries follow within a minute.
    $calls = 0;
    if ($new_status === 'paused') {
        broadcast_cancel_calls($call_broadcast_uuid);
        broadcast_take_back($database, $call_broadcast_uuid);
        broadcast_cancel_calls($call_broadcast_uuid); // one that was being placed at that very moment
    } elseif (!$predictive) {
        $calls = broadcast_place_leads($database, $plan, 'pending');
    }
    if ($new_status === 'paused' || $predictive) campaign_tell_routesphere($database, $call_broadcast_uuid, $db_domain_uuid);

    return array(
        "success" => true,
        "message" => "Broadcast " . ($new_status === 'paused' ? 'paused' : 'resumed') . " successfully",
        "callBroadcastUuid" => $call_broadcast_uuid,
        "broadcastName" => $broadcast['broadcast_name'],
        "previousStatus" => $current_status,
        "status" => $new_status,
        "scheduledCalls" => $calls
    );
}
