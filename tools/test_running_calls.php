<?php
/*
 * What our API tells FreeSWITCH when a portal places a call, or moves, ends or asks about a running one: click-to-call.php and active-call-*.php.
 * Needs PHP only: no database, no FreeSWITCH. Commands are collected instead of sent.
 *
 *     php tools/test_running_calls.php
 *
 * Exits 0 when every case passes, 1 otherwise.
 */
error_reporting(E_ALL);
set_error_handler(function ($no, $text, $file, $line) { throw new ErrorException($text, 0, $no, $file, $line); });

/** FreeSWITCH: one call is up, in the context of its domain. */
class event_socket {
    static $up = true;
    static $sent = array();
    static $context = 'shop.example.com';
    static function create() { return new self; }
    function is_connected() { return self::$up; }
    static function api($command) {
        self::$sent[] = $command;
        list($what, $uuid) = explode(' ', $command) + array('', '');
        if ($what === 'uuid_exists') { return $uuid === CALL ? 'true' : 'false'; }
        if ($what === 'uuid_getvar') { return self::$context; }
        if ($what === 'uuid_dump') { return $uuid === CALL ? '{"Call-Direction": "inbound", "Caller-Context": "shop.example.com"}' : '-ERR No such channel!'; }
        return '+OK';
    }
}
class database {
    function select($sql, $parameters = null, $type = 'all') {
        $domains = array(DOMAIN => 'shop.example.com', BROKEN => "shop.example.com'; x");
        return isset($domains[$parameters['domain_uuid'] ?? '']) ? $domains[$parameters['domain_uuid']] : false;
    }
}
const CALL = '00000000-0000-4000-8000-000000000001', GONE = '00000000-0000-4000-8000-000000000002';
const DOMAIN = '00000000-0000-4000-8000-00000000000a', BROKEN = '00000000-0000-4000-8000-00000000000b', NOBODYS = '00000000-0000-4000-8000-00000000000c';

$root = dirname(__DIR__);
require_once "$root/lib/input_validation.php";
require_once "$root/lib/carrier_legs.php";
foreach (array('click-to-call', 'active-call-transfer', 'active-call-hangup', 'active-call-details') as $action) {
    $text = str_replace('__DIR__', var_export("$root/actions", true), file_get_contents("$root/actions/$action.php"));
    eval('?>' . str_replace('function do_action(', 'function ' . strtr($action, '-', '_') . '(', $text));
}

$failed = 0;
/** What the action answers, and what it has sent. */
function check($what, $action, $body, $answers, $sent = null) {
    global $failed;
    event_socket::$sent = array();
    ob_start();    // the files of some actions end with a line break after the last tag
    $answer = $action((object) $body);
    ob_end_clean();
    $good = array_intersect_key($answer, $answers) == $answers && ($sent === null || event_socket::$sent === $sent);
    if (!$good) { $failed++; }
    echo ($good ? 'ok    ' : 'FAIL  ') . $what . "\n" . ($good ? '' : '        ' . json_encode(array($answer, event_socket::$sent), JSON_UNESCAPED_SLASHES) . "\n");
}

// ---- click to call: the extension's phone, wherever it is registered, and then the number in the domain's dialplan
$rings = 'originate {origination_caller_id_number=100,origination_caller_id_name=100,domain_uuid=' . DOMAIN . ',domain_name=shop.example.com,ignore_early_media=true}'
    . 'user/100@shop.example.com 01711111111 XML shop.example.com';
$click = array('agent_extension' => '100', 'destination_number' => '01711111111', 'domain_uuid' => DOMAIN);
check('click to call rings the registered phone, in its own domain', 'click_to_call', $click,
    array('success' => true, 'agent_extension' => '100', 'destination' => '01711111111'), array($rings));
check('a domain that is not there: nobody is called', 'click_to_call', array('domain_uuid' => NOBODYS) + $click, array('code' => 404), array());
check('no domain at all: nobody is called', 'click_to_call', array_diff_key($click, array('domain_uuid' => 1)), array('code' => 404), array());
check('a domain with a name that is none: nobody is called', 'click_to_call', array('domain_uuid' => BROKEN) + $click, array('code' => 500), array());
foreach (array('100 &system(id)', "100\nx", '100}sofia/x', '${x}') as $bad) {
    check('no command in an extension: ' . json_encode($bad), 'click_to_call', array('agent_extension' => $bad) + $click, array(), array());
    check('no command in a number: ' . json_encode($bad), 'click_to_call', array('destination_number' => $bad) + $click, array(), array());
    check('no command in a caller: ' . json_encode($bad), 'click_to_call', array('caller_id_number' => $bad) + $click, array(), array());
}

// ---- a running call is sent to somebody else
$moved = array('call_uuid' => CALL, 'destination' => '101');
check('a call is moved in the context that the portal names', 'active_call_transfer', $moved + array('context' => 'public'), array('success' => true, 'context' => 'public'),
    array('uuid_exists ' . CALL, 'uuid_transfer ' . CALL . ' 101 XML public'));
check('and without one in its own', 'active_call_transfer', $moved, array('success' => true, 'context' => 'shop.example.com'),
    array('uuid_exists ' . CALL, 'uuid_getvar ' . CALL . ' context', 'uuid_transfer ' . CALL . ' 101 XML shop.example.com'));
foreach (array('_undef_', '-ERR No such channel!', '', 'a b') as $strange) {
    event_socket::$context = $strange;
    check('FreeSWITCH does not know it: ' . json_encode($strange), 'active_call_transfer', $moved, array('context' => 'default'));
}
check('a call that is over is not moved', 'active_call_transfer', array('call_uuid' => GONE) + $moved, array('error' => 'Call not found or no longer active'), array('uuid_exists ' . GONE));

// ---- it is ended, or asked about
check('a call is ended', 'active_call_hangup', array('call_uuid' => CALL), array('success' => true), array('uuid_exists ' . CALL, 'uuid_kill ' . CALL . ' NORMAL_CLEARING'));
check('with a reason', 'active_call_hangup', array('call_uuid' => CALL, 'hangup_cause' => 'user_busy'), array('hangup_cause' => 'USER_BUSY'),
    array('uuid_exists ' . CALL, 'uuid_kill ' . CALL . ' USER_BUSY'));
check('a call that is over is not ended', 'active_call_hangup', array('call_uuid' => GONE), array('error' => 'Call not found or no longer active'), array('uuid_exists ' . GONE));
check('what is known about a call', 'active_call_details', array('call_uuid' => CALL), array('uuid' => CALL, 'context' => array('context' => 'shop.example.com', 'dialplan' => null)),
    array('uuid_dump ' . CALL . ' json'));
check('nothing about one that is over', 'active_call_details', array('call_uuid' => GONE), array('error' => 'Call not found or no longer active'), array('uuid_dump ' . GONE . ' json'));

echo $failed ? "$failed FAILED\n" : "all passed\n";
exit($failed ? 1 : 0);
