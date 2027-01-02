<?php
/*
 * active-call-conference.php: both sides of a running call go into the conference, and nobody stays there alone.
 * Needs PHP only. FreeSWITCH is imitated: two people talk, and a side whose bridge is over at once does what it was told for that case, or hangs up. The real one does it that fast only now and then.
 *
 *     php tools/test_call_into_conference.php
 *
 * Exits 0 when every case passes, 1 otherwise.
 */
error_reporting(E_ALL);
set_error_handler(function ($no, $text, $file, $line) { throw new ErrorException($text, 0, $no, $file, $line); });

const ASKED = '00000000-0000-4000-8000-000000000001', OTHER = '00000000-0000-4000-8000-000000000002', THIRD = '00000000-0000-4000-8000-000000000003';
const ROOM = 'conf_00000000', DOMAIN = '00000000-0000-4000-8000-00000000000a';

class event_socket {
    /** leg => its variables; who is in the conference; who is on the way there (leg => how many questions it still takes) */
    static $legs, $inside, $on_the_way, $third_answers, $slow, $hangs_up_at, $sent;

    static function begin($talking = true) {
        $common = array('context' => 'shop.example.com', 'effective_caller_id_number' => '09999000001');
        self::$legs = array(ASKED => $common + ($talking ? array('bridge_to' => OTHER) : array()) + array('bridge_uuid' => OTHER));
        if ($talking) { self::$legs[OTHER] = $common + array('bridge_to' => ASKED, 'bridge_uuid' => ASKED); }
        self::$inside = self::$on_the_way = self::$sent = self::$hangs_up_at = array();
        self::$third_answers = true;
        self::$slow = 0;
    }
    static function create() { return new self; }
    function is_connected() { return true; }

    static function api($command) {
        self::$sent[] = $command;
        foreach (self::$hangs_up_at as $when => $leg) { if (strpos($command, $when) === 0) { unset(self::$hangs_up_at[$when]); self::hang_up($leg); } }
        foreach (self::$on_the_way as $leg => $left) { if ($left < 1) { self::enter($leg); } else { self::$on_the_way[$leg]--; } }
        $words = explode(' ', $command, 3) + array('', '', '');
        $leg = $words[1];
        switch ($words[0]) {
            case 'uuid_exists': return isset(self::$legs[$leg]) ? 'true' : 'false';
            case 'uuid_getvar': return !isset(self::$legs[$leg]) ? '-ERR No such channel!' : (self::$legs[$leg][$words[2]] ?? '_undef_');
            case 'uuid_kill': $was = isset(self::$legs[$leg]); self::hang_up($leg); return $was ? '+OK' : '-ERR No such channel!';
            case 'uuid_setvar_multi':
                if (!isset(self::$legs[$leg])) { return '-ERR No such channel!'; }
                foreach (explode(';', $words[2]) as $pair) { list($name, $value) = explode('=', $pair, 2); self::$legs[$leg][$name] = $value; }
                return '+OK';
            case 'uuid_transfer':
                if (!isset(self::$legs[$leg])) { return '-ERR No such channel!'; }
                $both = strpos($words[2], '-both ') === 0;
                $first = $both ? self::$legs[$leg]['bridge_to'] ?? $leg : $leg;
                self::goes($first, $both ? substr($words[2], 6) : $words[2]);
                return isset(self::$legs[$leg]) ? '+OK' : '-ERR';
            case 'conference': return implode("\n", array_map(function ($who) { return "1;sofia/internal/x;$who;x;x;hear|speak;0;0;100"; }, self::$inside)) ?: 'Conference not found';
            case 'originate':
                if (!self::$third_answers) { return '-ERR USER_BUSY'; }
                self::$legs[THIRD] = array();
                self::enter(THIRD);
                return '+OK ' . THIRD;
        }
        throw new Exception("not known here: $command");
    }
    /** One leg leaves its bridge. The one it talked to notices that at once. */
    private static function goes($leg, $where) {
        if ($where !== 'conference:' . ROOM . '@default+flags{mintwo} inline') { throw new Exception("where is that? $where"); }
        $left = self::$legs[$leg]['bridge_to'] ?? '';
        unset(self::$legs[$leg]['bridge_to']);
        self::$on_the_way[$leg] = self::$slow;
        if (isset(self::$legs[$left])) { self::bridge_is_over($left); }
    }
    private static function bridge_is_over($leg) {
        unset(self::$legs[$leg]['bridge_to']);
        $then = self::$legs[$leg]['transfer_after_bridge'] ?? '';
        unset(self::$legs[$leg]['transfer_after_bridge']);
        if (!empty(self::$legs[$leg]['park_after_bridge']) || $then === '') { unset(self::$legs[$leg]); return; }
        if (strpos($then, '^^|') !== 0) { throw new Exception("cannot be separated: $then"); }
        self::goes($leg, implode(' ', explode('|', substr($then, 3))));
    }
    private static function enter($leg) { unset(self::$on_the_way[$leg]); self::$inside[] = $leg; self::$legs[$leg]['conference_name'] = ROOM; }
    private static function hang_up($leg) {
        $left = self::$legs[$leg]['bridge_to'] ?? '';
        unset(self::$legs[$leg], self::$on_the_way[$leg]);
        if (isset(self::$legs[$left])) { self::bridge_is_over($left); }
        $was_inside = in_array($leg, self::$inside, true);
        self::$inside = array_values(array_diff(self::$inside, array($leg)));
        if ($was_inside && count(self::$inside) === 1) { unset(self::$legs[self::$inside[0]]); self::$inside = array(); }   // mintwo
    }
}
class database { function select($sql, $parameters = null, $type = 'all') { return 'shop.example.com'; } }

