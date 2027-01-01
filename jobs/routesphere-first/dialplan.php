<?php
/**
 * The dialplan row "RouteSphere-first" of one domain. With it every step of a call in that domain asks RouteSphere first, see README.md.
 *
 *   php dialplan.php show                      the domains that have the row, and RouteSphere's heartbeat
 *   php dialplan.php plan <domain>             what "on" would do; changes nothing
 *   php dialplan.php on <domain>               make the row if it is missing, and switch it on
 *   php dialplan.php off <domain>              switch it off; calls run through FusionPBX alone again, at once
 *   php dialplan.php does <domain> [first] [feature ...]   what RouteSphere may do itself in this domain; without a feature: nothing
 *   php dialplan.php remove <domain>           take it out
 *
 * The features: outside (a phone calls an outside number), extension (somebody calls an extension: its forwards, follow me, the
 * ringing, and what comes after it), incoming (a call comes to one of the domain's incoming numbers), time (a time condition),
 * ivr (an IVR menu; the number that a key leads to is the next step of the call, and it asks again), group (a ring group), codes (the codes
 * like *98 for the voicemail, without those that ask for a PIN), queue (a call center's queue).
 *
 * "first" is no feature. It says where the row stands: before all others (order 5), and FreeSWITCH goes through them only when RouteSphere leaves the step
 * to FusionPBX. That saves most of the time that a step takes. Without it the row comes after user_exists (order 11), and FreeSWITCH always goes through all.
 *
 * A call to an incoming number runs in the context "public" first, which all domains share. So "incoming" needs the row there too, once for
 * the whole server: "public" in the place of the domain. Only the numbers of domains that allow "incoming" ask; the others do not notice it.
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
/** The word for a row that stands before all others, and its order. */
const RSF_BEFORE_ALL = 'first';
const RSF_ORDER_BEFORE_ALL = 5;
const RSF_DESCRIPTION = 'Every step of a call asks RouteSphere first and waits up to 2 seconds. Without an answer, or with RouteSphere stopped, FusionPBX goes on alone.';
/** The context of the incoming numbers. */
const RSF_PUBLIC = 'public';
const RSF_PUBLIC_DESCRIPTION = 'A call to an incoming number asks RouteSphere first, when RouteSphere may do that in the domain of the number. Without an answer, or with RouteSphere stopped, FusionPBX goes on alone.';
/** RouteSphere writes FreeSWITCH's time here every 5 seconds (mod_hash). An older one = RouteSphere is not there: do not ask. */
const RSF_HEARTBEAT = 'routesphere/alive';
const RSF_HEARTBEAT_SECONDS = 15;
/** And here the incoming numbers that ask, each between two commas. */
const RSF_NUMBERS = 'routesphere/numbers';
const RSF_WAIT_MS = 2000;
/** An answer ends the wait. So a call that has waited longer than this got none, and it does not ask again, whatever it goes through. */
const RSF_NOBODY_ANSWERED_MS = 1900;
/** What RouteSphere can do itself. The row's question carries the ones that it may do in this domain. */
const RSF_FEATURES = array('outside', 'extension', 'incoming', 'time', 'ivr', 'group', 'codes', 'queue');

/**
 * The detail rows, in the GUI's terms: tag, type (field / application), data (expression / data), order, inline.
 * The first event is sent while FreeSWITCH still goes through the rows, so it shows the call as the rows after this one find it. A row that
 * stands before all others has none: FreeSWITCH stops at it. When RouteSphere leaves the step to FusionPBX, the call goes through all rows after all,
 * and rs_left tells this row that it has asked already. A transfer makes a new step with a time of its own, which asks again.
 */
