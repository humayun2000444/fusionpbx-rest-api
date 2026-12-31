<?php
/**
 * The dialplan row "RouteSphere-first" of one domain (order 11: after user_exists at 10, before all other steps).
 * With it every step of a call in that domain asks RouteSphere first, see README.md.
 *
 *   php dialplan.php show                      the domains that have the row, and RouteSphere's heartbeat
 *   php dialplan.php plan <domain>             what "on" would do; changes nothing
 *   php dialplan.php on <domain>               make the row if it is missing, and switch it on
 *   php dialplan.php off <domain>              switch it off; calls run through FusionPBX alone again, at once
 *   php dialplan.php does <domain> [feature ...]   what RouteSphere may do itself in this domain; without a feature: nothing
 *   php dialplan.php remove <domain>           take it out
 *
 * The features: outside (a phone calls an outside number), extension (somebody calls an extension: its forwards, follow me, the
 * ringing, and what comes after it).
 *
 * Written the way FusionPBX stores a dialplan: one v_dialplans row whose dialplan_xml FreeSWITCH runs, and the
 * v_dialplan_details rows from which the GUI builds that same XML, so saving it in Dialplan Manager changes nothing.
 * The domain's dialplan cache is cleared as the GUI does it. No restart, and calls that are up are not touched.
 *
 * FUSIONPBX_ROOT overrides the FusionPBX directory.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

// run from the repo copy: sync-rest-api.sh does not deploy jobs/ subfolders
$fusionpbx_root = getenv('FUSIONPBX_ROOT');
if (!$fusionpbx_root) {
    $guess = dirname(__DIR__, 4);
    $fusionpbx_root = file_exists($guess . '/resources/require.php') ? $guess : '/var/www/fusionpbx';
}
chdir($fusionpbx_root);
set_include_path($fusionpbx_root);
if (empty($_SERVER['DOCUMENT_ROOT'])) {
    $_SERVER['DOCUMENT_ROOT'] = $fusionpbx_root;
}
require_once $fusionpbx_root . '/resources/require.php';

const RSF_APP_UUID = '5f0c1a7e-93d4-4b1c-8a52-6e2d7c40b911';
const RSF_NAME = 'RouteSphere-first';
const RSF_ORDER = 11;
const RSF_DESCRIPTION = 'Every step of a call asks RouteSphere first and waits up to 2 seconds. Without an answer, or with RouteSphere stopped, FusionPBX goes on alone.';
/** RouteSphere writes FreeSWITCH's time here every 5 seconds (mod_hash). An older one = RouteSphere is not there: do not ask. */
const RSF_HEARTBEAT = 'routesphere/alive';
const RSF_HEARTBEAT_SECONDS = 15;
const RSF_WAIT_MS = 2000;
/** What RouteSphere can do itself. The row's question carries the ones that it may do in this domain. */
const RSF_FEATURES = array('outside', 'extension');

/**
 * The detail rows, in the GUI's terms: tag, type (field / application), data (expression / data), order, inline.
 * The first event is sent while FreeSWITCH still goes through the rows, so it shows the call as the rows after this one find it.
 */
function rsf_details($does) {
    return array(
        array('condition', '${expr(below(${strepoch()}-${hash(select/' . RSF_HEARTBEAT . ')},' . RSF_HEARTBEAT_SECONDS . '))}', '^1$', 10, null),
        array('condition', 'destination_number', '^[0-9*#+]{1,40}$', 20, null),     // no brackets: they would set DP_MATCH on the call
        array('action', 'event', 'Event-Name=CUSTOM,Event-Subclass=routesphere::start', 25, 'true'),
        array('action', 'set', 'rs_ask=${create_uuid()}', 30, null),
        array('action', 'event', 'Event-Name=CUSTOM,Event-Subclass=routesphere::call' . ($does ? ',RouteSphere-Does=' . implode(' ', $does) : ''), 40, null),
        array('action', 'sleep', (string) RSF_WAIT_MS, 50, null),
        array('action', 'unset', 'rs_ask', 60, null),
    );
}

/** the features that a row's text names, in the order of the list above */
function rsf_does($xml) {
    preg_match('/,RouteSphere-Does=([a-z ]+)"/', $xml, $found);
    return array_values(array_intersect(RSF_FEATURES, explode(' ', isset($found[1]) ? $found[1] : '')));
}

/** the XML the GUI's dialplan class builds from those rows: a condition with no action of its own is closed at once */
function rsf_xml($dialplan_uuid, $does) {
    $x = '<extension name="' . RSF_NAME . '" continue="true" uuid="' . $dialplan_uuid . '">' . "\n";
    $rows = rsf_details($does);
    foreach ($rows as $i => $row) {
        list($tag, $type, $data, , $inline) = $row;
        $type = htmlspecialchars($type);
        $data = htmlspecialchars($data);
        if ($tag === 'condition') {
            $has_actions = isset($rows[$i + 1]) && $rows[$i + 1][0] === 'action';
            $x .= "\t<condition field=\"$type\" expression=\"$data\"" . ($has_actions ? '>' : '/>') . "\n";
        } else {
            $x .= "\t\t<action application=\"$type\" data=\"$data\"" . ($inline === 'true' ? ' inline="true"' : '') . "/>\n";
        }
    }
    return $x . "\t</condition>\n</extension>\n";
}

