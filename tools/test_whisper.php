<?php
/*
 * Who hears a supervisor that whispers: call-center-eavesdrop.php names a leg, and FreeSWITCH's key 1 speaks to the other side of it.
 * Needs PHP only: no database, no FreeSWITCH. Commands are collected instead of sent.
 *
 *     php tools/test_whisper.php
 *
 * Exits 0 when every case passes, 1 otherwise.
 */
error_reporting(E_ALL);
set_error_handler(function ($no, $text, $file, $line) { throw new ErrorException($text, 0, $no, $file, $line); });

function leg($n) { return "00000000-0000-4000-8000-00000000000$n"; }

/** FreeSWITCH: the legs that are up, each with its variables. */
class event_socket {
    static $legs = array();
    static $sent = array();
    static function create() { return new self; }
    static function api($command) {
        list($what, $uuid, $name) = explode(' ', $command) + array('', '', '');
        if ($what === 'uuid_exists') { return isset(self::$legs[$uuid]) ? 'true' : 'false'; }
        if ($what === 'uuid_getvar') { return !isset(self::$legs[$uuid]) ? '-ERR No such channel!' : (self::$legs[$uuid][$name] ?? '_undef_') . "\n"; }
        if ($what === 'show') { return "uuid,application,application_data\n" . leg(9) . ',uuid_bridge,' . leg(1) . "\n\n1 total.\n"; }
        self::$sent[] = $command;
        return '+OK';
    }
}
class database {
    function select($sql, $parameters = null, $type = 'all') { return array('domain_name' => 'shop.example.com'); }
}

$root = dirname(__DIR__);
require_once "$root/lib/input_validation.php";
eval('?>' . file_get_contents("$root/actions/call-center-eavesdrop.php"));

$failed = 0;
/** $one and $two are the two sides of a call, $named is the leg that the page names. Which one is listened to? */
function check($what, $one, $two, $named, $wanted, $mode = 'whisper') {
    global $failed;
    event_socket::$legs = array(leg(1) => $one + array('bridge_uuid' => leg(2)), leg(2) => $two + array('bridge_uuid' => leg(1)));
    event_socket::$sent = array();
    ob_start();
    $answer = do_action((object) array('uuid' => $named, 'listenExtension' => '112', 'mode' => $mode, 'domain_uuid' => leg(8)));
    ob_end_clean();
    $app = $mode === 'barge' ? 'three_way' : 'eavesdrop';
    $good = ($answer['success'] ?? false) === true && $answer['eavesdropUuid'] === $wanted
        && count(event_socket::$sent) === 1 && substr(event_socket::$sent[0], -strlen("&$app($wanted)")) === "&$app($wanted)";
    if (!$good) { $failed++; }
    echo ($good ? 'ok    ' : 'FAIL  ') . $what . "\n" . ($good ? '' : '        ' . json_encode(array($answer, event_socket::$sent), JSON_UNESCAPED_SLASHES) . "\n");
}

$dialled = array('user_name' => '111');     // a phone that has logged in and dialled
$calls = array('dialed_user' => '111', 'dialed_domain' => 'shop.example.com');      // what FreeSWITCH writes on a leg that calls our phone 111, and on that phone
$called = $calls + array('presence_id' => '111@shop.example.com');                  // the phone
$carrier = array('sip_gateway_name' => 'x');
check('an agent has called somebody, and the page names the agent', $dialled, $carrier, leg(1), leg(2));
check('the same call, and the page names the customer', $dialled, $carrier, leg(2), leg(2));
check('somebody has called an agent, and the page names the agent', $carrier, $called, leg(2), leg(1));
check('the same call, and the page names the customer', $carrier, $called, leg(1), leg(1));
check('a customer has called our phone directly, and the page names the agent', $carrier + $calls, $called, leg(2), leg(1));
check('the same call, and the page names the customer', $carrier + $calls, $called, leg(1), leg(1));
$number = $calls + array('presence_id' => '01700000000@shop.example.com');          // FreeSWITCH gives a call from outside a presence_id of its own on some profiles
check('the same, and the carrier\'s leg has a presence_id, too', $number, $called, leg(2), leg(1));
check('one of our phones has called another one: it stays with the one that was named', $dialled + $calls + array('presence_id' => '112@shop.example.com'), $called, leg(2), leg(2));

// a queue says which side is which, so a colleague who waits in it is the customer
$waits = $dialled + array('cc_side' => 'member');
$agent = $called + array('cc_side' => 'agent');
check('a queue: the page names the one who waited', $waits, $agent, leg(1), leg(1));
check('a queue: the page names the agent', $waits, $agent, leg(2), leg(1));
check('a queue: the page of the queue names a leg that cannot be asked', $waits, $agent, leg(9), leg(1));

check('two phones of ours: it stays with the one that was named', $dialled, $called, leg(1), leg(1));
check('two phones of ours, the other one', $dialled, $called, leg(2), leg(2));
check('two legs of the carrier: it stays with the one that was named', $carrier, $carrier, leg(2), leg(2));
check('nobody is on the other side yet', array('bridge_uuid' => '_undef_') + $dialled, $carrier, leg(1), leg(1));
check('who only listens speaks to nobody', $dialled, $carrier, leg(1), leg(1), 'listen');
check('who joins in speaks to both', $dialled, $carrier, leg(1), leg(1), 'barge');

echo $failed ? "$failed FAILED\n" : "all passed\n";
exit($failed ? 1 : 0);
