<?php
/**
 * The dialplan row "RouteSphere-first" of one domain. With it every step of a call in that domain asks RouteSphere first, see README.md.
 * With the word "first" there are two rows of that name, and every command is for both.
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
 * like *98 for the voicemail, without those that ask for a PIN), queue (a call center's queue), conference (a conference room without a PIN).
 *
 * "first" is no feature. It says where the row stands: before all others (order 5), and FreeSWITCH goes through them only when RouteSphere leaves the step
 * to FusionPBX. That saves most of the time that a step takes. Without it the row comes after user_exists (order 11), and FreeSWITCH always goes through all.
 * With it the domain has that one too, for the legs that FreeSWITCH has called itself (rsf_wanted says why).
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
const RSF_DESCRIPTION_BEFORE_ALL = 'The same before all other rows: FreeSWITCH goes through them only when RouteSphere leaves the step to FusionPBX. Belongs to the row of the same name at order 11.';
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
const RSF_FEATURES = array('outside', 'extension', 'incoming', 'time', 'ivr', 'group', 'codes', 'queue', 'conference');

/**
 * What each row of the domain says: one list of words for each, in their order.
 *
 * With "first" there are two rows. FreeSWITCH changes the caller for the called party on a leg that it has called itself (the far end of an outside call
 * that is transferred, click to call) or that was joined with another leg later on. It does so once, after its search through the rows and before the
 * first of the steps that it found there, and FusionPBX's rows look at these names during the search. So for such a leg the search must come first. The row
 * before all others leaves it out, and the second row asks for it after the search.
 */
function rsf_wanted($does) {
    $features = array_values(array_diff($does, array(RSF_BEFORE_ALL)));
    return $does === $features ? array($features) : array($does, $features);
}

/**
 * The detail rows, in the GUI's terms: tag, type (field / application), data (expression / data), order, inline. The group is 1, and 0 for an order below 10.
 * The first event is sent while FreeSWITCH still goes through the rows, so it shows the call as the rows after this one find it. A row that
 * stands before all others has none: FreeSWITCH stops at it. When RouteSphere leaves the step to FusionPBX, the call goes through all rows after all,
 * and rs_left tells both rows that it has asked already. A transfer makes a new step with a time of its own, which asks again.
 *
 * FusionPBX's list then runs inside the last step of the first row. For such an inner list FreeSWITCH works with a copy of the caller's data, and it throws away
 * what is changed in it: when somebody picks the call up, the record of that phone would name the wrong caller. An inner list that ends takes the copy
 * away. So the second row puts the smallest one there is at the beginning, and everything after it works with the call's own data. In the first row that step
 * would end the search: for FreeSWITCH an anti-action is a match, too.
 *
 * And FreeSWITCH drops an inner list when the sound of a call goes past it ("SIP Bypass Media" of an extension), so nothing that comes after the ringing would
 * run. The first row leaves these calls to the second one, which comes after the search: there FusionPBX's list is the call's own. rsf_unfit looks at the rows
 * that want the same.
 */