function rsf_domain($database, $name) {
    $row = $database->select("select domain_uuid, domain_name from v_domains where domain_name = :n", array('n' => $name), 'row');
    return $row ?: null;
}

function rsf_rows($database, $domain_uuid = null) {
    $sql = "select p.dialplan_uuid, p.dialplan_order, p.dialplan_enabled, p.dialplan_xml, d.domain_name from v_dialplans p "
         . "join v_domains d on d.domain_uuid = p.domain_uuid where (p.app_uuid = :a or p.dialplan_name = :n)";
    $parameters = array('a' => RSF_APP_UUID, 'n' => RSF_NAME);
    if ($domain_uuid) {
        $sql .= " and p.domain_uuid = :d";
        $parameters['d'] = $domain_uuid;
    }
    return $database->select($sql . " order by d.domain_name", $parameters, 'all') ?: array();
}

/** 'ours', 'older' (the first version of this job wrote it: without the first event), or 'other' (somebody has changed it) */
function rsf_state($row) {
    $uuid = $row['dialplan_uuid'];
    if ($row['dialplan_xml'] === rsf_xml($uuid, rsf_does($row['dialplan_xml']))) { return 'ours'; }
    $first_version = preg_replace('/^.*routesphere::start.*\n/m', '', rsf_xml($uuid, array()));
    return $row['dialplan_xml'] === $first_version ? 'older' : 'other';
}

function rsf_describe($row) {
    $does = rsf_does($row['dialplan_xml']);
    $remarks = array('ours' => '', 'older' => '  (an older version of the row; "on" and "does" renew it)', 'other' => '  (DIFFERS from what this job writes)');
    return ($row['dialplan_enabled'] === 'true' ? 'ON ' : 'off') . "  " . $row['domain_name'] . "  " . $row['dialplan_uuid']
        . "  order " . $row['dialplan_order'] . "  RouteSphere does: " . ($does ? implode(', ', $does) : 'nothing') . $remarks[rsf_state($row)];
}

function rsf_flush($domain_name) {
    $cache = new cache;
    $cache->delete("dialplan:" . $domain_name);
}

/** the rows that the GUI shows; false = they could not be written, and none was left behind */
function rsf_write_details($database, $domain, $uuid, $does) {
    $new = array();
    foreach (rsf_details($does) as $detail) {
        list($tag, $type, $data, $order, $inline) = $detail;
        $new[] = uuid();
        $written = $database->execute(
            "insert into v_dialplan_details (domain_uuid, dialplan_uuid, dialplan_detail_uuid, dialplan_detail_tag, dialplan_detail_type, "
            . "dialplan_detail_data, dialplan_detail_inline, dialplan_detail_group, dialplan_detail_order, dialplan_detail_enabled, insert_date) "
            . "values (:d, :u, :du, :tag, :type, :data, :inline, 0, :ord, true, now())",
            array('d' => $domain['domain_uuid'], 'u' => $uuid, 'du' => end($new), 'tag' => $tag, 'type' => $type, 'data' => $data,
                  'inline' => $inline, 'ord' => $order));
        if ($written === false) { rsf_delete_details($database, $new); return false; }
    }
    return true;
}

function rsf_delete_details($database, $detail_uuids) {
    foreach ($detail_uuids as $detail_uuid) {
        $database->execute("delete from v_dialplan_details where dialplan_detail_uuid = :du", array('du' => $detail_uuid));
    }
}

/** the text that FreeSWITCH runs changes in one step, between the new details and the old ones */
function rsf_rewrite($database, $domain, $uuid, $does) {
    $old = array_column($database->select("select dialplan_detail_uuid from v_dialplan_details where dialplan_uuid = :u", array('u' => $uuid), 'all') ?: array(),
        'dialplan_detail_uuid');
    if (!rsf_write_details($database, $domain, $uuid, $does)) { return false; }
    $database->execute("update v_dialplans set dialplan_xml = :x, update_date = now() where dialplan_uuid = :u",
        array('x' => rsf_xml($uuid, $does), 'u' => $uuid));
    rsf_delete_details($database, $old);
    return true;
}

/** details first, the dialplan row last: FreeSWITCH reads only v_dialplans, so nothing runs until the row is complete */
function rsf_create($database, $domain) {
    $uuid = uuid();
    if (!rsf_write_details($database, $domain, $uuid, array())) { return null; }
    $written = $database->execute(
        "insert into v_dialplans (dialplan_uuid, domain_uuid, app_uuid, hostname, dialplan_context, dialplan_name, dialplan_number, "
        . "dialplan_destination, dialplan_continue, dialplan_xml, dialplan_order, dialplan_enabled, dialplan_description, insert_date, update_date) "
        . "values (:u, :d, :a, null, :c, :n, null, null, 'true', :x, :o, 'true', :desc, now(), now())",
        array('u' => $uuid, 'd' => $domain['domain_uuid'], 'a' => RSF_APP_UUID, 'c' => $domain['domain_name'], 'n' => RSF_NAME,
              'x' => rsf_xml($uuid, array()), 'o' => RSF_ORDER, 'desc' => RSF_DESCRIPTION));
    if ($written === false) { rsf_delete($database, $uuid); return null; }
    return $uuid;
}