function rsf_details($name, $does) {
    $before_all = in_array(RSF_BEFORE_ALL, $does, true);
    $nobody_answered = 'rs_silent=${expr(above(${strmicroepoch()}-${rs_since},' . RSF_NOBODY_ANSWERED_MS . '000))}';
    return array_values(array_filter(array(
        array('condition', '${expr(below(${strepoch()}-${hash(select/' . RSF_HEARTBEAT . ')},' . RSF_HEARTBEAT_SECONDS . '))}', '^1$', 10, null),
        array('condition', '${rs_silent}', '^0?$', 15, null),
        $before_all ? array('condition', '${expr(equal(0${rs_left},${profile_created_time}))}', '^0$', 17, null) : null,
        // \Q...\E: the + of a number is no sign of the pattern. No brackets in a pattern: they would set DP_MATCH on the call
        array('condition', 'destination_number', '^[0-9*#+]{1,40}$', 20, null),
        $name === RSF_PUBLIC ? array('condition', '${hash(select/' . RSF_NUMBERS . ')}', ',\Q${destination_number}\E,', 22, null) : null,
        $before_all ? null : array('action', 'event', 'Event-Name=CUSTOM,Event-Subclass=routesphere::start', 25, 'true'),
        array('action', 'multiset', '^^~rs_ask=${create_uuid()}~rs_since=${strmicroepoch()}~rs_then=eval', 30, null),
        array('action', 'event', 'Event-Name=CUSTOM,Event-Subclass=routesphere::call' . ($does ? ',RouteSphere-Does=' . implode(' ', $does) : ''), 40, null),
        array('action', 'sleep', (string) RSF_WAIT_MS, 50, null),
        array('action', 'unset', 'rs_ask', 60, null),
        array('action', 'execute_extension', '${rs_then} inline', 65, null),
        array('action', 'multiset', '^^~rs_then=~' . $nobody_answered . ($before_all ? '~rs_left=${profile_created_time}' : ''), 70, null),
        $before_all ? array('action', 'execute_extension', '${destination_number} XML ${context}', 80, null) : null,
    )));
}

/** the words that a row's text has, in the order of the list above */
function rsf_does($xml) {
    preg_match('/,RouteSphere-Does=([a-z ]+)"/', $xml, $found);
    return array_values(array_intersect(rsf_words(), explode(' ', isset($found[1]) ? $found[1] : '')));
}

function rsf_words() { return array_merge(array(RSF_BEFORE_ALL), RSF_FEATURES); }

function rsf_order($does) { return in_array(RSF_BEFORE_ALL, $does, true) ? RSF_ORDER_BEFORE_ALL : RSF_ORDER; }

/** "false" = FreeSWITCH looks at no row after this one */
function rsf_continue($does) { return in_array(RSF_BEFORE_ALL, $does, true) ? 'false' : 'true'; }

/**
 * the XML the GUI's dialplan class builds from those rows: a condition with no action of its own is closed at once, and in the context "public"
 * an action of the class itself comes before all others
 */
