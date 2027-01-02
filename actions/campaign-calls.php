<?php
/**
 * For RouteSphere: what the campaigns have for it to do, and what became of its calls. lib/campaign_calls.php says how the
 * two share the work. It asks when it hears that a campaign has changed, when the next calls of one are due, when a call
 * has ended, and once a minute in any case. All parts of the question may be left out:
 *
 *   results    [{lead, attempt, callUuid, hangupCause, billsec, abandoned}]   calls that have ended
 *   giveBack   [{lead, attempt, callUuid}]    numbers that it does not call now: not an attempt
 *   canPlace   {campaign: how many}           how many numbers of a campaign it can call right now
 *   agents     [campaign]                     count the free agents of these; the dial ratio moves with it
 *
 * The answer has every campaign that runs and that RouteSphere may run, see campaign_state(). One that is not in it does not
 * run any more. A lost answer harms nobody: results can be sent again, and the numbers in it come back after a minute.
 */

require_once dirname(__DIR__) . '/lib/call_broadcast.php';

$required_params = array();

/** The entries of one list in the question, as far as they name a call. */
function campaign_calls_in($body, $list) {
    return array_filter(isset($body->$list) && is_array($body->$list) ? $body->$list : array(), function ($call) {
        return is_object($call) && isset($call->lead, $call->attempt, $call->callUuid)
            && rest_is_uuid($call->lead) && rest_is_uint($call->attempt) && rest_is_uuid($call->callUuid);
    });
}

function do_action($body) {
    $database = new database;
    $switch_error = broadcast_switch_error();
    if ($switch_error !== null) return $switch_error + array("code" => 503);
    routesphere_has_asked();

    foreach (campaign_calls_in($body, 'results') as $report) {
        campaign_report($database, $report);
        if (isset($report->abandoned) && $report->abandoned === true) campaign_abandoned($database, $report);
    }

    $back = array();
    $not_called = campaign_calls_in($body, 'giveBack');
    campaign_tickets('delete_ifmatch', array_column($not_called, 'callUuid'));
    foreach ($not_called as $call) {
        $uuid = campaign_give_back($database, $call->lead, $call->attempt, $call->callUuid);
        if ($uuid !== null) $back[$uuid] = true;
    }
    foreach (array_keys($back) as $uuid) {
        $row = $database->select("SELECT broadcast_status FROM v_call_broadcasts WHERE call_broadcast_uuid = :uuid", array("uuid" => $uuid), "row");
        if (!empty($row) && !in_array($row['broadcast_status'], array('running', 'paused'), true)) broadcast_drop_waiting($database, $uuid);
    }

    $running = $database->select(
        "SELECT b.*, d.domain_name FROM v_call_broadcasts b JOIN v_domains d ON d.domain_uuid = b.domain_uuid
         WHERE b.broadcast_status = 'running' ORDER BY b.broadcast_last_run, b.call_broadcast_uuid",
        array(), "all"
    );
    if (!is_array($running)) return array("error" => "Could not read the campaigns");

    $can_place = isset($body->canPlace) && is_object($body->canPlace) ? (array) $body->canPlace : array();
    $agents = isset($body->agents) && is_array($body->agents) ? $body->agents : array();
    $runs_here = array();
    $campaigns = array();
    foreach ($running as $b) {
        $domain = $b['domain_uuid'];
        $uuid = $b['call_broadcast_uuid'];
        if (!isset($runs_here[$domain])) $runs_here[$domain] = routesphere_runs_campaigns($database, $domain);
        if (!$runs_here[$domain] || broadcast_close_finished($database, $b, true)) continue;
        $many = isset($can_place[$uuid]) && rest_is_uint($can_place[$uuid]) ? min(500, intval($can_place[$uuid])) : 0;
        $state = campaign_state($database, $b, $many, in_array($uuid, $agents, true));
        if ($state !== null) $campaigns[] = $state;
    }
    return array("success" => true, "campaigns" => $campaigns);
}
