<?php
/*
 * FusionPBX keeps a dialplan entry twice: the XML, which runs, and the detail rows, out of which its page makes the XML anew when
 * somebody saves the entry there. Do our actions write the same into both? See lib/dialplan_details.php.
 *
 * Needs PHP with SQLite, which FusionPBX's own installation has. No FusionPBX database, no FreeSWITCH: the tables are in memory.
 *
 *     php tools/test_dialplan_details.php
 *
 * Exits 0 when every case passes, 1 otherwise.
 */
error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(function ($no, $text, $file, $line) {
    if (error_reporting() & $no) { throw new ErrorException($text, 0, $no, $file, $line); }
    return true;
});

// ---- what the actions find at FusionPBX
class database {
    static $pdo;
    function execute($sql, $parameters = null) { return $this->select($sql, $parameters); }
    function select($sql, $parameters = null, $type = 'all') {
        $statement = self::$pdo->prepare($sql);
        $statement->execute($parameters ?: null);
        if ($type === 'row') { return $statement->fetch(PDO::FETCH_ASSOC); }
        return $type === 'column' ? $statement->fetchColumn() : $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
class cache { function delete($key) {} }
class event_socket {
    static function create() { return new self; }
    static function api($command) { return '+OK'; }
}
function uuid() { return sprintf('00000000-0000-4000-8000-%012x', random_int(1, 1 << 40)); }
/** The file with the scripts' folder of this server: it must not be touched here. */
$scripts = sys_get_temp_dir() . '/dialplan-details-test-' . getmypid();
mkdir($scripts, 0700);
register_shutdown_function(function () use ($scripts) {
    array_map('unlink', glob("$scripts/*"));
    rmdir($scripts);
});

database::$pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
database::$pdo->sqliteCreateFunction('NOW', function () { return '2027-01-02'; });
foreach (array(
    'v_dialplans' => 'dialplan_uuid, domain_uuid, app_uuid, dialplan_name, dialplan_number, dialplan_context, dialplan_continue, dialplan_order numeric, dialplan_enabled, '
        . 'dialplan_description, dialplan_xml, insert_date, insert_user, update_date',
    'v_dialplan_details' => 'dialplan_detail_uuid, domain_uuid, dialplan_uuid, dialplan_detail_tag, dialplan_detail_type, dialplan_detail_data, dialplan_detail_break, '
        . 'dialplan_detail_inline, dialplan_detail_group numeric, dialplan_detail_order numeric, dialplan_detail_enabled, insert_date, update_date',
    'v_domains' => 'domain_uuid, domain_name',
    'v_gateways' => 'gateway_uuid, gateway',
    'v_default_settings' => 'default_setting_category, default_setting_subcategory, default_setting_value, default_setting_enabled',
    'pg_class' => 'relname, relkind',    // where PostgreSQL lists its tables
    'v_branch_groups' => 'branch_group_uuid, branch_group_name, insert_user',
    'v_branch_members' => 'branch_member_uuid, branch_group_uuid, domain_uuid, branch_prefix, branch_label, branch_member_enabled') as $table => $columns) {
    database::$pdo->exec("create table $table ($columns)");
}
$db = new database;
$root = dirname(__DIR__);
require_once "$root/lib/input_validation.php";

/** Every action is a do_action(): each gets a name of its own here. */
function load_action($action, $name) {
    global $root, $scripts;
    $text = file_get_contents("$root/actions/$action.php");
    $text = str_replace(array('__DIR__', 'dirname(__FILE__)'), var_export("$root/actions", true), $text);
    $text = str_replace('/usr/share/freeswitch/scripts', $scripts, $text);
    eval('?>' . str_replace('function do_action(', "function $name(", $text));
}

// ---- FusionPBX's way from the detail rows to the XML
function xml_as_the_page_makes_it($dialplan_uuid) {
    global $db;
    $entry = $db->select("select * from v_dialplans where dialplan_uuid = :u", array('u' => $dialplan_uuid), 'row');
    $details = $db->select("select * from v_dialplan_details where dialplan_uuid = :u and dialplan_detail_enabled = 'true' "
        . "order by dialplan_detail_group, case dialplan_detail_tag when 'condition' then 1 when 'action' then 2 else 3 end, dialplan_detail_order", array('u' => $dialplan_uuid));
    $xml = '<extension name="' . htmlspecialchars($entry['dialplan_name']) . '" continue="' . $entry['dialplan_continue'] . '">';
    foreach ($details as $i => $detail) {
        if ($detail['dialplan_detail_tag'] === 'condition') {
            $next = $details[$i + 1] ?? null;
            $has_actions = $next && $next['dialplan_detail_tag'] !== 'condition' && $next['dialplan_detail_group'] === $detail['dialplan_detail_group'];
            $xml .= '<condition field="' . $detail['dialplan_detail_type'] . '" expression="' . $detail['dialplan_detail_data'] . '"'
                . ($detail['dialplan_detail_break'] ? ' break="' . $detail['dialplan_detail_break'] . '"' : '') . ($has_actions ? '>' : '/>');
            continue;
        }
        $xml .= '<' . $detail['dialplan_detail_tag'] . ' application="' . $detail['dialplan_detail_type'] . '" data="' . $detail['dialplan_detail_data'] . '"'
            . ($detail['dialplan_detail_inline'] ? ' inline="' . $detail['dialplan_detail_inline'] . '"' : '') . '/>';
        $next = $details[$i + 1] ?? null;
        if (!$next || $next['dialplan_detail_tag'] === 'condition') { $xml .= '</condition>'; }
    }
    return $xml . '</extension>';
}

/** What an entry does, line by line. Its names do not count. */
function what_it_does($xml) {
    $said = array();
    foreach (simplexml_load_string("<all>$xml</all>")->extension as $extension) {
        $said[] = 'continue=' . ((string) $extension['continue'] === 'true' ? 'true' : 'false');
        foreach ($extension->condition as $condition) {
            $said[] = "if {$condition['field']} {$condition['expression']} break=" . ($condition['break'] ?: 'on-false');
            foreach ($condition->children() as $step) { $said[] = $step->getName() . " {$step['application']} {$step['data']} inline=" . ($step['inline'] ?: 'false'); }
        }
    }
    return $said;
}

$failed = 0;
function check($what, $got, $want) {
    global $failed;
    $good = $got === $want;
    if (!$good) { $failed++; }
    echo ($good ? 'ok    ' : 'FAIL  ') . $what . "\n" . ($good ? '' : '        got  ' . json_encode($got, JSON_UNESCAPED_SLASHES) . "\n        want " . json_encode($want, JSON_UNESCAPED_SLASHES) . "\n");
}

function entries($where, $parameters = array()) {
    global $db;
    return $db->select("select * from v_dialplans where $where order by dialplan_order", $parameters);
}

function check_entry($what, $entry) {
    check("$what: the detail rows say the same as the XML", what_it_does(xml_as_the_page_makes_it($entry['dialplan_uuid'])), what_it_does($entry['dialplan_xml']));
}

$domain_uuid = uuid();
$domain = 'shop.example.com';
$db->execute("insert into v_domains values (:u, :n)", array('u' => $domain_uuid, 'n' => $domain));

// ---- the speed dial
require_once "$root/actions/speed-dial-dialplan.php";
$speed_dial = generate_speed_dial_dialplan($db, $domain_uuid, $domain);
check_entry('speed dial', entries('dialplan_uuid = :u', array('u' => $speed_dial))[0]);
$db->execute("delete from v_dialplan_details");
generate_speed_dial_dialplan($db, $domain_uuid, $domain);
generate_speed_dial_dialplan($db, $domain_uuid, $domain);
check_entry('speed dial, an older row that had none', entries('dialplan_uuid = :u', array('u' => $speed_dial))[0]);

// ---- a queue
load_action('call-center-queue-create', 'queue_create');
foreach (array(
    'a queue' => array('Support', '200', '', '', '', ''),
    'a queue with everything' => array('Sales', '201', 'Sales', '/recordings/shop.example.com/hello.wav', '0', 'transfer:*9196 XML shop.example.com')) as $what => $q) {
    $uuid = uuid();
    create_queue_dialplan($db, $uuid, $domain_uuid, $domain, $q[0], $q[1], uuid(), $q[2], $q[3], $q[4], $q[5]);
    $entry = entries('dialplan_uuid = :u', array('u' => $uuid))[0];
    check_entry($what, $entry);
}
check('a queue with everything: what a caller goes through', array_slice(what_it_does($entry['dialplan_xml']), 1), array(
    'if ${caller_id_name} ^([^#]+#)(.*)$ break=never', 'action set caller_id_name=$2 inline=false', 'if destination_number ^201$ break=on-false',
    'action answer  inline=false', 'action set hangup_after_bridge=true inline=false', 'action set effective_caller_id_name=Sales#${caller_id_name} inline=false',
    'action sleep 1000 inline=false', 'action playback /recordings/shop.example.com/hello.wav inline=false', 'action set cc_exit_keys=0 inline=false',
    'action callcenter 201@shop.example.com inline=false', 'action transfer *9196 XML shop.example.com inline=false', 'action hangup  inline=false'));

// ---- a queue that is changed: its row says what the queue's fields say, and nothing else in it changes
load_action('call-center-queue-update', 'queue_update');
mkdir("$scripts/$domain", 0700);
touch("$scripts/$domain/new hello.wav");
$db->execute("insert into v_default_settings values ('switch', 'recordings', :f, 'true')", array('f' => $scripts));
/** Changes the queue's row, and gives it back. */
function queue_changed($uuid, $extension, $changed) {
    global $db, $domain;
    cc_queue_sync_dialplan($db, $uuid, $extension, $domain, $changed);
    return entries('dialplan_uuid = :u', array('u' => $uuid))[0];
}
$as_it_was = what_it_does($entry['dialplan_xml']);
$with = function ($lines) use ($as_it_was) { $now = $as_it_was; foreach ($lines as $n => $line) { $now[$n] = $line; } return array_values(array_filter($now)); };
$row = queue_changed($uuid, '201', array('queue_description' => 'for the shop'));
check('a queue: what nobody meets in a call leaves the row as it is', what_it_does($row['dialplan_xml']), $as_it_was);
foreach (array(
    'a recording of the domain as the greeting' => array(array('queue_greeting' => 'new hello.wav'), array(7 => 'action sleep 1000 inline=false', 8 => "action playback $scripts/$domain/new hello.wav inline=false")),
    'a phrase as the greeting' => array(array('queue_greeting' => 'phrase:hello'), array(8 => 'action phrase hello inline=false')),
    'no greeting any more' => array(array('queue_greeting' => null), array(7 => '', 8 => '')),
    'no prefix any more' => array(array('queue_cid_prefix' => ''), array(6 => '')),
    'another key' => array(array('queue_cc_exit_keys' => '#'), array(9 => 'action set cc_exit_keys=# inline=false')),
    'no key any more' => array(array('queue_cc_exit_keys' => ''), array(9 => '')),
    'goes on elsewhere' => array(array('queue_timeout_action' => 'transfer:500 XML shop.example.com'), array(11 => 'action transfer 500 XML shop.example.com inline=false')),
    'goes on nowhere' => array(array('queue_timeout_action' => null), array(11 => ''))) as $what => $case) {
    $db->execute('update v_dialplans set dialplan_xml = :x where dialplan_uuid = :u', array('x' => $entry['dialplan_xml'], 'u' => $uuid));
    $row = queue_changed($uuid, '201', $case[0]);
    check("a queue: $what", what_it_does($row['dialplan_xml']), $with($case[1]));
    check_entry("a queue: $what", $row);
}
$db->execute('update v_dialplans set dialplan_xml = :x where dialplan_uuid = :u', array('x' => $entry['dialplan_xml'], 'u' => $uuid));
queue_changed($uuid, '201', array('queue_greeting' => '', 'queue_cid_prefix' => '', 'queue_cc_exit_keys' => '', 'queue_timeout_action' => ''));
$row = queue_changed($uuid, '201', array('queue_greeting' => '/hello.wav', 'queue_cid_prefix' => 'Shop', 'queue_cc_exit_keys' => '0', 'queue_timeout_action' => 'transfer:500 XML shop.example.com'));
check('a queue that had nothing of it gets it all, behind the answer', array_slice(what_it_does($row['dialplan_xml']), 4), array('action answer  inline=false', 'action set hangup_after_bridge=true inline=false',
    'action sleep 1000 inline=false', 'action playback /hello.wav inline=false', 'action set effective_caller_id_name=Shop#${caller_id_name} inline=false', 'action set cc_exit_keys=0 inline=false',
    'action callcenter 201@shop.example.com inline=false', 'action transfer 500 XML shop.example.com inline=false', 'action hangup  inline=false'));
check_entry('a queue that had nothing of it', $row);
$row = queue_changed($uuid, '202', array('queue_name' => 'বিক্রয় & more', 'queue_cid_prefix' => 'বিক্রয়', 'queue_timeout_action' => 'transfer:500 XML shop.example.com'));
check('a queue: a new number and a name in Bangla', array($row['dialplan_number'], $row['dialplan_name'], (string) simplexml_load_string($row['dialplan_xml'])['name'], strpos($row['dialplan_xml'], '&#') === false,
    preg_match_all('/201/', $row['dialplan_xml']), preg_match_all('/"\\^202\\$"|"202@shop\.example\.com"/', $row['dialplan_xml'])), array('202', 'বিক্রয় & more', 'বিক্রয় & more', true, 0, 2));
check_entry('a queue: a new number and a name in Bangla', $row);

// one that FusionPBX's own page has written: more steps, and no detail rows
$uuid = uuid();
$steps = array('answer' => '', 'set' => 'call_center_queue_uuid=c1', 'export' => 'a=1', 'sleep' => '1000', 'playback' => '/old.wav', 'callcenter' => '300@shop.example.com', 'transfer' => '100 XML shop.example.com');
$page = "<extension name=\"Help\" continue=\"\" uuid=\"$uuid\">\n\t<condition field=\"destination_number\" expression=\"^([^#]+#)(.*)\$\" break=\"never\">\n\t\t<action application=\"set\" data=\"caller_id_name=\$2\"/>\n"
    . "\t</condition>\n\t<condition field=\"destination_number\" expression=\"^(callcenter\\+)?300\$\">\n";
foreach ($steps as $does => $what) { $page .= "\t\t<action application=\"$does\" data=\"$what\"/>\n"; }
$page .= "\t</condition>\n</extension>\n";
$db->execute("insert into v_dialplans (dialplan_uuid, domain_uuid, dialplan_name, dialplan_number, dialplan_xml) values (:u, :d, 'Help', '300', :x)", array('u' => $uuid, 'd' => $domain_uuid, 'x' => $page));
$row = queue_changed($uuid, '300', array('queue_description' => 'x'));
check('a queue of the page: nothing changed, not even a space', $row['dialplan_xml'], rtrim($page));
$row = queue_changed($uuid, '301', array('queue_greeting' => '/new.wav', 'queue_cc_exit_keys' => '0', 'queue_timeout_action' => ''));
check('a queue of the page: its own steps stay', what_it_does($row['dialplan_xml']), array('continue=false', 'if destination_number ^([^#]+#)(.*)$ break=never', 'action set caller_id_name=$2 inline=false',
    'if destination_number ^(callcenter\\+)?301$ break=on-false', 'action answer  inline=false', 'action set call_center_queue_uuid=c1 inline=false', 'action export a=1 inline=false',
    'action sleep 1000 inline=false', 'action playback /new.wav inline=false', 'action set cc_exit_keys=0 inline=false', 'action callcenter 301@shop.example.com inline=false'));
check('a queue of the page: it gets no detail rows', $db->select('select count(*) from v_dialplan_details where dialplan_uuid = :u', array('u' => $uuid), 'column'), 0);
// our update action wrote the queue's number into both conditions: every caller became "$2"
$db->execute('update v_dialplans set dialplan_xml = :x where dialplan_uuid = :u', array('x' => str_replace(array('^([^#]+#)(.*)$', '^(callcenter\\+)?300$'), '^300$', $page), 'u' => $uuid));
check('a queue that an earlier version of our API has damaged is right again', $db->select('select count(*) from v_dialplans where dialplan_xml like :x', array('x' => '%"^300$" break="never"%'), 'column'), 1);
$row = queue_changed($uuid, '300', array());
check('... its first condition', what_it_does($row['dialplan_xml'])[1], 'if destination_number ^([^#]+#)(.*)$ break=never');
check('... and its second one', what_it_does($row['dialplan_xml'])[3], 'if destination_number ^300$ break=on-false');
array_map('unlink', glob("$scripts/$domain/*"));
rmdir("$scripts/$domain");

// ---- an outbound route, with the two entries that come with it
$gateway = uuid();
$db->execute("insert into v_gateways values (:u, 'carrier')", array('u' => $gateway));
load_action('outbound-route-create', 'outbound_route_create');
$answer = outbound_route_create((object) array('dialplan_name' => 'mobile', 'gateway_uuid' => $gateway, 'destination_pattern' => '^(01\d{9})$', 'toll_allow_type' => 'domestic',
    'domain_uuid' => $domain_uuid));
check('an outbound route is made', isset($answer['dialplan_uuid']), true);
$with_it = entries("app_uuid = '8c914ec3-9fc0-8ab5-4cda-6c9288bdc9a3'");
check('two more entries come with it', array_column($with_it, 'dialplan_name'), array('toll_allow_refresh', 'call_direction-outbound', 'mobile'));
foreach ($with_it as $entry) { check_entry($entry['dialplan_name'], $entry); }
check('the script it writes is the one of jobs/call-scripts', file_get_contents("$scripts/set_toll_allow.lua"), file_get_contents("$root/jobs/call-scripts/set_toll_allow.lua"));

// ---- a changed route, which somebody has given more on FusionPBX's page. outbound-route-create has the same functions, so this one gets names of its own
eval('?>' . str_replace(array('function generate_dialplan_xml(', 'function update_dialplan_xml('), array('function route_xml(', 'function route_xml_update('),
    file_get_contents("$root/actions/outbound-route-xml-helper.php")));
$uuid = uuid();
$db->execute("insert into v_dialplans (dialplan_uuid, dialplan_name, dialplan_continue) values (:u, 'by hand', 'true')", array('u' => $uuid));
require_once "$root/lib/dialplan_details.php";
dialplan_details_write($db, $domain_uuid, $uuid, array(array('condition', '${user_exists}', 'false', 0, 'never'), array('condition', 'destination_number', '^(\d+)$', 0, 'on-true'),
    array('action', 'set', 'a=1'), array('anti-action', 'set', 'a=2')));
check('a changed route keeps "break" and the steps for "does not fit"', what_it_does(route_xml($uuid, 'by hand', 'true')), what_it_does(xml_as_the_page_makes_it($uuid)));

// ---- branches: one <extension> for each other branch in the XML, and the page can make only one
$group = uuid();
$db->execute("insert into v_branch_groups values (:g, 'all', :d)", array('g' => $group, 'd' => $domain_uuid));
foreach (array('20' => $domain, '21' => 'north.example.com', '22' => 'south.example.com') as $prefix => $name) {
    $member = $name === $domain ? $domain_uuid : uuid();
    if ($name !== $domain) { $db->execute("insert into v_domains values (:u, :n)", array('u' => $member, 'n' => $name)); }
    $db->execute("insert into v_branch_members values (:u, :g, :d, :p, :l, 'true')", array('u' => uuid(), 'g' => $group, 'd' => $member, 'p' => $prefix, 'l' => "Branch $prefix"));
}
load_action('branch-dialplan-generate', 'branch_dialplan_generate');
ob_start();    // it also looks for FreeSWITCH
$answer = branch_dialplan_generate((object) array('branchGroupUuid' => $group, 'domainUuid' => $domain_uuid));
ob_end_clean();
check('each branch gets its entry', $answer['success'] ? count($answer['generated']) : $answer, 3);
/** Without what joins several <extension> to one. */
function steps_of($xml) {
    return array_values(preg_replace('/ break=\S+$/', '', array_filter(what_it_does($xml), function ($line) { return strpos($line, 'continue=') !== 0; })));
}
foreach (entries("app_uuid = 'b0555ec4-e7a4-4000-b0a4-000000000001'") as $entry) {
    $page = xml_as_the_page_makes_it($entry['dialplan_uuid']);
    check("branches of {$entry['dialplan_context']}: the detail rows say the same as the XML", steps_of($page), steps_of($entry['dialplan_xml']));
    check("branches of {$entry['dialplan_context']}: the first that fits is the last that is looked at", preg_match_all('/break="on-true"/', $page), 2);
}

// ---- all others that write an entry: with detail rows, or for an app whose own page of FusionPBX writes none either
$without = array('boss-secretary-dialplan.php',    // several <extension> in one entry that belong together; nobody can save it on the page without breaking it
    'conference-create.php', 'ivr-create.php', 'ivr-update.php', 'ring-group-create.php', 'ringgroup-create.php');
foreach (glob("$root/actions/*.php") as $file) {
    $text = file_get_contents($file);
    if (!preg_match('/insert\s+into\s+v_dialplans\b|\[[\'"]dialplans[\'"]\]/i', $text) || in_array(basename($file), $without, true)) { continue; }
    check(basename($file) . ' writes detail rows too', preg_match('/dialplan_details_write\(|insert\s+into\s+v_dialplan_details\b/i', $text), 1);
    preg_match_all('/insert\s+into\s+v_dialplan_details\s*\(([^)]*)\)/i', $text, $inserts);
    foreach ($inserts[1] as $columns) { check(basename($file) . ' says that they are switched on', strpos($columns, 'dialplan_detail_enabled') !== false, true); }
}

echo $failed ? "$failed FAILED\n" : "all passed\n";
exit($failed ? 1 : 0);