function rsf_xml($name, $dialplan_uuid, $does) {
    $x = '<extension name="' . RSF_NAME . '" continue="' . rsf_continue($does) . '" uuid="' . $dialplan_uuid . '">' . "\n";
    $rows = rsf_details($name, $does);
    $first_action = array_search('action', array_column($rows, 0), true);
    foreach ($rows as $i => $row) {
        if ($i === $first_action && $name === RSF_PUBLIC) {
            $x .= "\t\t" . '<action application="export" data="call_direction=inbound" inline="true"/>' . "\n";
        }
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
    return $x . "\t</condition>\n</extension>";
}

/** null = FusionPBX has no such domain. "public" is none: it belongs to all of them */
function rsf_domain($database, $name) {
    if ($name === RSF_PUBLIC) { return array('domain_uuid' => null, 'domain_name' => RSF_PUBLIC); }
    $row = $database->select("select domain_uuid, domain_name from v_domains where domain_name = :n", array('n' => $name), 'row');
    return $row ?: null;
}

/** the rows of all domains, "public" first, or of this one */
function rsf_rows($database, $name = null) {
    $sql = "select * from (select p.dialplan_uuid, p.dialplan_order, p.dialplan_enabled, p.dialplan_xml, coalesce(d.domain_name, '" . RSF_PUBLIC . "') as domain_name "
         . "from v_dialplans p left join v_domains d on d.domain_uuid = p.domain_uuid where p.app_uuid = :a or p.dialplan_name = :n) r";
    $parameters = array('a' => RSF_APP_UUID, 'n' => RSF_NAME);
    if ($name) {
        $sql .= " where domain_name = :d";
        $parameters['d'] = $name;
    }
    return $database->select($sql . " order by domain_name <> '" . RSF_PUBLIC . "', domain_name", $parameters, 'all') ?: array();
}

/** 'ours', 'older' (the version of this job before this one wrote it: it set the values one by one), or 'other' (somebody has changed it) */
function rsf_state($row) {
    $does = rsf_does($row['dialplan_xml']);
    $now = rsf_xml($row['domain_name'], $row['dialplan_uuid'], $does);
    if (intval($row['dialplan_order']) !== rsf_order($does)) { return 'other'; }
    if ($row['dialplan_xml'] === $now) { return 'ours'; }
    $one_by_one = preg_replace_callback('/^(\t\t<action application=")multiset(" data=")\^\^~(.*)"\/>$/m', function ($found) {
        return implode("\n", array_map(function ($value) use ($found) {
            return substr($value, -1) === '=' ? $found[1] . 'unset' . $found[2] . substr($value, 0, -1) . '"/>' : $found[1] . 'set' . $found[2] . $value . '"/>';
        }, explode('~', $found[3])));
    }, $now);
    return $row['dialplan_xml'] === $one_by_one ? 'older' : 'other';
}

function rsf_describe($row) {
    $does = array_diff(rsf_does($row['dialplan_xml']), array(RSF_BEFORE_ALL));
    $says = $row['domain_name'] === RSF_PUBLIC ? 'incoming numbers of the domains that allow it ask' : 'RouteSphere does: ' . ($does ? implode(', ', $does) : 'nothing');
    $remarks = array('ours' => '', 'older' => '  (an older version of the row; "on" and "does" renew it)', 'other' => '  (DIFFERS from what this job writes)');
    return ($row['dialplan_enabled'] === 'true' ? 'ON ' : 'off') . "  " . $row['domain_name'] . "  " . $row['dialplan_uuid']
        . "  order " . $row['dialplan_order'] . (intval($row['dialplan_order']) === RSF_ORDER_BEFORE_ALL ? " (before all others)  " : "  ") . $says . $remarks[rsf_state($row)];
}

/**
 * FusionPBX can keep the texts of the context "public" one by one, each with its number in the name. The star stands for all of them. It does
 * so for files, FusionPBX's usual cache; memcache knows no star, so there everything goes.
 */
function rsf_flush($database, $name) {
    $cache = new cache;
    $method = $database->select("select default_setting_value from v_default_settings where default_setting_category = 'cache' "
        . "and default_setting_subcategory = 'method' and default_setting_enabled::text = 'true'", null, 'column');
    if ($name !== RSF_PUBLIC) { $cache->delete("dialplan:" . $name); }
    elseif ($method === 'memcache') { $cache->flush(); }
    else { $cache->delete("dialplan:" . RSF_PUBLIC . "*"); }
}

/** the rows that the GUI shows; false = they could not be written, and none was left behind */
function rsf_write_details($database, $domain, $uuid, $does) {
    $new = array();
    foreach (rsf_details($domain['domain_name'], $does) as $detail) {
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
    $database->execute("update v_dialplans set dialplan_xml = :x, dialplan_order = :o, dialplan_continue = :c, update_date = now() where dialplan_uuid = :u",
        array('x' => rsf_xml($domain['domain_name'], $uuid, $does), 'o' => rsf_order($does), 'c' => rsf_continue($does), 'u' => $uuid));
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
        . "values (:u, :d, :a, null, :c, :n, null, null, '" . rsf_continue(array()) . "', :x, :o, 'true', :desc, now(), now())",
        array('u' => $uuid, 'd' => $domain['domain_uuid'], 'a' => RSF_APP_UUID, 'c' => $domain['domain_name'], 'n' => RSF_NAME,
              'x' => rsf_xml($domain['domain_name'], $uuid, array()), 'o' => rsf_order(array()),
              'desc' => $domain['domain_name'] === RSF_PUBLIC ? RSF_PUBLIC_DESCRIPTION : RSF_DESCRIPTION));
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
    $numbers = $esl ? trim((string) event_socket::api('hash select/' . RSF_NUMBERS)) : '';
    echo "incoming numbers that ask: " . (ctype_digit($beat) && preg_match('/^,([0-9*#+,]+),$/', $numbers, $found) ? str_replace(',', ', ', $found[1]) : 'none') . "\n";
    exit(0);
}

$does = $command === 'does' ? array_slice($argv, 3) : array();
if (!in_array($command, array('plan', 'on', 'off', 'does', 'remove'), true) || !isset($argv[2]) || array_diff($does, rsf_words())) {
    fwrite(STDERR, "usage: php " . basename(__FILE__) . " show | plan <domain> | on <domain> | off <domain> | does <domain> [" . implode('] [', rsf_words())
        . "] | remove <domain>\n       <domain> can be \"" . RSF_PUBLIC . "\": the incoming numbers of all domains\n");
    exit(2);
}
if ($command === 'does' && $argv[2] === RSF_PUBLIC) { rsf_stop("what RouteSphere may do with an incoming number stands in the row of the number's domain: does <domain> ... incoming"); }

$does = array_values(array_intersect(rsf_words(), $does));
$domain = rsf_domain($database, $argv[2]);
if (!$domain) { rsf_stop("FusionPBX has no domain " . $argv[2]); }
$rows = rsf_rows($database, $domain['domain_name']);
if (count($rows) > 1) { rsf_stop("ABORT: the domain has more than one such row, look at them in Dialplan Manager:\n" . implode("\n", array_map('rsf_describe', $rows))); }
$row = $rows ? $rows[0] : null;
$state = $row ? rsf_state($row) : 'absent';

if ($command === 'plan') {
    echo $row ? rsf_describe($row) . "\n" : "absent; \"on\" adds to " . $domain['domain_name'] . " at order " . RSF_ORDER . ":\n\n" . rsf_xml($domain['domain_name'], uuid(), array()) . "\n";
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
    if ($state === 'older' && !rsf_rewrite($database, $domain, $row['dialplan_uuid'], rsf_does($row['dialplan_xml']))) { rsf_stop("ABORT: the row could not be renewed; it is as it was"); }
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
rsf_flush($database, $domain['domain_name']);

// read it back: a delete or update through a connection pool can be lost without an error
$after = rsf_rows($database, $domain['domain_name']);
$enabled = array('on' => 'true', 'off' => 'false', 'does' => $row ? $row['dialplan_enabled'] : null);
$expected = $command === 'remove' ? count($after) === 0
          : count($after) === 1 && $after[0]['dialplan_enabled'] === $enabled[$command]
            && ($command === 'off' || rsf_state($after[0]) === 'ours') && ($command !== 'does' || $does === rsf_does($after[0]['dialplan_xml']));
if (!$expected) { rsf_stop("ABORT: read back, and the change is not there"); }
echo ($after ? rsf_describe($after[0]) : "removed from " . $domain['domain_name']) . "\ndialplan cache of " . $domain['domain_name'] . " cleared\n";
if ($command === 'does' && in_array('incoming', $does, true) && !array_filter(rsf_rows($database, RSF_PUBLIC), function ($row) { return $row['dialplan_enabled'] === 'true'; })) {
    echo "NOTE: calls to incoming numbers do not ask yet. That needs the row in \"" . RSF_PUBLIC . "\", once for the whole server: php " . basename(__FILE__) . " on " . RSF_PUBLIC . "\n";
}

