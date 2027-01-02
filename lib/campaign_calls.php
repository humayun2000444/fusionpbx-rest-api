<?php
/**
 * The campaigns that RouteSphere runs: the numbers it is given to call, and how these calls ended.
 *
 * RouteSphere paces and places the calls, and this API stays the only one that writes the tables. So a number goes
 * through the same states as in lib/call_broadcast.php. RouteSphere asks for some, each is marked as being called in the
 * step that gives it away, and its result is written down by the same function.
 *
 * The id of the call is made here, together with the mark, and FreeSWITCH gives the same id to the call's record. That is
 * why call_uuid and xml_cdr_uuid hold it both, from the beginning: two equal ids say "a call of RouteSphere", and only the
 * record with this id settles it. The records of all other calls are found by the number.
 *
 * Nobody may be called twice, whoever is killed at whatever moment. So a ticket goes with the number, in FreeSWITCH's
 * memory, and it can be taken away once. RouteSphere takes it right before it places the call. Whoever wants the number
 * back, Pause, Stop or the clock, has to get the ticket first. No ticket: the call was placed, and the lead waits for its end.
 *
 * Needs lib/call_broadcast.php.
 */

/** A number that RouteSphere has neither called nor given back after so many seconds: it was stopped with the number in its hands. */
const CAMPAIGN_FORGOTTEN = 60;

/**
 * A call that is over for so long, and its record has not come. Then it is looked for by its number, as without
 * RouteSphere: through a loopback pair the leg to the customer has a record of its own, with another id.
 */
const CAMPAIGN_NO_RECORD = 300;

/** RouteSphere runs this campaign, or has called numbers of it before it went away. */
function campaign_is_routespheres($database, $broadcast) {
    if (routesphere_may($database, $broadcast['domain_uuid'], 'broadcast')) return true;
    $row = $database->select(
        "SELECT 1 AS found FROM v_call_broadcast_leads WHERE call_broadcast_uuid = :uuid AND call_uuid = xml_cdr_uuid LIMIT 1",
        array("uuid" => $broadcast['call_broadcast_uuid']), "row"
    );
    return !empty($row);
}

/** Somebody has changed this campaign: RouteSphere looks at it again, where it may run campaigns. */
function campaign_tell_routesphere($database, $call_broadcast_uuid, $domain_uuid) {
    if (routesphere_may($database, $domain_uuid, 'broadcast')) routesphere_wake($call_broadcast_uuid);
}

/**
 * Makes the tickets of these calls ('insert') or takes them away ('delete_ifmatch'), and returns the calls for which it
 * has worked. A ticket can be taken away once. After that nobody else places the call.
 *
 * One command does it for a hundred calls, because a command takes about 40 ms, however short it is.
 */
function campaign_tickets($step, $call_uuids) {
    $done = array();
    foreach (array_chunk($call_uuids, 100) as $some) {
        $said = explode("\n", trim((string) event_socket::api('eval ${hash(' . $step . '/campaign/'
            . implode('/waiting)}${hash(' . $step . '/campaign/', $some) . '/waiting)}')));
        if (count($said) !== count($some)) continue; // FreeSWITCH says one line for each
        foreach ($some as $i => $call_uuid) {
            if (trim($said[$i]) === '+OK') $done[] = $call_uuid;
        }
    }
    return $done;
}

/**
 * The next numbers of a campaign, at most $many, for RouteSphere to call now. The ones whose retry is due come first, then
 * the list in its order. Each is marked as being called, as in broadcast_place_leads(): only while the campaign runs.
 */