/** the row first, so FreeSWITCH stops running it before its details go */
function rsf_delete($database, $uuid) {
    $database->execute("delete from v_dialplans where dialplan_uuid = :u", array('u' => $uuid));
    $database->execute("delete from v_dialplan_details where dialplan_uuid = :u", array('u' => $uuid));
}

function rsf_switch($database, $uuid, $enabled) {
    $database->execute("update v_dialplans set dialplan_enabled = :e, update_date = now() where dialplan_uuid = :u",
        array('e' => $enabled, 'u' => $uuid));
}

function rsf_stop($message) {
    fwrite(STDERR, $message . "\n");
    exit(1);
}

$command = isset($argv[1]) ? $argv[1] : '';
$database = new database;

if ($command === 'show') {
    $rows = rsf_rows($database);
    foreach ($rows as $row) { echo rsf_describe($row) . "\n"; }
    if (!$rows) { echo "no domain has the row\n"; }
    $esl = event_socket::create();
    $beat = $esl ? trim((string) event_socket::api('hash select/' . RSF_HEARTBEAT)) : '';
    echo ctype_digit($beat) ? "heartbeat: " . (time() - intval($beat)) . " s old (calls ask RouteSphere up to " . RSF_HEARTBEAT_SECONDS . " s)\n"
                            : "heartbeat: none, no call asks RouteSphere\n";
    exit(0);
}

$does = $command === 'does' ? array_slice($argv, 3) : array();
if (!in_array($command, array('plan', 'on', 'off', 'does', 'remove'), true) || !isset($argv[2]) || array_diff($does, RSF_FEATURES)) {
    fwrite(STDERR, "usage: php " . basename(__FILE__) . " show | plan <domain> | on <domain> | off <domain> | does <domain> [" . implode('] [', RSF_FEATURES)
        . "] | remove <domain>\n");
    exit(2);
}

$domain = rsf_domain($database, $argv[2]);
if (!$domain) { rsf_stop("FusionPBX has no domain " . $argv[2]); }
$rows = rsf_rows($database, $domain['domain_uuid']);
if (count($rows) > 1) { rsf_stop("ABORT: the domain has more than one such row, look at them in Dialplan Manager:\n" . implode("\n", array_map('rsf_describe', $rows))); }
$row = $rows ? $rows[0] : null;
$state = $row ? rsf_state($row) : 'absent';

if ($command === 'plan') {
    echo $row ? rsf_describe($row) . "\n" : "absent; \"on\" adds to " . $domain['domain_name'] . " at order " . RSF_ORDER . ":\n\n" . rsf_xml(uuid(), array());
    exit(0);
}
if (($command === 'on' || $command === 'does') && $state === 'other') {
    rsf_stop("ABORT: the row exists and differs from what this job writes; look at it in Dialplan Manager or remove it first");
}
if ($command === 'does') {
    if (!$row) { rsf_stop("the domain does not have the row; \"on\" makes it"); }
    if (!rsf_rewrite($database, $domain, $row['dialplan_uuid'], $does)) { rsf_stop("ABORT: the row could not be written; it is as it was"); }
}
if ($command === 'on') {
    if ($state === 'older' && !rsf_rewrite($database, $domain, $row['dialplan_uuid'], array())) { rsf_stop("ABORT: the row could not be renewed; it is as it was"); }
    if ($row) { rsf_switch($database, $row['dialplan_uuid'], 'true'); }
    elseif (!rsf_create($database, $domain)) { rsf_stop("ABORT: the row could not be written; nothing was left behind"); }
}
if ($command === 'off') {
    if (!$row) { echo "the domain does not have the row\n"; exit(0); }
    rsf_switch($database, $row['dialplan_uuid'], 'false');
}
if ($command === 'remove') {
    if (!$row) { echo "the domain does not have the row\n"; exit(0); }
    rsf_delete($database, $row['dialplan_uuid']);
}
rsf_flush($domain['domain_name']);

// read it back: a delete or update through a connection pool can be lost without an error
$after = rsf_rows($database, $domain['domain_uuid']);
$enabled = array('on' => 'true', 'off' => 'false', 'does' => $row ? $row['dialplan_enabled'] : null);
$expected = $command === 'remove' ? count($after) === 0
          : count($after) === 1 && $after[0]['dialplan_enabled'] === $enabled[$command]
            && ($command === 'off' || rsf_state($after[0]) === 'ours') && ($command !== 'does' || !array_diff($does, rsf_does($after[0]['dialplan_xml'])));
if (!$expected) { rsf_stop("ABORT: read back, and the change is not there"); }
echo ($after ? rsf_describe($after[0]) : "removed from " . $domain['domain_name']) . "\ndialplan cache of the domain cleared\n";