$root = dirname(__DIR__);
require_once "$root/lib/input_validation.php";
eval('?>' . str_replace(array('__DIR__', 'usleep('), array(var_export("$root/actions", true), 'no_wait('), file_get_contents("$root/actions/active-call-conference.php")));
function no_wait($microseconds) { }

$failed = 0;
/** What the action answers, who is in the conference afterwards, and who is still there at all. */
function check($what, $answers, $inside, $up = null) {
    global $failed;
    ob_start();
    $answer = do_action((object) array('call_uuid' => ASKED, 'destination' => '101', 'domain_uuid' => DOMAIN));
    ob_end_clean();
    for ($i = 0; $i < 9; $i++) { event_socket::api('conference ' . ROOM . ' list'); }
    sort(event_socket::$inside);
    $there = array_keys(event_socket::$legs);
    sort($there);
    $good = array_intersect_key($answer, $answers) == $answers && event_socket::$inside === $inside && $there === ($up ?? $inside);
    if (!$good) { $failed++; }
    echo ($good ? 'ok    ' : 'FAIL  ') . $what . "\n" . ($good ? '' : '        ' . json_encode(array($answer, event_socket::$inside, $there, event_socket::$sent), JSON_UNESCAPED_SLASHES) . "\n");
}
function called() { return (bool) preg_grep('/^originate /', event_socket::$sent); }

event_socket::begin();
check('both go in, and the third one joins them', array('success' => true, 'conference' => ROOM), array(ASKED, OTHER, THIRD));

event_socket::begin();
event_socket::$third_answers = false;
check('the third one is busy: the two go on talking', array('success' => false, 'message' => 'Failed to add third party'), array(ASKED, OTHER));
event_socket::$third_answers = true;
check('and when he is asked again, nobody is moved a second time', array('success' => true, 'transfer_result' => '+OK already in the conference'), array(ASKED, OTHER, THIRD));

event_socket::begin();
event_socket::$slow = 4;
check('a busy server, where it takes its time: nobody is hung up', array('success' => true), array(ASKED, OTHER, THIRD));

event_socket::begin();
event_socket::$legs[ASKED] += array('park_after_bridge' => 'true', 'exec_after_bridge_app' => 'lua');
check('a call that had something else to do after its bridge', array('success' => true), array(ASKED, OTHER, THIRD));

foreach (array('uuid_setvar_multi' => 'before this side knows', 'uuid_transfer' => 'just before the move', 'conference ' . ROOM => 'just after it') as $when => $words) {
    foreach (array(ASKED => 'this side', OTHER => 'the other side') as $leg => $who) {
        event_socket::begin();
        event_socket::$slow = 1;
        event_socket::$hangs_up_at = array($when => $leg);
        check("$who hangs up $words: the call is over for both, and nobody else is called", array('error' => 'Call not found or no longer active'), array());
        if (called()) { $failed++; echo "FAIL  somebody was called\n"; }
    }
}

event_socket::begin(false);
check('a call that talks to nobody at the moment goes in alone', array('success' => true), array(ASKED, THIRD));

echo $failed ? "$failed FAILED\n" : "all passed\n";
exit($failed ? 1 : 0);
