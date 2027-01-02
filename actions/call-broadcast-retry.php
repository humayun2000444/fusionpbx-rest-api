<?php
/**
 * Call Broadcast Retry
 *
 * Calls the numbers of a campaign again that were not answered: the ones waiting for
 * their retry, without the wait, and the ones whose retries are used up. Works with
 * automatic retry switched off too: somebody asked for it. Numbers Stop left uncalled
 * are not touched, Start does those.
 *
 * Automatic retries are the scheduler's: broadcast_follow_up() in lib/call_broadcast.php.
 */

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

    $sql = "SELECT b.*, d.domain_name FROM v_call_broadcasts b JOIN v_domains d ON d.domain_uuid = b.domain_uuid
            WHERE b.call_broadcast_uuid = :uuid AND b.domain_uuid = :domain_uuid";
    $broadcast = $database->select($sql, array(
        "uuid" => $call_broadcast_uuid,
        "domain_uuid" => $db_domain_uuid
    ), "row");

    if (empty($broadcast)) {
        return array("success" => false, "error" => "Broadcast not found");
    }
    if ($broadcast['broadcast_status'] === 'paused') {
        return array("success" => false, "error" => "This campaign is paused. Resume it first.", "code" => 409);
    }

    $plan = broadcast_call_plan($database, $broadcast, $db_domain_uuid, $broadcast['domain_name']);
    if (isset($plan['error'])) {
        return array("success" => false) + $plan;
    }
    $switch_error = broadcast_switch_error();
    if ($switch_error !== null) {
        return array("success" => false) + $switch_error;
    }

    // Results first, so that nobody is called again who has answered in the meantime
    $predictive = $broadcast['broadcast_pacing_mode'] === 'predictive';
    $synced = $predictive && $broadcast['broadcast_status'] === 'running' ? 0 : broadcast_sync_leads($database, $broadcast);

    // attempts: 'skipped' without one is a number that was never called
    $waiting = $database->select(
        "UPDATE v_call_broadcast_leads
         SET lead_status = 'retry_pending', next_retry_at = NOW(), max_attempts = GREATEST(max_attempts, attempts + 1), update_date = NOW()
         WHERE call_broadcast_uuid = :uuid AND attempts > 0
           AND lead_status IN ('retry_pending', 'no_answer', 'busy', 'failed', 'skipped')
         RETURNING call_broadcast_lead_uuid",
        array("uuid" => $call_broadcast_uuid), "all"
    );
    $count = is_array($waiting) ? count($waiting) : 0;

    if ($count > 0) {
        $database->execute(
            "UPDATE v_call_broadcasts SET broadcast_status = 'running', update_date = NOW() WHERE call_broadcast_uuid = :uuid",
            array("uuid" => $call_broadcast_uuid)
        );
        // The dialer paces a predictive campaign's calls itself; the scheduler starts it when it is not running
        if (!$predictive) {
            $count = broadcast_place_leads($database, $plan, 'retry_pending');
        } else {
            campaign_tell_routesphere($database, $call_broadcast_uuid, $db_domain_uuid);
        }
    }

    return array(
        "success" => true,
        "message" => $count > 0 ? "$count numbers are being called again" : "Nobody to call again",
        "callBroadcastUuid" => $call_broadcast_uuid,
        "synced" => $synced,
        "retried" => $count
    );
}