function rsf_details($name, $does) {
    $before_all = in_array(RSF_BEFORE_ALL, $does, true);
    $has_not_asked = array('condition', '${expr(equal(0${rs_left},${profile_created_time}))}', '^0$');
    $nobody_answered = 'rs_silent=${expr(above(${strmicroepoch()}-${rs_since},' . RSF_NOBODY_ANSWERED_MS . '000))}';
    return array_values(array_filter(array(
        $name === RSF_PUBLIC || $before_all ? null : array_merge($has_not_asked, array(5, null)),
        $name === RSF_PUBLIC || $before_all ? null : array('anti-action', 'execute_extension', 'eval inline', 6, null),
        array('condition', '${expr(below(${strepoch()}-${hash(select/' . RSF_HEARTBEAT . ')},' . RSF_HEARTBEAT_SECONDS . '))}', '^1$', 10, null),
        array('condition', '${rs_silent}', '^0?$', 15, null),
        $before_all ? array('condition', '${bypass_media}${bypass_media_after_bridge}${exec_after_bridge_app}', '^$', 16, null) : null,
        $before_all ? array_merge($has_not_asked, array(17, null)) : null,
        // the leg came in, and nobody has joined it with another one (uuid_bridge writes that variable)
        $before_all ? array('condition', '${direction}${original_destination_number}', '^inbound$', 18, null) : null,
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
    $is_open = false;
    foreach ($rows as $i => $row) {
        if ($i === $first_action && $name === RSF_PUBLIC) {
            $x .= "\t\t" . '<action application="export" data="call_direction=inbound" inline="true"/>' . "\n";
        }
        list($tag, $type, $data, , $inline) = $row;
        $type = htmlspecialchars($type);
        $data = htmlspecialchars($data);
        if ($tag === 'condition') {
            $x .= $is_open ? "\t</condition>\n" : '';
            $is_open = isset($rows[$i + 1]) && $rows[$i + 1][0] !== 'condition';
            $x .= "\t<condition field=\"$type\" expression=\"$data\"" . ($is_open ? '>' : '/>') . "\n";
        } else {
            $x .= "\t\t<$tag application=\"$type\" data=\"$data\"" . ($inline === 'true' ? ' inline="true"' : '') . "/>\n";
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

/** the rows of all domains, "public" first, or of this one, each domain's in their order */
function rsf_rows($database, $name = null) {
    $sql = "select * from (select p.dialplan_uuid, p.dialplan_order, p.dialplan_enabled, p.dialplan_xml, coalesce(d.domain_name, '" . RSF_PUBLIC . "') as domain_name "
         . "from v_dialplans p left join v_domains d on d.domain_uuid = p.domain_uuid where p.app_uuid = :a or p.dialplan_name = :n) r";
    $parameters = array('a' => RSF_APP_UUID, 'n' => RSF_NAME);
    if ($name) {
        $sql .= " where domain_name = :d";
        $parameters['d'] = $name;
    }
    return $database->select($sql . " order by domain_name <> '" . RSF_PUBLIC . "', domain_name, dialplan_order", $parameters, 'all') ?: array();
}

/** false = somebody has changed the row, or another version of this job wrote it */
function rsf_is_ours($row) {
    $does = rsf_does($row['dialplan_xml']);
    return intval($row['dialplan_order']) === rsf_order($does) && $row['dialplan_xml'] === rsf_xml($row['domain_name'], $row['dialplan_uuid'], $does);
}

/**
 * The names of the switched-on rows that a domain with "first" must not have, its own and those of all domains. With "first" FusionPBX's list runs inside a step of
 * our row. Such an inner list ends when the sound goes past FreeSWITCH, or when somebody hands the call on to another phone. That makes a difference for a row
 * that sets one of these two values, and for a row that goes on after the conversation. FusionPBX's own rows hang up then.
 */
function rsf_unfit($database, $domain) {
    $rows = $database->select("select app_uuid, dialplan_name, dialplan_xml from v_dialplans where (domain_uuid = :d or domain_uuid is null) "
        . "and dialplan_enabled = 'true' and dialplan_context <> '" . RSF_PUBLIC . "' order by dialplan_order, dialplan_name", array('d' => $domain['domain_uuid']), 'all') ?: array();
    $unfit = array_filter($rows, function ($row) {
        $last_bridge = strrpos($row['dialplan_xml'], 'application="bridge"');
        $goes_on = $last_bridge !== false && strpos($row['dialplan_xml'], '<action ', $last_bridge) !== false && strpos($row['dialplan_xml'], 'hangup_after_bridge=true') === false;
        return $row['app_uuid'] !== RSF_APP_UUID && ($goes_on || preg_match('/bypass_media|exec_after_bridge/', $row['dialplan_xml']));
    });
    return array_values(array_unique(array_column($unfit, 'dialplan_name')));
}

/** the words of the domain's rows together, in the order of the list above */
function rsf_said($rows) {
    $words = array();
    foreach ($rows as $row) { $words = array_merge($words, rsf_does($row['dialplan_xml'])); }
    return array_values(array_intersect(rsf_words(), $words));
}

/** one line for each row */
function rsf_describe($rows) {
    $stand_first = array();
    foreach ($rows as $row) { if (intval($row['dialplan_order']) === RSF_ORDER_BEFORE_ALL) { $stand_first[] = $row['domain_name']; } }
    return implode("\n", array_map(function ($row) use ($stand_first) {
        $does = array_diff(rsf_does($row['dialplan_xml']), array(RSF_BEFORE_ALL));
        $says = $row['domain_name'] === RSF_PUBLIC ? 'incoming numbers of the domains that allow it ask' : 'RouteSphere does: ' . ($does ? implode(', ', $does) : 'nothing');
        $place = intval($row['dialplan_order']) === RSF_ORDER_BEFORE_ALL ? ' (before all others)' : (in_array($row['domain_name'], $stand_first, true) ? ' (legs that FreeSWITCH has called itself)' : '');
        return ($row['dialplan_enabled'] === 'true' ? 'ON ' : 'off') . "  " . $row['domain_name'] . "  " . $row['dialplan_uuid'] . "  order " . $row['dialplan_order'] . $place . "  " . $says
            . (rsf_is_ours($row) ? '' : '  (DIFFERS from what this version writes)');
    }, $rows));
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
            . "values (:d, :u, :du, :tag, :type, :data, :inline, :group, :ord, true, now())",
            array('d' => $domain['domain_uuid'], 'u' => $uuid, 'du' => end($new), 'tag' => $tag, 'type' => $type, 'data' => $data,
                  'inline' => $inline, 'group' => $order < 10 ? 0 : 1, 'ord' => $order));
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
function rsf_create($database, $domain, $does, $enabled) {
    $uuid = uuid();
    if (!rsf_write_details($database, $domain, $uuid, $does)) { return false; }
    $written = $database->execute(
        "insert into v_dialplans (dialplan_uuid, domain_uuid, app_uuid, hostname, dialplan_context, dialplan_name, dialplan_number, "
        . "dialplan_destination, dialplan_continue, dialplan_xml, dialplan_order, dialplan_enabled, dialplan_description, insert_date, update_date) "
        . "values (:u, :d, :a, null, :c, :n, null, null, :g, :x, :o, :e, :desc, now(), now())",
        array('u' => $uuid, 'd' => $domain['domain_uuid'], 'a' => RSF_APP_UUID, 'c' => $domain['domain_name'], 'n' => RSF_NAME, 'g' => rsf_continue($does),
              'x' => rsf_xml($domain['domain_name'], $uuid, $does), 'o' => rsf_order($does), 'e' => $enabled,
              'desc' => $domain['domain_name'] === RSF_PUBLIC ? RSF_PUBLIC_DESCRIPTION : (in_array(RSF_BEFORE_ALL, $does, true) ? RSF_DESCRIPTION_BEFORE_ALL : RSF_DESCRIPTION)));
    if ($written === false) { rsf_delete($database, $uuid); return false; }
    return true;
}

/**
 * Makes the domain's rows say these words, and writes only what differs. It begins with the one after the search: alone that one works for every leg.
 * false = something could not be written. Each row still works then, so the same command can simply run again.
 */
function rsf_bring($database, $domain, $rows, $does, $enabled) {
    $left = array();
    foreach ($rows as $row) { $left[intval($row['dialplan_order'])] = $row; }
    foreach (array_reverse(rsf_wanted($does)) as $words) {
        $row = isset($left[rsf_order($words)]) ? $left[rsf_order($words)] : null;
        unset($left[rsf_order($words)]);
        if (!$row) { if (!rsf_create($database, $domain, $words, $enabled)) { return false; } continue; }
        if (rsf_does($row['dialplan_xml']) !== $words && !rsf_rewrite($database, $domain, $row['dialplan_uuid'], $words)) { return false; }
        rsf_switch($database, $row['dialplan_uuid'], $enabled);
    }
    foreach ($left as $row) { rsf_delete($database, $row['dialplan_uuid']); }
    return true;
}

/** read back: the domain has exactly these rows */
function rsf_has($rows, $does, $enabled) {
    $wanted = rsf_wanted($does);
    if (count($rows) !== count($wanted)) { return false; }
    foreach ($rows as $i => $row) {
        if (rsf_does($row['dialplan_xml']) !== $wanted[$i] || $row['dialplan_enabled'] !== $enabled || !rsf_is_ours($row)) { return false; }
    }
    return true;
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
    echo ($rows ? rsf_describe($rows) : "no domain has the row") . "\n";
    foreach ($rows as $row) {
        $unfit = intval($row['dialplan_order']) === RSF_ORDER_BEFORE_ALL ? rsf_unfit($database, rsf_domain($database, $row['domain_name'])) : array();
        if ($unfit) { echo "NOTE: " . $row['domain_name'] . " has rows that do not fit with the word \"" . RSF_BEFORE_ALL . "\", see README.md: " . implode(', ', $unfit) . "\n"; }
    }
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
if (count(array_unique(array_map('intval', array_column($rows, 'dialplan_order')))) !== count($rows)) {
    rsf_stop("ABORT: the domain has more such rows than this job writes, look at them in Dialplan Manager:\n" . rsf_describe($rows));
}
if ($command === 'plan') {
    echo $rows ? rsf_describe($rows) . "\n" : "absent; \"on\" adds to " . $domain['domain_name'] . " at order " . RSF_ORDER . ":\n\n" . rsf_xml($domain['domain_name'], uuid(), array()) . "\n";
    exit(0);
}
if (!$rows && $command !== 'on') {
    if ($command === 'does') { rsf_stop("the domain does not have the row; \"on\" makes it"); }
    echo "the domain does not have the row\n";
    exit(0);
}
if (($command === 'on' || $command === 'does') && array_filter($rows, function ($row) { return !rsf_is_ours($row); })) {
    rsf_stop("ABORT: the row exists and differs from what this version writes. Look at it in Dialplan Manager, or \"remove\" it and make it again:\n" . rsf_describe($rows));
}

// one that is on makes both go on: whoever has switched off only one of them in Dialplan Manager gets both with "does"
$is_on = in_array('true', array_column($rows, 'dialplan_enabled'), true);
$enabled = $command === 'on' || $command === 'does' && $is_on ? 'true' : 'false';
if ($command === 'on') { $does = rsf_said($rows); }
$unfit = in_array(RSF_BEFORE_ALL, $does, true) ? rsf_unfit($database, $domain) : array();
if ($unfit) {
    rsf_stop("ABORT: nothing changed. These rows do not fit with the word \"" . RSF_BEFORE_ALL . "\", see README.md: " . implode(', ', $unfit) . "\nWithout that word RouteSphere works with them: does "
        . $domain['domain_name'] . " " . implode(' ', array_diff($does, array(RSF_BEFORE_ALL))));
}
$written = true;
if ($command === 'remove') { foreach ($rows as $row) { rsf_delete($database, $row['dialplan_uuid']); } }
elseif ($command === 'off') { foreach ($rows as $row) { rsf_switch($database, $row['dialplan_uuid'], 'false'); } }
else { $written = rsf_bring($database, $domain, $rows, $does, $enabled); }
rsf_flush($database, $domain['domain_name']);
if (!$written) { rsf_stop("ABORT: not every row could be written. Run the same command again:\n" . rsf_describe(rsf_rows($database, $domain['domain_name']))); }

// read it back: a delete or update through a connection pool can be lost without an error
$after = rsf_rows($database, $domain['domain_name']);
$expected = $command === 'remove' ? !$after
          : ($command === 'off' ? count($after) === count($rows) && !in_array('true', array_column($after, 'dialplan_enabled'), true) : rsf_has($after, $does, $enabled));
if (!$expected) { rsf_stop("ABORT: read back, and the change is not there"); }
echo ($after ? rsf_describe($after) : "removed from " . $domain['domain_name']) . "\ndialplan cache of " . $domain['domain_name'] . " cleared\n";
if ($command === 'does' && in_array('incoming', $does, true) && !array_filter(rsf_rows($database, RSF_PUBLIC), function ($row) { return $row['dialplan_enabled'] === 'true'; })) {
    echo "NOTE: calls to incoming numbers do not ask yet. That needs the row in \"" . RSF_PUBLIC . "\", once for the whole server: php " . basename(__FILE__) . " on " . RSF_PUBLIC . "\n";
}