function campaign_hand_out($database, $call_broadcast_uuid, $domain_uuid, $many) {
    broadcast_skip_blocked($database, $call_broadcast_uuid, $domain_uuid);
    $leads = $database->select(
        "SELECT call_broadcast_lead_uuid, phone_number, lead_status FROM v_call_broadcast_leads
         WHERE call_broadcast_uuid = :uuid AND (lead_status = 'pending' OR (lead_status = 'retry_pending' AND next_retry_at <= NOW()))
         ORDER BY CASE WHEN lead_status = 'retry_pending' THEN 0 ELSE 1 END, next_retry_at, insert_date, call_broadcast_lead_uuid
         LIMIT " . intval($many),
        array("uuid" => $call_broadcast_uuid), "all"
    );
    $lead_of = array();
    foreach (is_array($leads) ? $leads : array() as $lead) {
        if (!broadcast_refuse_number($database, $lead)) $lead_of[uuid()] = $lead;
    }
    $calls = array();
    $not_taken = array();
    foreach (campaign_tickets('insert', array_keys($lead_of)) as $call_uuid) {
        $lead = $lead_of[$call_uuid];
        $attempt = broadcast_take_lead($database, $lead, $lead['lead_status'], 0, $call_uuid);
        if ($attempt === null) {
            $not_taken[] = $call_uuid;
            continue;
        }
        $calls[] = array("lead" => $lead['call_broadcast_lead_uuid'], "attempt" => $attempt,
                         "number" => $lead['phone_number'], "callUuid" => $call_uuid);
    }
    campaign_tickets('delete_ifmatch', $not_taken);
    return $calls;
}

/** A number that was given away and not called: it waits again, and that was not an attempt. Returns its campaign, or null. */
function campaign_give_back($database, $lead_uuid, $attempt, $call_uuid) {
    $row = $database->select(
        "UPDATE v_call_broadcast_leads SET " . BROADCAST_WAITS_AGAIN . ", call_uuid = NULL, xml_cdr_uuid = NULL
         WHERE call_broadcast_lead_uuid = :lead AND lead_status = 'calling' AND attempts = :attempt AND call_uuid = :call
         RETURNING call_broadcast_uuid",
        array("lead" => $lead_uuid, "attempt" => $attempt, "call" => $call_uuid), "row"
    );
    return empty($row) ? null : $row['call_broadcast_uuid'];
}

/** The numbers of a campaign that RouteSphere has had for $seconds and has not called: nobody calls them now, they wait again. */
function campaign_take_back($database, $call_broadcast_uuid, $seconds = 0) {
    $calls = $database->select(
        "SELECT call_broadcast_lead_uuid, attempts, call_uuid FROM v_call_broadcast_leads
         WHERE call_broadcast_uuid = :uuid AND lead_status = 'calling' AND call_uuid = xml_cdr_uuid
           AND last_attempt_at <= NOW() - make_interval(secs => " . intval($seconds) . ")",
        array("uuid" => $call_broadcast_uuid), "all"
    );
    $calls = is_array($calls) ? array_column($calls, null, 'call_uuid') : array();
    foreach (campaign_tickets('delete_ifmatch', array_keys($calls)) as $call_uuid) {
        campaign_give_back($database, $calls[$call_uuid]['call_broadcast_lead_uuid'], $calls[$call_uuid]['attempts'], $call_uuid);
    }
}

/**
 * The calls whose end RouteSphere has not reported: it was stopped, or its report was lost. What was never placed waits
 * again, the others are settled by their own record. Returns how many have ended.
 */
