<?php

require_once dirname(__DIR__) . '/lib/call_broadcast.php';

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

    // Check if broadcast exists
    $sql = "SELECT broadcast_name FROM v_call_broadcasts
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

    $switch_error = broadcast_switch_error();
    if ($switch_error !== null) {
        return array("success" => false) + $switch_error;
    }

    // The status first: nothing is placed for a campaign that is not running, neither by a start that is still
    // working through a long list, nor by the scheduler's retries, nor by the predictive dialer.
    $database->execute(
        "UPDATE v_call_broadcasts SET broadcast_status = 'stopped', update_date = NOW()
         WHERE call_broadcast_uuid = :call_broadcast_uuid AND domain_uuid = :domain_uuid",
        array("call_broadcast_uuid" => $call_broadcast_uuid, "domain_uuid" => $db_domain_uuid)
    );
    $result = broadcast_cancel_calls($call_broadcast_uuid);
    broadcast_drop_waiting($database, $call_broadcast_uuid);
    broadcast_cancel_calls($call_broadcast_uuid); // one that was being placed at that very moment
    campaign_tell_routesphere($database, $call_broadcast_uuid, $db_domain_uuid);

    return array(
        "success" => true,
        "message" => "Broadcast stopped successfully",
        "callBroadcastUuid" => $call_broadcast_uuid,
        "broadcastName" => $broadcast['broadcast_name'],
        "status" => "stopped",
        "eslResult" => trim((string) $result)
    );
}
