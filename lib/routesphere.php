<?php
/**
 * What the API has to know about RouteSphere while it works for a request: may it run the campaigns of a domain, is it
 * there, and a word to it.
 *
 * The row "RouteSphere-first" of a domain says what RouteSphere may do there, see jobs/routesphere-first/README.md. A call
 * asks that row. A campaign does not, so its word, "broadcast", is looked up here.
 *
 * Needs FusionPBX's database and event_socket classes, and lib/input_validation.php.
 */

/** The app id of the row (jobs/routesphere-first/dialplan.php). */
const ROUTESPHERE_ROW = '5f0c1a7e-93d4-4b1c-8a52-6e2d7c40b911';

/** RouteSphere gives a sign of life every 5 seconds: FreeSWITCH's own time, in FreeSWITCH's memory. The test is the row's. */
const ROUTESPHERE_LIVES = 'below(${strepoch()}-${hash(select/routesphere/alive)},15)';

/**
 * For campaigns it also has to reach this API. It asks at least once a minute, also when there is nothing to do, and the
 * time of its last question stands beside its sign of life. Without this, a wrong key or a new certificate would leave
 * every campaign waiting, with RouteSphere well and alive.
 */
const ROUTESPHERE_ASKS = 'below(${strepoch()}-${hash(select/routesphere/campaigns)},150)';

/** The domain's row is on and has this word. */
function routesphere_may($database, $domain_uuid, $word) {
    $rows = $database->select(
        "SELECT dialplan_xml FROM v_dialplans
         WHERE app_uuid = :app AND domain_uuid = :domain_uuid AND CAST(dialplan_enabled AS text) = 'true'",
        array("app" => ROUTESPHERE_ROW, "domain_uuid" => $domain_uuid), "all"
    );
    foreach (is_array($rows) ? $rows : array() as $row) {
        if (preg_match('/,RouteSphere-Does=([a-z ]+)"/', (string) $row['dialplan_xml'], $does)
            && in_array($word, explode(' ', $does[1]), true)) return true;
    }
    return false;
}

/** RouteSphere paces and places the calls of this domain's campaigns now. Otherwise they run as without it. */
function routesphere_runs_campaigns($database, $domain_uuid) {
    return routesphere_may($database, $domain_uuid, 'broadcast')
        && trim((string) event_socket::api('eval ${expr(' . ROUTESPHERE_LIVES . '*' . ROUTESPHERE_ASKS . ')}')) === '1';
}

/** RouteSphere has asked for the campaigns. */
function routesphere_has_asked() {
    event_socket::api('expand hash insert/routesphere/campaigns/${strepoch()}');
}

/** Something has changed for this campaign. Only its id is said, RouteSphere asks for the rest: actions/campaign-calls.php. */
function routesphere_wake($call_broadcast_uuid) {
    if (!rest_is_uuid($call_broadcast_uuid)) return;
    event_socket::command("sendevent CUSTOM\nEvent-Subclass: routesphere::campaign\nCampaign: " . $call_broadcast_uuid);
}