function campaign_sync($database, $broadcast) {
    campaign_take_back($database, $broadcast['call_broadcast_uuid'], CAMPAIGN_FORGOTTEN);
    $calls = $database->select(
        "SELECT call_broadcast_lead_uuid, attempts, max_attempts, call_uuid, xml_cdr_uuid, hangup_cause, billsec, duration,
                " . BROADCAST_UNANSWERED . " AS unanswered,
                CASE WHEN last_attempt_at < LOCALTIMESTAMP - make_interval(secs => " . BROADCAST_OVERDUE . ") THEN 1 ELSE 0 END AS overdue,
                CASE WHEN last_attempt_at < LOCALTIMESTAMP - make_interval(secs => " . CAMPAIGN_NO_RECORD . ") THEN 1 ELSE 0 END AS late
         FROM (SELECT l.call_broadcast_lead_uuid, l.attempts, l.max_attempts, l.call_uuid, l.last_attempt_at,
                      r.xml_cdr_uuid, r.hangup_cause, r.billsec, r.duration
               FROM v_call_broadcast_leads l LEFT JOIN v_xml_cdr r ON r.xml_cdr_uuid = l.call_uuid
               WHERE l.call_broadcast_uuid = :uuid AND l.lead_status = 'calling' AND l.call_uuid = l.xml_cdr_uuid) AS calls",
        array("uuid" => $broadcast['call_broadcast_uuid']), "all"
    );
    $synced = 0;
    foreach (is_array($calls) ? $calls : array() as $call) {
        if ($call['xml_cdr_uuid'] !== null) {
            if (broadcast_settle($database, $broadcast, $call)) $synced++;
        } elseif (intval($call['late']) && trim((string) event_socket::api("uuid_exists " . $call['call_uuid'])) === 'false') {
            $database->execute(
                "UPDATE v_call_broadcast_leads SET xml_cdr_uuid = NULL
                 WHERE call_broadcast_lead_uuid = :lead AND lead_status = 'calling' AND call_uuid = :call",
                array("lead" => $call['call_broadcast_lead_uuid'], "call" => $call['call_uuid'])
            );
        }
    }
    return $synced;
}

/**
 * How a call ended, as RouteSphere reports it. Returns whether the lead still waited for it: the clock may have found the
 * record first, and a new run of the campaign has other calls.
 */
function campaign_report($database, $report) {
    $call = $database->select(
        "SELECT l.call_broadcast_lead_uuid, l.attempts, l.max_attempts, l.call_uuid, b.call_broadcast_uuid, b.broadcast_status,
                b.broadcast_retry_enabled, b.broadcast_retry_max, b.broadcast_retry_causes, b.broadcast_retry_interval
         FROM v_call_broadcast_leads l JOIN v_call_broadcasts b ON b.call_broadcast_uuid = l.call_broadcast_uuid
         WHERE l.call_broadcast_lead_uuid = :lead AND l.lead_status = 'calling' AND l.attempts = :attempt AND l.call_uuid = :call",
        array("lead" => $report->lead, "attempt" => $report->attempt, "call" => $report->callUuid), "row"
    );
    if (empty($call)) return false;

    $cause = isset($report->hangupCause) && preg_match('/\A[A-Z0-9_]{1,64}\z/', (string) rest_str($report->hangupCause))
        ? $report->hangupCause : 'NORMAL_UNSPECIFIED';
    $talk = isset($report->billsec) && rest_is_uint($report->billsec) ? intval($report->billsec) : 0;
    return broadcast_settle($database, $call, $call + array(
        "hangup_cause" => $cause, "billsec" => $talk, "duration" => $talk, // the switch's own records have the same number in both, too
        "xml_cdr_uuid" => $call['call_uuid'], "unanswered" => broadcast_unanswered($database, $cause), "overdue" => 0
    ));
}

/**
 * Somebody answered, and no agent talked with them. The record of the call does not say so. That is why this is written
 * down after the result, whether RouteSphere has reported it or the clock has found the record first. Each call counts once.
 */
function campaign_abandoned($database, $report) {
    $database->execute(
        "WITH gone AS (
             UPDATE v_call_broadcast_leads SET abandoned = true
             WHERE call_broadcast_lead_uuid = :lead AND lead_status = 'answered' AND attempts = :attempt AND call_uuid = :call AND abandoned IS NOT TRUE
             RETURNING call_broadcast_uuid)
         UPDATE v_call_broadcasts b SET broadcast_total_abandoned = COALESCE(broadcast_total_abandoned, 0) + 1
         FROM gone WHERE b.call_broadcast_uuid = gone.call_broadcast_uuid",
        array("lead" => $report->lead, "attempt" => $report->attempt, "call" => $report->callUuid)
    );
}

/**
 * The dial ratio of a predictive campaign: how many people are called for each free agent. It moves with the share of those
 * who answered and found no agent, one step each time RouteSphere counts the agents, every 5 seconds like the dialer.
 */
function campaign_move_ratio($database, $broadcast) {
    $base = floatval($broadcast['broadcast_dial_ratio'] ?: 1.5);
    $was = floatval($broadcast['broadcast_current_dial_ratio'] ?: $base);
    $abandoned = get_abandon_rate($database, $broadcast['call_broadcast_uuid']);
    $ratio = adjust_dial_ratio($was, $abandoned, floatval($broadcast['broadcast_max_abandon_rate'] ?: 3.0), $base);
    if ($ratio !== $was) {
        $database->execute("UPDATE v_call_broadcasts SET broadcast_current_dial_ratio = :ratio WHERE call_broadcast_uuid = :uuid",
            array("ratio" => $ratio, "uuid" => $broadcast['call_broadcast_uuid']));
    }
    return $ratio;
}

/**
 * What RouteSphere has to know about a running campaign: what all its calls have in common, in values and not as a command,
 * its pace, and how many numbers wait. $many: as many it can call right now, they come along as "calls". $agents: it counts
 * the free agents. null = this campaign cannot be dialled.
 */
function campaign_state($database, $broadcast, $many, $agents) {
    $uuid = $broadcast['call_broadcast_uuid'];
    $plan = broadcast_call_plan($database, $broadcast, $broadcast['domain_uuid'], $broadcast['domain_name']);
    if (isset($plan['error'])) {
        error_log("rest_api: campaign " . $uuid . " cannot be dialled: " . $plan['error']);
        return null;
    }
    $predictive = broadcast_is_predictive($broadcast);
    $calls = $many > 0 ? campaign_hand_out($database, $uuid, $broadcast['domain_uuid'], $many) : array();
    $now = $database->select(
        "SELECT (SELECT COUNT(*) FROM v_call_broadcast_leads l WHERE l.call_broadcast_uuid = b.call_broadcast_uuid
                 AND (l.lead_status = 'pending' OR (l.lead_status = 'retry_pending' AND l.next_retry_at <= NOW()))) AS waiting,
                (SELECT COUNT(*) FROM v_call_broadcast_leads l WHERE l.call_broadcast_uuid = b.call_broadcast_uuid
                 AND l.lead_status = 'calling' AND l.last_attempt_at <= NOW()) AS calling,
                EXTRACT(EPOCH FROM LOCALTIMESTAMP - b.broadcast_last_run) AS since_start,
                EXTRACT(EPOCH FROM LOCALTIMESTAMP - (SELECT MAX(l.last_attempt_at) FROM v_call_broadcast_leads l
                 WHERE l.call_broadcast_uuid = b.call_broadcast_uuid AND l.last_attempt_at <= NOW())) AS since_last_call
         FROM v_call_broadcasts b WHERE b.call_broadcast_uuid = :uuid",
        array("uuid" => $uuid), "row"
    );
    $state = array(
        "callBroadcastUuid" => $uuid,
        "domainUuid" => $plan['domain_uuid'],
        "domainName" => $plan['domain_name'],
        "callerIdName" => $plan['caller_id_name'],
        "callerIdNumbers" => $plan['caller_ids'],
        "accountCode" => $plan['accountcode'],
        "tollAllow" => $plan['toll_allow'],
        "avmd" => $plan['avmd'],
        "destination" => $plan['destination'],
        "recording" => $plan['playback_file'],
        "predictive" => $predictive,
        // the dialer's own limit where the campaign has none
        "concurrent" => $predictive && !intval($plan['concurrent']) ? 20 : intval($plan['concurrent']),
        "spacing" => floatval($plan['spacing']),
        "startDelay" => floatval($plan['start_seconds']),
        "sinceStart" => floatval($now['since_start']),
        "sinceLastCall" => $now['since_last_call'] === null ? null : floatval($now['since_last_call']),
        "waiting" => intval($now['waiting']),
        // ringing, waiting for an agent or talking, whoever placed them; not those that the switch's clock places later
        "calling" => intval($now['calling']),
        "calls" => $calls
    );
    if ($predictive && $agents) {
        $free = get_available_agents($plan['destination'], $plan['domain_name']);
        $state["freeAgents"] = $free['available'];
        $state["dialRatio"] = campaign_move_ratio($database, $broadcast);
    }
    return $state;
}
