<?php
/*
 * Tests for campaigns: lib/call_broadcast.php and the actions that use it.
 *
 * Needs a server with the FusionPBX database, but changes nothing there and places no
 * call: it works on temporary copies of the tables, in a session that may write to
 * temporary tables only, and commands to the switch are collected instead of sent.
 *
 *     sudo -u postgres php tools/test_call_broadcast.php
 *
 * Exits 0 when every case passes, 1 otherwise. Not within ten minutes of midnight in
 * Dhaka: the schedule cases need "a minute ago" to be today.
 */
error_reporting(E_ALL);
ini_set('error_log', '/dev/null'); // the API's own lines
set_error_handler(function ($no, $text, $file, $line) { throw new ErrorException($text, 0, $no, $file, $line); });

/** The switch: remembers what is waiting, and when its turn is. */
class event_socket {
    static $up = true; static $sent = array(); static $waiting = array(); static $live = array(); static $then = null; static $cancelled = null; static $agents = '';
    /** FreeSWITCH's own memory (mod_hash), and whether RouteSphere lives and has asked for the campaigns. */
    static $hash = array(); static $lives = false; static $asks = false;
    /** How many questions it was asked, and whether its answers about the tickets are cut off. */
    static $asked = 0; static $cut = false;
    static function create() { return new self; }
    function is_connected() { return self::$up; }
    static function command($cmd) {
        self::$sent[] = $cmd;
        if (preg_match('/^bgapi sched_api \+(\S+) (\S+) bgapi originate \{\^\^:(.*)\}loopback\/(\d+)\/(\S+) (.+)$/', $cmd, $m)) {
            self::$waiting[] = array("delay" => (float) $m[1], "group" => $m[2], "vars" => $m[3], "phone" => $m[4], "domain" => $m[5], "target" => $m[6]);
        }
        if (preg_match('/^sendevent CUSTOM\nEvent-Subclass: routesphere::campaign\nCampaign: ([0-9a-f-]{36})$/', $cmd, $m)) self::$sent[count(self::$sent) - 1] = "wake $m[1]";
        if (self::$then) { $f = self::$then; self::$then = null; $f(); } // what somebody does while a list is being placed
        return '+OK';
    }
    static function api($cmd) {
        self::$asked++;
        if (strpos($cmd, 'eval ${hash(insert/') === 0 || strpos($cmd, 'eval ${hash(delete_ifmatch/') === 0) {
            $said = '';
            foreach (explode('${hash(', substr($cmd, strlen('eval ${hash('))) as $one) { $said .= self::api('hash ' . substr($one, 0, -2)); self::$asked--; }
            if (self::$then) { $f = self::$then; self::$then = null; $f(); } // what somebody does between the tickets and the marks
            return self::$cut ? substr($said, 0, 4) : $said;
        }
        if (strpos($cmd, 'uuid_exists ') === 0) return in_array(substr($cmd, 12), self::$live, true) ? 'true' : 'false';
        if ($cmd === 'callcenter_config queue list agents 3000@shop.example.com') return self::$agents;
        if ($cmd === 'eval ${expr(below(${strepoch()}-${hash(select/routesphere/alive)},15)*below(${strepoch()}-${hash(select/routesphere/campaigns)},150))}') return self::$lives && self::$asks ? '1' : '';
        if ($cmd === 'expand hash insert/routesphere/campaigns/${strepoch()}') { self::$asks = true; return "+OK\n"; }
        if (preg_match('/^hash (insert|delete_ifmatch)\/campaign\/([0-9a-f-]{36})\/(\w+)$/', $cmd, $m)) {
            if ($m[1] === 'insert') { self::$hash[$m[2]] = $m[3]; return "+OK\n"; }
            if (!isset(self::$hash[$m[2]])) return "-ERR Not found\n";
            unset(self::$hash[$m[2]]); return "+OK\n";
        }
        if (strpos($cmd, 'sched_del ') !== 0) throw new Exception("unknown command: $cmd");
        if (strpos($cmd, 'sched_del ') === 0) {
            $group = substr($cmd, 10);
            self::$waiting = array_values(array_filter(self::$waiting, function ($w) use ($group) { return $w['group'] !== $group; }));
            if (self::$cancelled) { $f = self::$cancelled; self::$cancelled = null; $f(); } // what somebody does in that moment
        }
        return '+OK';
    }
    static function reset() { self::$sent = self::$waiting = self::$live = self::$hash = array(); self::$up = true; }
    /** What was said to RouteSphere since the last look. */
    static function woken() { $w = array_values(array_filter(self::$sent, function ($c) { return strpos($c, 'wake ') === 0; })); self::$sent = array(); return $w; }
    static function phones() { return array_column(self::$waiting, 'phone'); }
}
/** FusionPBX's class, as far as the campaigns use it: false on an error, which here also fails the run. */
class database {
    static $pdo; static $errors = array();
    function select($sql, $p = '', $type = 'all') {
        try {
            $s = self::$pdo->prepare($sql);
            is_array($p) ? $s->execute($p) : $s->execute();
            return $type === 'row' ? $s->fetch(PDO::FETCH_ASSOC) : ($type === 'column' ? $s->fetchColumn() : $s->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException $e) { self::$errors[] = $e->getMessage() . "\n" . $sql; return false; }
    }
    function execute($sql, $p = null, $type = 'all') { return $this->select($sql, $p, $type); }
}
class settings { static $dir; function __construct($a) {} function get($c, $s, $d) { return self::$dir; } }
function uuid() { $h = bin2hex(random_bytes(16)); return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-4' . substr($h, 13, 3) . '-8' . substr($h, 17, 3) . '-' . substr($h, 20); }

/** Starting the real one would dial. */
function broadcast_ensure_dialer() { event_socket::$sent[] = 'dialer'; return true; }

$root = dirname(__DIR__);
require_once "$root/lib/input_validation.php";
require_once "$root/lib/call_broadcast.php";
// Every action is a do_action(): each gets a name of its own here
foreach (array('start', 'stop', 'pause', 'retry', 'report', 'lead-status', 'list', 'clone', 'details', 'delete') as $a) {
    eval('?>' . str_replace('function do_action(', 'function act_' . strtr($a, '-', '_') . '(', file_get_contents("$root/actions/call-broadcast-$a.php")));
}
eval('?>' . str_replace('function do_action(', 'function act_campaign_calls(', file_get_contents("$root/actions/campaign-calls.php")));
$dialer = file_get_contents("$root/actions/call-broadcast-dialer.php");
foreach (array('sync_cdr_for_predictive', 'originate_call') as $f) { preg_match('/^function ' . $f . '\(.*?^\}/ms', $dialer, $m); eval($m[0]); }
function dialer_log($m) {}

database::$pdo = new PDO(isset($argv[1]) ? $argv[1] : 'pgsql:dbname=fusionpbx', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
foreach (array('v_call_broadcasts', 'v_call_broadcast_leads', 'v_xml_cdr', 'v_domains', 'v_default_settings', 'v_call_block', 'v_dialplans') as $table) {
    database::$pdo->exec("CREATE TEMP TABLE $table (LIKE public.$table INCLUDING DEFAULTS)");
}
database::$pdo->exec("SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY");
try { database::$pdo->exec("DELETE FROM public.v_call_broadcasts WHERE false"); echo "FAIL  the real tables can be written to, stopping\n"; exit(1); } catch (PDOException $e) {}
settings::$dir = sys_get_temp_dir() . '/cb-test-' . getmypid();
mkdir(settings::$dir . '/shop.example.com', 0700, true);
touch(settings::$dir . '/shop.example.com/eid offer.wav');
register_shutdown_function(function () { @unlink(settings::$dir . '/shop.example.com/eid offer.wav'); @rmdir(settings::$dir . '/shop.example.com'); @rmdir(settings::$dir); });

$db = new database; $D = uuid(); $bad = 0; $ran = 0;
function q($sql, $p = array(), $type = 'all') { global $db; return $db->select($sql, $p, $type); }
function is($what, $got, $want) {
    global $bad, $ran; $ran++;
    if ($got === $want) return;
    $bad++; echo "FAIL  $what: got " . json_encode($got) . ", expected " . json_encode($want) . "\n";
}
/** A campaign with these numbers, alone; $set overrides columns. */
function campaign($numbers, $set = array()) {
    event_socket::reset();
    q("DELETE FROM v_xml_cdr"); q("DELETE FROM v_call_broadcast_leads"); q("DELETE FROM v_call_broadcasts");
    return another($numbers, $set);
}
/** One more. */
function another($numbers, $set = array()) {
    global $D;
    $row = $set + array("call_broadcast_uuid" => uuid(), "domain_uuid" => $D, "broadcast_name" => "Test", "broadcast_phone_numbers" => implode("\n", $numbers),
        "broadcast_destination_type" => "ivr", "broadcast_destination_data" => "7801", "broadcast_concurrent_limit" => 2, "broadcast_timeout" => 30, "broadcast_start_time" => 3,
        "broadcast_caller_id_number" => "09600000001", "broadcast_avmd" => "false", "broadcast_status" => "idle", "broadcast_pacing_mode" => "power",
        "broadcast_retry_enabled" => "true", "broadcast_retry_max" => 1, "broadcast_retry_interval" => 300, "broadcast_retry_causes" => "NO_ANSWER,USER_BUSY");
    q("INSERT INTO v_call_broadcasts (" . implode(",", array_keys($row)) . ", insert_date) VALUES (:" . implode(",:", array_keys($row)) . ", NOW() - INTERVAL '1 day')", $row);
    return $row["call_broadcast_uuid"];
}
function body($u) { global $D; return (object) array("callBroadcastUuid" => $u, "domainUuid" => $D, "domain_uuid" => $D); }
/** Let time go by. */
function pass($seconds) {
    foreach (array('last_attempt_at', 'next_retry_at', 'update_date') as $c) q("UPDATE v_call_broadcast_leads SET $c = $c - make_interval(secs => $seconds)");
    foreach (array('broadcast_last_run', 'update_date') as $c) q("UPDATE v_call_broadcasts SET $c = $c - make_interval(secs => $seconds)");
    q("UPDATE v_xml_cdr SET start_stamp = start_stamp - make_interval(secs => $seconds), end_stamp = end_stamp - make_interval(secs => $seconds)");
    foreach (event_socket::$waiting as $k => $w) event_socket::$waiting[$k]['delay'] -= $seconds;
    event_socket::$waiting = array_values(array_filter(event_socket::$waiting, function ($w) { return $w['delay'] > 0; }));
}
/** A call record: $ago seconds old, to this number (or from it, when inbound or the leg to the queue). */
function record($phone, $ago, $talk, $cause = 'NORMAL_CLEARING', $direction = 'outbound') {
    global $D; $out = $direction === 'outbound';
    q("INSERT INTO v_xml_cdr (xml_cdr_uuid, domain_uuid, direction, caller_id_number, destination_number, start_stamp, end_stamp, billsec, duration, hangup_cause)
       VALUES (:u, :d, :dir, :c, :n, NOW() - make_interval(secs => $ago), NOW() - make_interval(secs => $ago - $talk - 5), :b, :t, :h)",
      array("u" => uuid(), "d" => $D, "dir" => $direction, "c" => $out ? '09600000001' : $phone, "n" => $out ? $phone : '7801', "b" => $talk, "t" => $talk + 5, "h" => $cause));
}
function leads() {
    $r = array();
    foreach (q("SELECT phone_number, lead_status, attempts, billsec, hangup_cause FROM v_call_broadcast_leads ORDER BY phone_number") as $l) $r[$l['phone_number']] = $l['lead_status'] . '/' . $l['attempts'] . ($l['billsec'] ? '/' . $l['billsec'] . 's' : '') . ($l['hangup_cause'] ? '/' . $l['hangup_cause'] : '');
    return $r;
}
function status() { return q("SELECT broadcast_status FROM v_call_broadcasts", array(), 'row')['broadcast_status']; }
$lines = array(); $log = function ($m) use (&$lines) { $lines[] = $m; };
function minute() { global $db, $log; broadcast_follow_up($db, $log); }

$a = '01700000001'; $b = '01700000002'; $c = '01700000003'; $e = '01700000004'; $f = '01700000005';

// The same answers whatever clock the database keeps: one server runs on UTC, another on Dhaka time
foreach (array('Etc/UTC', 'Asia/Dhaka') as $zone) {
database::$pdo->exec("SET TIME ZONE '$zone'");
q("DELETE FROM v_domains"); q("INSERT INTO v_domains (domain_uuid, domain_name) VALUES (:d, 'shop.example.com')", array("d" => $D));

// ---- the command
$u = campaign(array($a)); act_start(body($u)); $first = event_socket::$waiting[0];
is("$zone: a call without toll_allow of its own carries the default", strpos($first['vars'], ":toll_allow='domestic'") !== false, true);
is("$zone: it waits under the campaign's id", $first['group'], $u);
is("$zone: where the answered call goes", $first['target'], '7801 XML shop.example.com');
$u = campaign(array($a), array("broadcast_destination_data" => "7801  XML  shop.example.com")); act_start(body($u));
is("$zone: a destination with more blanks is the same one", event_socket::$waiting[0]['target'], '7801 XML shop.example.com');
$u = campaign(array($a), array("broadcast_destination_type" => "playback", "broadcast_destination_data" => "eid offer.wav", "broadcast_toll_allow" => "local")); act_start(body($u)); $first = event_socket::$waiting[0];
is("$zone: a recording as destination", $first['target'], '&playback(${broadcast_audio_file})');
$silent = array("broadcast_avmd" => "true"); $first_silence = "'m:^:wait_for_silence:200 25 3 4000^";
$u = campaign(array($a), $silent); act_start(body($u));
is("$zone: first silence, then the destination: both are steps of the call", array(event_socket::$waiting[0]['target'], strpos(event_socket::$waiting[0]['vars'], 'wait_for_silence')),
    array($first_silence . "transfer:7801 XML shop.example.com' inline", false));
$u = campaign(array($a), $silent + array("broadcast_destination_type" => "playback", "broadcast_destination_data" => "eid offer.wav")); act_start(body($u));
is("$zone: first silence, then the recording", event_socket::$waiting[0]['target'], $first_silence . 'playback:${broadcast_audio_file}\' inline');
is("$zone: a destination with its context does not get a second one", broadcast_target(false, '7801 XML shop.example.com', 'shop.example.com', false), '7801 XML shop.example.com');
is("$zone: the campaign's own toll_allow", strpos($first['vars'], ":toll_allow='local'") !== false, true);
$u = campaign(array($a), array("broadcast_destination_type" => "playback", "broadcast_destination_data" => "gone.wav"));
is("$zone: a missing recording does not start", array(act_start(body($u))['success'], status(), count(event_socket::$waiting)), array(false, 'idle', 0));
$u = campaign(array($a), array("broadcast_caller_id_name" => "x':execute_on_answer='system"));
is("$zone: a value that could inject does not start", array(act_start(body($u))['success'], count(event_socket::$waiting)), array(false, 0));
$u = campaign(array($a)); event_socket::$up = false;
is("$zone: no switch, no start", array(act_start(body($u))['success'], status()), array(false, 'idle'));

// ---- start: groups of two, half a minute apart; a number twice on the list is called once
$u = campaign(array($a, $b, $c, $a, $e, '12')); $r = act_start(body($u));
is("$zone: calls placed", array($r['success'], $r['scheduledCalls'], array_column(event_socket::$waiting, 'delay')), array(true, 4, array(3.0, 3.0, 33.0, 33.0)));
is("$zone: a number too short is refused", leads()['12'], 'failed/0/INVALID_NUMBER_FORMAT');
$s = act_lead_status(body($u))['summary'];
is("$zone: before its turn a number is waiting, not up", array($s['pending'], $s['calling'], $s['failed']), array(4, 0, 1));
pass(10); $s = act_report(body($u))['report'];
is("$zone: the first two are up", array($s['liveStatus']['activeCallsCount'], $s['liveStatus']['remainingLeads'], $s['callStats']['totalDialed']), array(2, 2, 2));
pass(30); $s = act_report(body($u))['report'];
is("$zone: then all four", array($s['liveStatus']['activeCallsCount'], $s['liveStatus']['remainingLeads']), array(4, 0));

// ---- results come from this call only
$u = campaign(array($a, $b)); record($a, 16000, 29); record($b, 16000, 11);
act_start(body($u)); pass(60); minute();
is("$zone: a call from this morning settles nothing", leads(), array($a => 'calling/1', $b => 'calling/1'));
record($a, 55, 113); record($a, 55, 113, 'NORMAL_CLEARING', 'local'); record($b, 55, 105); minute();
is("$zone: the real talk time", leads(), array($a => 'answered/1/113s/NORMAL_CLEARING', $b => 'answered/1/105s/NORMAL_CLEARING'));
$s = act_report(body($u))['report']['callStats'];
is("$zone: report", array($s['totalDialed'], $s['totalAnswered'], $s['answerRate'], $s['totalTalkSeconds'], (int) $s['avgTalkSeconds'], $s['maxTalkSeconds']), array(2, 2, 100.0, 218, 109, 113));
is("$zone: not finished within two minutes", status(), 'running');
$was = q("SELECT update_date FROM v_call_broadcasts", array(), 'row'); pass(0); pass(90); $was = q("SELECT update_date FROM v_call_broadcasts", array(), 'row'); minute();
is("$zone: then finished", status(), 'completed');
is("$zone: finishing is not editing", q("SELECT update_date FROM v_call_broadcasts", array(), 'row'), $was);
$l = act_list(body($u))['broadcasts'][0];
is("$zone: the list counts the answered", (int) $l['broadcast_total_answered'], 2);
$t = act_lead_status(body($u))['leads'][0]['last_attempt_at'];
is("$zone: times say which clock", substr($t, -3), $zone === 'Etc/UTC' ? '+00' : '+06');
is("$zone: and are right", abs(strtotime($t) - (time() - 147)) <= 3, true);

$u = campaign(array($a, $b, $c, $e)); act_start(body($u)); pass(100);
record($a, 90, 300, 'NORMAL_CLEARING', 'inbound'); record($b, 96, 0, 'NO_ANSWER'); record($c, 66, 0, 'USER_BUSY'); record($e, 66, 0, 'UNALLOCATED_NUMBER'); minute();
is("$zone: the customer's own call is not ours; unanswered and busy wait for a retry; a dead number fails", leads(),
   array($a => 'calling/1', $b => 'retry_pending/1/NO_ANSWER', $c => 'retry_pending/1/USER_BUSY', $e => 'failed/1/UNALLOCATED_NUMBER'));

// ---- retries
minute(); is("$zone: not before their time", event_socket::phones(), array());
event_socket::$waiting = array(); pass(300); record($a, 380, 40); minute();
$again = event_socket::$waiting;
is("$zone: called again when it is", array(event_socket::phones(), leads()[$b]), array(array($b, $c), 'calling/2/NO_ANSWER'));
is("$zone: with toll_allow, under the campaign's id", array(strpos($again[0]['vars'], ":toll_allow='domestic'") !== false, $again[0]['group'], $again[0]['target']), array(true, $u, '7801 XML shop.example.com'));
minute(); is("$zone: once", count(event_socket::$waiting), 2);
is("$zone: the campaign waits for them", status(), 'running');
pass(20); minute();
is("$zone: the first attempt's record does not settle the second", leads()[$b], 'calling/2/NO_ANSWER');
record($b, 15, 50); record($c, 15, 0, 'USER_BUSY'); minute();
is("$zone: retry answered; no retry left", array(leads()[$b], leads()[$c]), array('answered/2/50s/NORMAL_CLEARING', 'busy/2/USER_BUSY'));
is("$zone: finished after the retries", status(), 'completed');
$s = act_report(body($u))['report'];
is("$zone: the unanswered count in the answer rate", array($s['callStats']['totalDialed'], $s['callStats']['totalAnswered'], $s['callStats']['answerRate']), array(4, 2, 50.0));
is("$zone: the retried", array($s['retryStats']['retriedLeads'], $s['retryStats']['totalAttempts']), array(2, 6));

// how some carriers end a call that rang and was not picked up; $e's phone is off
$rang = function ($set = array()) use ($a, $b, $e) {
    $u = campaign(array($a, $b, $e), $set); act_start(body($u)); pass(40); event_socket::$waiting = array();
    record($a, 37, 0, 'NORMAL_UNSPECIFIED'); record($b, 37, 0); record($e, 7, 0, 'SUBSCRIBER_ABSENT'); minute(); return leads();
};
is("$zone: rang without an answer: called again, whatever the carrier calls it", $rang(), array($a => 'retry_pending/1/NORMAL_UNSPECIFIED', $b => 'retry_pending/1/NORMAL_CLEARING', $e => 'failed/1/SUBSCRIBER_ABSENT'));
$none = array($a => 'no_answer/1/NORMAL_UNSPECIFIED', $b => 'no_answer/1/NORMAL_CLEARING', $e => 'failed/1/SUBSCRIBER_ABSENT');
is("$zone: without retry it is no answer, not a failure", $rang(array("broadcast_retry_enabled" => "false")), $none);
is("$zone: and it is not called again when the campaign retries the engaged only", $rang(array("broadcast_retry_causes" => "USER_BUSY")), $none);
is("$zone: a campaign without a list of its own retries it", $rang(array("broadcast_retry_causes" => ""))[$a], 'retry_pending/1/NORMAL_UNSPECIFIED');
$again = function ($causes, $of) { return array_values(array_filter($of, function ($cause) use ($causes) { return broadcast_retry_cause($cause, $causes); })); };
$busy_lines = array('DESTINATION_OUT_OF_ORDER', 'NORMAL_CIRCUIT_CONGESTION', 'NETWORK_OUT_OF_ORDER', 'SWITCH_CONGESTION', 'REQUESTED_CHAN_UNAVAIL'); $dead = array('UNALLOCATED_NUMBER', 'NO_ROUTE_DESTINATION', 'INVALID_NUMBER_FORMAT');
is("$zone: the carrier could not connect it just then: called again by who calls again when nobody answers, or after a temporary failure; a dead number never", array($again('NO_ANSWER', array_merge($busy_lines, $dead)),
    $again('USER_BUSY, NORMAL_TEMPORARY_FAILURE', array_merge($busy_lines, $dead)), $again('USER_BUSY', array_merge($busy_lines, $dead)), $again('CALL_REJECTED', array('CALL_REJECTED', 'NO_USER_RESPONSE'))), array($busy_lines, $busy_lines, array(), array('CALL_REJECTED')));

$u = campaign(array($a), array("broadcast_destination_type" => "playback", "broadcast_destination_data" => "eid offer.wav")); act_start(body($u)); pass(40); event_socket::$waiting = array(); record($a, 37, 0, 'NO_ANSWER'); minute(); pass(301); minute();
is("$zone: a retry plays the recording too", array_column(event_socket::$waiting, 'target'), array('&playback(${broadcast_audio_file})'));
$u = campaign(array($a), array("broadcast_retry_enabled" => "false")); act_start(body($u)); pass(40); record($a, 37, 0, 'NO_ANSWER'); minute();
is("$zone: retry switched off", leads(), array($a => 'no_answer/1/NO_ANSWER'));
$u = campaign(array($a)); act_start(body($u)); pass(40); event_socket::$waiting = array(); record($a, 37, 0, 'NO_ANSWER'); minute(); pass(301); event_socket::$up = false; minute();
is("$zone: no switch: the retry waits", leads(), array($a => 'retry_pending/1/NO_ANSWER'));
event_socket::$up = true; pass(8000); minute();
is("$zone: a retry hours late is not placed", array(event_socket::phones(), leads()), array(array(), array($a => 'no_answer/1/NO_ANSWER')));

// ---- stop
$u = campaign(array($a, $b, $c, $e, $f)); act_start(body($u)); pass(40); record($a, 37, 0, 'NO_ANSWER'); minute();
is("$zone: before Stop", array(leads(), count(event_socket::$waiting)), array(array($a => 'retry_pending/1/NO_ANSWER', $b => 'calling/1', $c => 'calling/1', $e => 'calling/1', $f => 'calling/1'), 1));
act_stop(body($u));
is("$zone: Stop: nobody waits any more", array(status(), event_socket::phones()), array('stopped', array()));
is("$zone: Stop: never called is skipped, unanswered stays that, a call going on is left", leads(), array($a => 'no_answer/1/NO_ANSWER', $b => 'calling/1', $c => 'calling/1', $e => 'calling/1', $f => 'skipped/0/STOPPED'));
pass(60); record($b, 95, 80); record($c, 60, 0, 'NO_ANSWER'); record($e, 60, 12); minute();
is("$zone: a call that was going on gets its result, without a retry", leads(), array($a => 'no_answer/1/NO_ANSWER', $b => 'answered/1/80s/NORMAL_CLEARING', $c => 'no_answer/1/NO_ANSWER', $e => 'answered/1/12s/NORMAL_CLEARING', $f => 'skipped/0/STOPPED'));
pass(600); minute(); is("$zone: Stop ends the retries", array(status(), event_socket::phones()), array('stopped', array()));
is("$zone: a number never called is not dialled", act_report(body($u))['report']['callStats']['totalDialed'], 4);

// ---- pause and resume
$u = campaign(array($a, $b, $c, $e)); act_start(body($u)); pass(10); act_pause(body($u));
is("$zone: Pause takes the waiting calls back", array(status(), event_socket::phones(), leads()), array('paused', array(), array($a => 'calling/1', $b => 'calling/1', $c => 'pending/0', $e => 'pending/0')));
record($a, 7, 0, 'NO_ANSWER'); minute(); pass(20000); minute();
is("$zone: and holds the retries", array(event_socket::phones(), leads()[$a], leads()[$c]), array(array(), 'retry_pending/1/NO_ANSWER', 'pending/0'));
$r = act_pause(body($u)); is("$zone: Resume places them", array($r['status'], $r['scheduledCalls'], event_socket::phones()), array('running', 2, array($c, $e)));
minute(); is("$zone: and the held retry", array(event_socket::phones(), leads()[$a]), array(array($c, $e, $a), 'calling/2/NO_ANSWER'));

// ---- pressed while a long list is still being placed
$u = campaign(array($a, $b, $c, $e)); event_socket::$then = function () use ($u) { act_pause(body($u)); }; act_start(body($u));
is("$zone: Pause while the list is being placed", array(status(), event_socket::phones(), array_unique(array_values(leads()))), array('paused', array(), array('pending/0')));
act_pause(body($u)); is("$zone: and Resume calls them all", event_socket::phones(), array($a, $b, $c, $e));
$u = campaign(array($a, $b, $c, $e)); event_socket::$then = function () use ($u) { act_stop(body($u)); }; act_start(body($u));
is("$zone: Stop while the list is being placed", array(status(), event_socket::phones(), array_unique(array_values(leads()))), array('stopped', array(), array('skipped/0/STOPPED')));

// ---- Do Not Disturb
$block = function ($rows) use ($D) {
    q("DELETE FROM v_call_block");
    foreach ($rows as $r) q("INSERT INTO v_call_block (call_block_uuid, domain_uuid, call_block_direction, call_block_country_code, call_block_number, call_block_enabled) VALUES (:u, :d, :dir, :c, :n, :e)",
        array("u" => uuid(), "d" => isset($r['d']) ? $r['d'] : $D, "dir" => isset($r['dir']) ? $r['dir'] : 'outbound', "c" => isset($r['c']) ? $r['c'] : null, "n" => $r['n'], "e" => isset($r['e']) ? $r['e'] : 'true'));
};
$no = 'skipped/0/DO_NOT_DISTURB';
$block(array(array('n' => $a, 'c' => 88), array('n' => '8801700000002'), array('n' => '1700000003', 'c' => 880), array('n' => '+8801700000004')));
$u = campaign(array($a, $b, $c, $e, $f)); act_start(body($u));
is("$zone: Do Not Disturb, however the entry is written", array(event_socket::phones(), leads()), array(array($f), array($a => $no, $b => $no, $c => $no, $e => $no, $f => 'calling/1')));
$block(array(array('n' => $a, 'c' => 88))); $u = campaign(array('8801700000001', '8801700000005')); act_start(body($u));
is("$zone: and however the campaign has it", event_socket::phones(), array('8801700000005'));
$block(array(array('n' => $a, 'dir' => 'inbound'), array('n' => $b, 'e' => 'false'), array('n' => $c, 'd' => uuid()), array('n' => '')));
$u = campaign(array($a, $b, $c)); act_start(body($u));
is("$zone: not one that may not call us, one switched off, or another company's", event_socket::phones(), array($a, $b, $c));
$block(array(array('n' => '0961'))); $u = campaign(array('09612345678', '09712345678')); act_start(body($u));
is("$zone: the beginning of a number covers them all", event_socket::phones(), array('09712345678'));
$block(array()); $u = campaign(array($a, $b)); act_start(body($u)); pass(40); event_socket::$waiting = array(); record($a, 37, 0, 'NO_ANSWER'); record($b, 37, 0, 'NO_ANSWER'); minute();
$block(array(array('n' => $a, 'c' => 88))); pass(301); minute();
is("$zone: added before the retry: not called again", array(event_socket::phones(), leads()[$a]), array(array($b), 'skipped/1/DO_NOT_DISTURB'));
pass(60); record($b, 55, 9); minute(); is("$zone: and the campaign ends", status(), 'completed');
$r = act_retry(body($u)); is("$zone: nor by hand", array($r['retried'], event_socket::phones()), array(0, array()));
$block(array());

// ---- an old campaign whose results were never written down
$u = campaign(array($a, $b)); act_start(body($u)); pass(864000); record($a, 863990, 45); record($b, 3600, 200); minute();
is("$zone: its own record counts, a call to the same number days later does not", leads(), array($a => 'answered/1/45s/NORMAL_CLEARING', $b => 'failed/1/NO_CALL_RECORD'));

// ---- a lost call, and a campaign that ends all the same
$u = campaign(array($a, $b)); act_start(body($u)); pass(40); record($a, 37, 20); minute(); pass(7000); minute();
is("$zone: a long conversation is left alone", leads()[$b], 'calling/1');
pass(400); minute(); is("$zone: a call without a record is closed", array(leads(), status()), array(array($a => 'answered/1/20s/NORMAL_CLEARING', $b => 'failed/1/NO_CALL_RECORD'), 'completed'));

// ---- run again
q("UPDATE v_call_broadcasts SET broadcast_phone_numbers = :n", array("n" => "$b\n$c")); event_socket::reset(); act_start(body($u));
is("$zone: a second run calls the list as it is now, and forgets the old result", array(event_socket::phones(), leads()), array(array($b, $c), array($a => 'answered/1/20s/NORMAL_CLEARING', $b => 'calling/1', $c => 'calling/1')));

// ---- what the rows of the dialplan see when the customer has answered
/** The variables of a call, as FreeSWITCH reads the list. */
$variables = function ($list) { $all = array(); foreach (explode(':', $list) as $one) { $one = explode('=', $one, 2); $all[$one[0]] = $one[1] ?? ''; } return $all; };
$u = campaign(array($a)); act_start(body($u)); $w = $variables(event_socket::$waiting[0]['vars']);
is("$zone: no variable hides the extension that is called; the customer's number is the one that was dialled", array(isset($w['destination_number']), $w['caller_destination'] ?? null), array(false, $a));

// ---- Start pressed twice: the second click finds the campaign running, and nobody is called again
$u = campaign(array($a, $b, $c, $e)); $r = act_start(body($u)); $r2 = act_start(body($u));
is("$zone: a second click at once: the same calls wait", array($r2['success'], $r2['scheduledCalls'], array_keys($r2) === array_keys($r), event_socket::phones()), array(true, 4, true, array($a, $b, $c, $e)));
pass(40); record($a, 37, 30); record($b, 37, 0, 'NO_ANSWER'); minute(); $was = leads(); $r2 = act_start(body($u));
is("$zone: a second click later: who has answered is not called again", array($r2['success'], $r2['scheduledCalls'], leads(), count(event_socket::$waiting)), array(true, 0, $was, 0));
act_stop(body($u)); act_start(body($u)); is("$zone: after Stop it is a new run", array_unique(array_values(leads())), array('calling/1'));
$u = campaign(array($a), array("broadcast_pacing_mode" => "predictive", "broadcast_destination_data" => "3000", "broadcast_dial_ratio" => 1.4)); $r = act_start(body($u));
q("UPDATE v_call_broadcast_leads SET lead_status = 'answered', attempts = 1"); q("UPDATE v_call_broadcasts SET broadcast_current_dial_ratio = 1.1"); $r2 = act_start(body($u));
is("$zone: a predictive campaign too", array(array_keys($r2) === array_keys($r), leads(), q("SELECT broadcast_current_dial_ratio AS r FROM v_call_broadcasts", array(), 'row')['r']), array(true, array($a => 'answered/1'), '1.10'));
// whoever places calls is quick: the number is being called while Start still goes through the list
$u = campaign(array($a, $b)); act_start(body($u)); act_stop(body($u)); q("UPDATE v_call_broadcasts SET broadcast_status = 'paused'"); q("UPDATE v_call_broadcast_leads SET lead_status = 'pending'"); event_socket::reset();
event_socket::$cancelled = function () use ($a) { q("UPDATE v_call_broadcast_leads SET lead_status = 'calling', attempts = 1, last_attempt_at = NOW() WHERE phone_number = :p", array("p" => $a)); };
act_start(body($u)); is("$zone: a number that is being called for this run already is not called twice", array(event_socket::phones(), leads()[$a]), array(array($b), 'calling/1/STOPPED'));

// ---- a copy of a daily campaign
$u = campaign(array($a), array("broadcast_schedule_enabled" => "true", "broadcast_schedule_type" => "daily", "broadcast_schedule_end_date" => "2099-12-31", "broadcast_schedule_time" => "10:00:00"));
$r = act_clone(body($u)); $r2 = act_details((object) array("callBroadcastUuid" => $r['callBroadcastUuid'], "domain_uuid" => $D, "domainUuid" => $D))['broadcast'];
is("$zone: a copy keeps the last day, and does not start by itself", array($r['success'], $r2['broadcast_schedule_type'], $r2['broadcast_schedule_end_date'], $r2['broadcast_schedule_time'], $r2['broadcast_schedule_enabled']), array(true, 'daily', '2099-12-31', '10:00:00', false));

// ==== RouteSphere runs the campaigns of the domain: lib/campaign_calls.php
/** The domain's row with these words; on or off. */
$may = function ($words, $on = 'true', $domain = null) use ($D) {
    q("DELETE FROM v_dialplans");
    q("INSERT INTO v_dialplans (dialplan_uuid, app_uuid, domain_uuid, dialplan_name, dialplan_enabled, dialplan_xml) VALUES (:u, '5f0c1a7e-93d4-4b1c-8a52-6e2d7c40b911', :d, 'RouteSphere-first', :e, :x)",
        array("u" => uuid(), "d" => $domain ?: $D, "e" => $on, "x" => '<action application="event" data="Event-Name=CUSTOM,Event-Subclass=routesphere::call' . ($words ? ",RouteSphere-Does=$words" : '') . '"/>'));
};
$ask = function ($question = array()) { $r = act_campaign_calls(json_decode(json_encode($question + array("action" => "campaign-calls")))); return isset($r['campaigns']) ? $r['campaigns'] : $r; };
$give = function ($u, $many, $more = array()) use ($ask) { $r = $ask(array("canPlace" => array($u => $many)) + $more); return $r[0]['calls']; };
/** RouteSphere places a call: it takes the ticket. */
$place = function ($call) { return event_socket::api("hash delete_ifmatch/campaign/$call[callUuid]/waiting") === "+OK\n"; };
$ended = function ($call, $cause, $talk = 0, $abandoned = false) { return array("lead" => $call['lead'], "attempt" => $call['attempt'], "callUuid" => $call['callUuid'], "hangupCause" => $cause, "billsec" => $talk, "abandoned" => $abandoned); };
/** The record of a call of RouteSphere: it has the id of the call. */
$its_record = function ($call, $talk, $cause = 'NORMAL_CLEARING') use ($D) {
    q("INSERT INTO v_xml_cdr (xml_cdr_uuid, domain_uuid, direction, caller_id_number, destination_number, start_stamp, billsec, duration, hangup_cause) VALUES (:u, :d, 'outbound', :n, '7801', NOW(), :b, :t, :h)",
        array("u" => $call['callUuid'], "d" => $D, "n" => $call['number'], "b" => $talk, "t" => $talk + 5, "h" => $cause));
};
$numbers = function ($calls) { return array_column($calls, 'number'); };

// ---- who runs it: the word in the domain's row, the sign of life, and RouteSphere has to reach the API
$way = function ($words, $on = 'true', $lives = true, $asks = true, $domain = null) use ($may, $a, $b) {
    $may($words, $on, $domain); event_socket::$lives = $lives; event_socket::$asks = $asks;
    $u = campaign(array($a, $b)); $r = act_start(body($u)); $sent = event_socket::$sent;
    return array($r['scheduledCalls'], count(event_socket::$waiting), $sent === array("wake $u") ? 'RouteSphere' : (preg_grep('/^wake/', $sent) ? 'both' : 'the switch'));
};
$old = array(2, 2, 'the switch');
is("$zone: with the word and a sign of life RouteSphere gets it, and nothing is placed", $way('first outside broadcast queue'), array(2, 0, 'RouteSphere'));
is("$zone: the only word", $way('broadcast'), array(2, 0, 'RouteSphere'));
is("$zone: without the word as before", $way('first outside queue'), $old);
is("$zone: a row without words", $way(''), $old);
is("$zone: a word that only contains it", $way('broadcasts nobroadcast'), $old);
is("$zone: the row is off", $way('broadcast', 'false'), $old);
is("$zone: another domain's row", $way('broadcast', 'true', true, true, uuid()), $old);
is("$zone: RouteSphere is not there", $way('broadcast', 'true', false), $old);
is("$zone: it is there and does not reach this API", $way('broadcast', 'true', true, false), $old);
$may('first broadcast'); event_socket::$lives = event_socket::$asks = true;

// ---- what it is told, and the numbers it gets
$u = campaign(array($a, $b, $c, $a, $e, '12'), array("broadcast_caller_id_number" => "09600000001, 09600000002", "broadcast_caller_id_name" => "Shop", "broadcast_accountcode" => "shop", "broadcast_avmd" => "true", "broadcast_toll_allow" => "local"));
$block = function ($n) use ($D) { q("DELETE FROM v_call_block"); if ($n) q("INSERT INTO v_call_block (call_block_uuid, domain_uuid, call_block_direction, call_block_number, call_block_enabled) VALUES (:u, :d, 'outbound', :n, 'true')", array("u" => uuid(), "d" => $D, "n" => $n)); };
$block($c); $r = act_start(body($u)); $block(null);
is("$zone: Start counts the numbers that will be called", array($r['success'], $r['scheduledCalls'], leads()), array(true, 3, array($a => 'pending/0', $b => 'pending/0', $c => 'skipped/0/DO_NOT_DISTURB', $e => 'pending/0', '12' => 'failed/0/INVALID_NUMBER_FORMAT')));
$r = $ask(); $x = $r[0]; $since = array($x['sinceStart'], $x['sinceLastCall']); unset($x['sinceStart']);
is("$zone: what all calls have in common", array(count($r), $x), array(1, array("callBroadcastUuid" => $u, "domainUuid" => $D, "domainName" => "shop.example.com", "callerIdName" => "Shop",
    "callerIdNumbers" => array("09600000001", "09600000002"), "accountCode" => "shop", "tollAllow" => "local", "avmd" => true, "destination" => "7801", "recording" => "", "predictive" => false,
    "concurrent" => 2, "spacing" => 30.0, "startDelay" => 3.0, "sinceLastCall" => null, "waiting" => 3, "calling" => 0, "calls" => array())));
is("$zone: and how long it runs", $since[0] >= 0 && $since[0] < 2, true);
$first = $give($u, 2); $row = q("SELECT * FROM v_call_broadcast_leads WHERE phone_number = :p", array("p" => $a), 'row');
is("$zone: it gets the numbers in the order of the list", array($numbers($first), $first[0]['attempt'], $first[0]['lead']), array(array($a, $b), 1, $row['call_broadcast_lead_uuid']));
is("$zone: they are being called, and the call's id is that of its record", array(leads()[$a], $row['call_uuid'], $row['xml_cdr_uuid']), array('calling/1', $first[0]['callUuid'], $first[0]['callUuid']));
is("$zone: with a ticket each", array_keys(event_socket::$hash), array_column($first, 'callUuid'));
$x = $ask(); is("$zone: the next group", array($x[0]['waiting'], $x[0]['calling'], $x[0]['sinceLastCall'] < 2, $numbers($give($u, 2)), $numbers($give($u, 2))), array(1, 2, true, array($e), array()));
is("$zone: the switch's clock has nothing", event_socket::$waiting, array());
$s = act_lead_status(body($u))['summary']; is("$zone: the page sees them", array($s['pending'], $s['calling']), array(0, 3));
is("$zone: a second click on Start changes nothing", array(act_start(body($u))['scheduledCalls'], leads()[$a], leads()[$e]), array(0, 'calling/1', 'calling/1'));
event_socket::$up = false; $r = $ask(array("canPlace" => array($u => 2))); is("$zone: no switch, no numbers", $r['code'], 503); event_socket::$up = true;
$u = campaign(array($a), array("broadcast_caller_id_name" => "x")); act_start(body($u)); q("UPDATE v_call_broadcasts SET broadcast_caller_id_name = :n", array("n" => "x':execute_on_answer='system"));
is("$zone: a value that could inject is not given away", array($ask(array("canPlace" => array($u => 1))), leads()), array(array(), array($a => 'pending/0')));
$u = campaign(array($a), array("broadcast_destination_type" => "playback", "broadcast_destination_data" => "eid offer.wav", "broadcast_pacing_mode" => "predictive")); act_start(body($u)); $x = $ask()[0];
is("$zone: a recording, which needs no agents", array($x['recording'], $x['predictive']), array(settings::$dir . '/shop.example.com/eid offer.wav', false));

$many = array_map(function ($i) { return sprintf('0171%07d', $i); }, range(1, 230)); $u = campaign($many); act_start(body($u)); event_socket::$hash = array();
event_socket::$asked = 0; $give($u, 1); $one = event_socket::$asked; event_socket::$asked = 0; $calls = $give($u, 229); $all = event_socket::$asked;
is("$zone: 229 numbers need two commands more than one", array($all - $one, count($calls), count(array_unique(array_column($calls, 'callUuid'))), count(event_socket::$hash), q("SELECT COUNT(*) AS n FROM v_call_broadcast_leads WHERE lead_status = 'calling' AND call_uuid = xml_cdr_uuid", array(), 'row')['n']), array(2, 229, 229, 230, 230));
array_map($place, array_slice($calls, 0, 150)); event_socket::$asked = 0; act_pause(body($u));
is("$zone: and to take back what is left", array(event_socket::$asked < 10, event_socket::$hash, q("SELECT lead_status, COUNT(*) AS n FROM v_call_broadcast_leads GROUP BY lead_status ORDER BY lead_status")), array(true, array(), array(array("lead_status" => 'calling', "n" => 150), array("lead_status" => 'pending', "n" => 80))));
$u = campaign(array($a, $b, $c)); act_start(body($u)); event_socket::$cut = true;
is("$zone: an answer about the tickets that is cut off: nobody is called", array($give($u, 3), leads()), array(array(), array($a => 'pending/0', $b => 'pending/0', $c => 'pending/0')));
event_socket::$cut = false; is("$zone: and they come with the next question", $numbers($give($u, 3)), array($a, $b, $c));
$u = campaign(array($a, $b)); act_start(body($u)); event_socket::$hash = array(); event_socket::$then = function () use ($a) { q("UPDATE v_call_broadcast_leads SET lead_status = 'skipped' WHERE phone_number = :p", array("p" => $a)); };
$calls = $give($u, 2); is("$zone: a number that somebody takes away in that moment is not called, and has no ticket", array($numbers($calls), array_keys(event_socket::$hash)), array(array($b), array_column($calls, 'callUuid')));

// ---- results, retries, the end
$u = campaign(array($a, $b, $c, $e, $f)); act_start(body($u)); $calls = $give($u, 4); array_map($place, $calls); pass(100);
$results = array($ended($calls[0], 'NORMAL_CLEARING', 42), $ended($calls[1], 'NO_ANSWER'), $ended($calls[2], 'USER_BUSY'), $ended($calls[3], 'UNALLOCATED_NUMBER'));
$ask(array("results" => $results)); $want = array($a => 'answered/1/42s/NORMAL_CLEARING', $b => 'retry_pending/1/NO_ANSWER', $c => 'retry_pending/1/USER_BUSY', $e => 'failed/1/UNALLOCATED_NUMBER', $f => 'pending/0');
is("$zone: results as the clock files them", leads(), $want);
$ask(array("results" => $results)); is("$zone: told again: no change", leads(), $want);
is("$zone: how long it took is how long they talked, as in the switch's own records", q("SELECT billsec, call_duration FROM v_call_broadcast_leads WHERE phone_number = :p", array("p" => $a), 'row'), array("billsec" => 42, "call_duration" => 42));
pass(299); is("$zone: a retry not before its time", $ask()[0]['waiting'], 1);
pass(2); is("$zone: retries first, then the list", array($ask()[0]['waiting'], $numbers($again = $give($u, 3))), array(3, array($b, $c, $f)));
is("$zone: the second attempt", array($again[0]['attempt'], leads()[$b]), array(2, 'calling/2/NO_ANSWER'));
$ask(array("results" => array($ended($calls[1], 'NORMAL_CLEARING', 99)))); is("$zone: the first attempt's result does not settle the second", leads()[$b], 'calling/2/NO_ANSWER');
$x = $ended($calls[1], 'NORMAL_CLEARING', 99); $x['attempt'] = 2; $ask(array("results" => array($x))); is("$zone: nor does another call's", leads()[$b], 'calling/2/NO_ANSWER');
array_map($place, $again); pass(30); minute(); is("$zone: the clock leaves the calls of RouteSphere alone", array(leads()[$b], event_socket::$waiting), array('calling/2/NO_ANSWER', array()));
$x = $ask(array("results" => array($ended($again[0], 'NORMAL_CLEARING', 7), $ended($again[1], 'USER_BUSY'), $ended($again[2], 'weird; cause', 3))));
is("$zone: nothing is open any more: finished, and out of the answer", array($x, status(), leads()[$b], leads()[$c], leads()[$f]), array(array(), 'completed', 'answered/2/7s/NORMAL_CLEARING', 'busy/2/USER_BUSY', 'answered/1/3s/NORMAL_UNSPECIFIED'));

// ---- numbers that it gives back
$u = campaign(array($a, $b)); act_start(body($u)); $calls = $give($u, 2); pass(40); $ask(array("giveBack" => array($calls[0]), "results" => array($ended($calls[1], 'NO_ANSWER'))));
is("$zone: given back: no attempt, and no ticket is left", array(leads(), array_key_exists($calls[0]['callUuid'], event_socket::$hash)), array(array($a => 'pending/0', $b => 'retry_pending/1/NO_ANSWER'), false));
pass(301); $calls = $give($u, 2); $ask(array("giveBack" => $calls)); is("$zone: a retry given back waits for its second attempt", array(leads(), $numbers($give($u, 2))), array(array($a => 'pending/0', $b => 'retry_pending/1/NO_ANSWER'), array($b, $a)));

// ---- Pause, Resume, Stop, Retry, Delete
$u = campaign(array($a, $b, $c)); act_start(body($u)); $calls = $give($u, 2); $place($calls[0]); event_socket::woken(); act_pause(body($u));
is("$zone: Pause: what is not placed yet will not be", array(event_socket::woken(), $place($calls[1]), leads(), $ask(array("canPlace" => array($u => 2)))), array(array("wake $u"), false, array($a => 'calling/1', $b => 'pending/0', $c => 'pending/0'), array()));
$ask(array("results" => array($ended($calls[0], 'NO_ANSWER')))); is("$zone: a call that went on gets its result", leads()[$a], 'retry_pending/1/NO_ANSWER');
$r = act_pause(body($u)); is("$zone: Resume", array($r['status'], $r['scheduledCalls'], event_socket::woken(), event_socket::$waiting, $numbers($give($u, 5))), array('running', 2, array("wake $u"), array(), array($b, $c)));
$u = campaign(array($a, $b, $c, $e)); act_start(body($u)); $calls = $give($u, 3); $place($calls[0]); $place($calls[2]); event_socket::woken(); act_stop(body($u));
is("$zone: Stop", array(event_socket::woken(), $place($calls[1]), leads()), array(array("wake $u"), false, array($a => 'calling/1', $b => 'skipped/0/STOPPED', $c => 'calling/1', $e => 'skipped/0/STOPPED')));
$ask(array("results" => array($ended($calls[0], 'NO_ANSWER')), "giveBack" => array($calls[2]))); is("$zone: after Stop there is no retry, and what is given back is not called", array(leads()[$a], leads()[$c]), array('no_answer/1/NO_ANSWER', 'skipped/0/STOPPED'));
$r = act_retry(body($u)); is("$zone: Retry by hand", array($r['retried'], event_socket::woken(), status(), $numbers($give($u, 5)), leads()[$a]), array(1, array("wake $u"), 'running', array($a), 'calling/2/NO_ANSWER'));
$u = campaign(array($a)); act_start(body($u)); $calls = $give($u, 1); event_socket::woken(); act_delete(body($u)); is("$zone: Delete", array(event_socket::woken(), $place($calls[0]), $ask()), array(array("wake $u"), false, array()));
$ask(array("results" => array($ended($calls[0], 'NO_ANSWER')), "giveBack" => $calls));
$u = campaign(array($a), array("broadcast_status" => "stopped")); $may('outside'); act_stop(body($u)); is("$zone: without the word nobody is told", event_socket::woken(), array()); $may('first broadcast');
$u = campaign(array($a, $b)); act_start(body($u)); $calls = $give($u, 1); $place($calls[0]); $ask(array("results" => array($ended($calls[0], 'NO_ANSWER')))); pass(290); event_socket::woken(); minute(); $early = event_socket::woken(); pass(20); minute();
is("$zone: a retry is due: the clock tells RouteSphere, and places nothing", array($early, event_socket::woken(), event_socket::$waiting, leads()[$a]), array(array(), array("wake $u"), array(), 'retry_pending/1/NO_ANSWER'));

// ---- what RouteSphere could not report: it was killed
$u = campaign(array($a, $b, $c)); act_start(body($u)); $calls = $give($u, 3); $place($calls[0]); $place($calls[1]); pass(50); minute();
is("$zone: a minute is not long", leads(), array($a => 'calling/1', $b => 'calling/1', $c => 'calling/1'));
pass(15); minute(); is("$zone: a number it had and did not call comes back, one that it called does not", leads(), array($a => 'calling/1', $b => 'calling/1', $c => 'pending/0'));
is("$zone: nobody calls it with the old ticket", $place($calls[2]), false);
$its_record($calls[0], 33); record($b, 30, 500); minute(); is("$zone: the record with the call's id settles it, one with its number does not", array(leads()[$a], leads()[$b]), array('answered/1/33s/NORMAL_CLEARING', 'calling/1'));
pass(300); event_socket::$live = array($calls[1]['callUuid']); minute(); minute(); is("$zone: a long conversation has no record yet", leads()[$b], 'calling/1');
event_socket::$live = array(); minute(); is("$zone: it is over, and no record comes: the number decides, as without RouteSphere", leads()[$b], 'answered/1/500s/NORMAL_CLEARING');
$u = campaign(array($a)); act_start(body($u)); $v = another(array($a)); act_start(body($v)); $r = $ask(array("canPlace" => array($u => 1, $v => 1)));
foreach ($r as $x) { $calls[$x['callBroadcastUuid']] = $x['calls'][0]; $place($x['calls'][0]); }
$its_record($calls[$u], 0, 'NO_ANSWER'); $its_record($calls[$v], 60); minute();
$of = function ($u) { return q("SELECT lead_status FROM v_call_broadcast_leads WHERE call_broadcast_uuid = :u", array("u" => $u), 'row')['lead_status']; };
is("$zone: two campaigns with one number: each gets its own result", array($of($u), $of($v)), array('retry_pending', 'answered'));

// ---- RouteSphere is not there any more
$u = campaign(array($a, $b, $c, $e, $f)); act_start(body($u)); $calls = $give($u, 2); array_map($place, $calls); $ask(array("results" => array($ended($calls[0], 'NO_ANSWER'), $ended($calls[1], 'NORMAL_CLEARING', 5))));
event_socket::$lives = false; pass(100); minute(); is("$zone: away for a moment", array(event_socket::$waiting, leads()[$c]), array(array(), 'pending/0'));
pass(60); minute(); is("$zone: away for longer: the clock places what waits, as without it", array(event_socket::phones(), array_column(event_socket::$waiting, 'delay'), leads()[$c]), array(array($c, $e, $f), array(3.0, 3.0, 33.0), 'calling/1'));
minute(); is("$zone: once", count(event_socket::$waiting), 3);
pass(5); event_socket::$lives = true; $x = $ask(); event_socket::$lives = false; is("$zone: back again, it knows whose phone rings, and who is called later by the clock does not count", array($x[0]['calling'], $x[0]['waiting']), array(2, 0));
event_socket::$waiting = array(); pass(141); minute(); is("$zone: and the retries", array(event_socket::phones(), leads()[$a]), array(array($a), 'calling/2/NO_ANSWER'));
$row = q("SELECT call_uuid FROM v_call_broadcast_leads WHERE phone_number = :p", array("p" => $a), 'row'); is("$zone: a call of the clock has no id that is known", $row['call_uuid'], null);
record($a, 0, 8); pass(5); minute(); is("$zone: and is found by its number", leads()[$a], 'answered/2/8s/NORMAL_CLEARING');
event_socket::$lives = true;
$u = campaign(array($a, $b)); act_start(body($u)); array_map($place, $give($u, 1)); $may('first outside'); pass(160); minute();
is("$zone: the word is taken away while it runs: the clock goes on", event_socket::phones(), array($b)); $may('first broadcast');
$may('outside'); $u = campaign(array($a, $b)); act_start(body($u)); q("UPDATE v_call_broadcast_leads SET lead_status = 'pending', attempts = 0, last_attempt_at = NULL"); event_socket::$waiting = array(); pass(1000); minute();
is("$zone: a start that ended in the middle of its list: the clock calls the rest", array(event_socket::phones(), leads()[$a]), array(array($a, $b), 'calling/1')); $may('first broadcast');
$u = campaign(array($a, $b)); act_start(body($u)); $may('first outside'); event_socket::$lives = false; minute(); $at_once = event_socket::phones(); pass(160); minute();
is("$zone: RouteSphere went away before its first call, and the word is taken away: the clock calls everybody, but not at once", array($at_once, event_socket::phones()), array(array(), array($a, $b)));
$may('first broadcast'); event_socket::$lives = true; $u = campaign(array($a, $b)); act_start(body($u)); $may('first outside'); event_socket::$lives = false; pass(7300); minute();
is("$zone: and nobody when that was more than two hours ago", array(event_socket::phones(), leads()[$a], status()), array(array(), 'failed/0/NO_CALL_RECORD', 'completed')); $may('first broadcast'); event_socket::$lives = true;

// ---- a long list takes hours, and that is right; an outage of hours ends it
$u = campaign(array($a, $b, $c, $e, $f)); act_start(body($u)); $calls = $give($u, 1); $place($calls[0]); pass(9000); $ask(array("results" => array($ended($calls[0], 'NO_ANSWER')))); minute();
is("$zone: after hours the rest of the list still waits", array(leads()[$b], status()), array('pending/0', 'running'));
$calls = $give($u, 2); array_map($place, $calls); event_socket::$lives = false; minute(); is("$zone: also in the minute in which RouteSphere starts again", array(leads()[$e], event_socket::$waiting, status()), array('pending/0', array(), 'running')); event_socket::$lives = true;
pass(7000); $ask(array("giveBack" => array($calls[1]))); minute(); is("$zone: a line that is full for nearly two hours ends nothing", array(count($ask()), leads()[$c], status()), array(1, 'pending/0', 'running'));
pass(100); $one = $give($u, 1); $ask(array("giveBack" => $one)); pass(700); $r = $ask(array("canPlace" => array($u => 2))); is("$zone: nobody was called for two hours, the customer has no balance: whoever pays now does not expect these calls any more", array(count($one), $r, leads(), status()),
    array(1, array(), array($a => 'no_answer/1/NO_ANSWER', $b => 'failed/1/NO_CALL_RECORD', $c => 'failed/0/NO_CALL_RECORD', $e => 'failed/0/NO_CALL_RECORD', $f => 'failed/0/NO_CALL_RECORD'), 'completed'));

$u = campaign(array($a, $b), array("broadcast_retry_interval" => 10800)); act_start(body($u)); $calls = $give($u, 2); array_map($place, $calls); $ask(array("results" => array($ended($calls[0], 'NO_ANSWER'), $ended($calls[1], 'NORMAL_CLEARING', 5))));
pass(10700); minute(); $was = array(leads()[$a], status()); pass(200); minute(); $calls = $give($u, 2);
is("$zone: a retry after three hours is not over before its time", array($was, count($calls), leads()[$a]), array(array('retry_pending/1/NO_ANSWER', 'running'), 1, 'calling/2/NO_ANSWER'));
$u = campaign(array($a), array("broadcast_retry_interval" => 10800)); act_start(body($u)); $calls = $give($u, 1); $place($calls[0]); $ask(array("results" => array($ended($calls[0], 'NO_ANSWER'))));
q("UPDATE v_call_broadcasts SET broadcast_retry_interval = 300, update_date = NOW()"); pass(8000); minute();
is("$zone: also when the campaign now waits five minutes only: the number was told three hours", array(leads()[$a], status()), array('retry_pending/1/NO_ANSWER', 'running'));

// ---- predictive: the free agents, and the ratio that moves with those who found none
event_socket::$agents = "name|instance_id|uuid|type|contact|status|state|max_no_answer\nann|single_box||callback|user/1|Available|Waiting|3\nbob|single_box||callback|user/2|Available|In a queue call|3\n+OK\n";
$pred = array("broadcast_pacing_mode" => "predictive", "broadcast_destination_type" => "queue", "broadcast_destination_data" => "3000", "broadcast_dial_ratio" => 2, "broadcast_max_abandon_rate" => 10, "broadcast_retry_enabled" => "false");
$u = campaign(array($a, $b, $c, $e), $pred); $r = act_start(body($u)); is("$zone: predictive: RouteSphere is told, the dialer is not started", array($r['pacingMode'], event_socket::woken()), array('predictive', array("wake $u")));
$x = $ask(); $y = $ask(array("agents" => array($u))); is("$zone: predictive: agents are counted when it asks for them", array($x[0]['predictive'], isset($x[0]['freeAgents']), $y[0]['freeAgents'], $y[0]['dialRatio']), array(true, false, 1, 2.0));
$calls = $give($u, 2); array_map($place, $calls); $ask(array("results" => array($ended($calls[0], 'NORMAL_CLEARING', 9), $ended($calls[1], 'NORMAL_CLEARING', 4, true))));
is("$zone: predictive: answered, and no agent took the call", array(q("SELECT phone_number FROM v_call_broadcast_leads WHERE abandoned"), act_list(body($u))['broadcasts'][0]['broadcast_total_abandoned'], act_report(body($u))['report']['callStats']['abandonRate']), array(array(array("phone_number" => $b)), 1, 50.0));
$r = array(); foreach (array(1, 2, 3, 4, 5) as $i) $r[] = $ask(array("agents" => array($u)))[0]['dialRatio']; is("$zone: predictive: too many of them: fewer calls for each agent", $r, array(1.7, 1.45, 1.23, 1.05, 1.0));
q("UPDATE v_call_broadcast_leads SET abandoned = false"); $r = array(); foreach (array(1, 2) as $i) $r[] = $ask(array("agents" => array($u)))[0]['dialRatio']; is("$zone: predictive: and slowly more again", $r, array(1.05, 1.1));
pass(20000); minute(); is("$zone: predictive: it waits for its agents, however long", array(leads()[$c], status()), array('pending/0', 'running'));
$calls = $give($u, 2); event_socket::$agents = ''; pass(130); $x = $ask(array("results" => array($ended($calls[0], 'NO_ANSWER'), $ended($calls[1], 'NO_ANSWER')), "agents" => array($u))); is("$zone: predictive: finished, also without a free agent", array($x, status()), array(array(), 'completed'));
$u = campaign(array($a), array_merge($pred, array("broadcast_retry_enabled" => "true"))); act_start(body($u)); $calls = $give($u, 1); $place($calls[0]); $ask(array("results" => array($ended($calls[0], 'NO_ANSWER')))); pass(20000); minute();
is("$zone: predictive: who is to be called again waits for the agents too", array(leads()[$a], status()), array('retry_pending/1/NO_ANSWER', 'running'));
$u = campaign(array($a, $b), $pred); act_start(body($u)); $calls = $give($u, 2); array_map($place, $calls); $its_record($calls[0], 4); minute(); $was = leads()[$a];
$late = array("results" => array($ended($calls[0], 'NORMAL_CLEARING', 4, true), $ended($calls[1], 'NO_ANSWER', 0, true))); $ask($late); $ask($late);
is("$zone: predictive: answered and nobody talked with them, and the clock had the record first: that is written down all the same, and counts once", array($was, leads()[$a], q("SELECT phone_number FROM v_call_broadcast_leads WHERE abandoned"), act_list(body($u))['broadcasts'][0]['broadcast_total_abandoned']),
    array('answered/1/4s/NORMAL_CLEARING', 'answered/1/4s/NORMAL_CLEARING', array(array("phone_number" => $a)), 1));
event_socket::$lives = false; $u = campaign(array($a), $pred); act_start(body($u)); is("$zone: predictive: without RouteSphere it is the dialer's", event_socket::$sent, array('dialer')); event_socket::$lives = true;
$u = campaign(array($a), $pred); act_start(body($u)); $calls = $give($u, 1); $place($calls[0]); event_socket::$lives = false; $its_record($calls[0], 12); minute(); is("$zone: predictive: the clock settles what RouteSphere has called, before the dialer goes on", leads()[$a], 'answered/1/12s/NORMAL_CLEARING');
q("DELETE FROM v_dialplans"); event_socket::$lives = event_socket::$asks = false;

// ---- again by hand
$u = campaign(array($a, $b, $c, $e), array("broadcast_retry_enabled" => "false", "broadcast_concurrent_limit" => 3)); act_start(body($u)); pass(20);
record($a, 17, 30); record($b, 17, 0, 'NO_ANSWER'); record($c, 17, 0, 'UNALLOCATED_NUMBER'); minute(); act_stop(body($u)); event_socket::reset();
$r = act_retry(body($u)); is("$zone: by hand: the unanswered and failed, not the answered, not the never called", array($r['retried'], event_socket::phones(), status()), array(2, array($b, $c), 'running'));
is("$zone: with toll_allow", strpos(event_socket::$waiting[0]['vars'], ":toll_allow='domestic'") !== false, true);
pass(200); record($b, 190, 5); record($c, 190, 6); minute(); is("$zone: and it ends", array(status(), leads()[$b]), array('completed', 'answered/2/5s/NORMAL_CLEARING'));
is("$zone: nobody left", act_retry(body($u))['retried'], 0);
is("$zone: which does not wake the campaign", status(), 'completed');
q("UPDATE v_call_broadcasts SET broadcast_status = 'paused'"); is("$zone: not while paused", act_retry(body($u))['success'], false);
$u = campaign(array($a), array("broadcast_retry_enabled" => "false")); act_start(body($u)); pass(9);
record($a, 6, 0, 'USER_BUSY'); record($a, 6, 0, 'USER_BUSY', 'local'); q("UPDATE v_xml_cdr SET start_stamp = date_trunc('second', start_stamp), end_stamp = date_trunc('second', start_stamp)");
minute(); act_retry(body($u)); pass(4); minute(); $while_it_rings = leads()[$a];
record($a, 1, 3); minute(); is("$zone: seconds after the first call: its two records are not those of the second one", array($while_it_rings, leads()[$a]), array('calling/2/USER_BUSY', 'answered/2/3s/NORMAL_CLEARING'));

// ---- the clock
$at = function ($minutes) { return q("SELECT CAST(NOW() AT TIME ZONE 'Asia/Dhaka' - make_interval(mins => $minutes) AS time(0)) AS t, CAST(NOW() AT TIME ZONE 'Asia/Dhaka' AS date) AS d, to_char(NOW() AT TIME ZONE 'Asia/Dhaka', 'dy') AS day", array(), 'row'); };
$run = function ($set, $before = null) use ($a, $db, $log, $at) {
    $now = $at(isset($set['ago']) ? $set['ago'] : 1); unset($set['ago']);
    $u = campaign(array($a), $set + array("broadcast_schedule_enabled" => "true", "broadcast_schedule_type" => "one_time", "broadcast_schedule_date" => $now['d'], "broadcast_schedule_time" => $now['t']));
    if ($before) q($before);
    return array(broadcast_start_due($db, 'act_start', $log), broadcast_start_due($db, 'act_start', $log), count(event_socket::$waiting), $u);
};
$r = $run(array()); is("$zone: one time: starts, once", array_slice($r, 0, 3), array(1, 0, 1));
is("$zone: and its schedule is over", q("SELECT broadcast_schedule_enabled AS on FROM v_call_broadcasts", array(), 'row')['on'], false);
$r = $run(array("broadcast_status" => "completed"), "UPDATE v_call_broadcasts SET broadcast_last_run = NOW() - INTERVAL '20 minutes'"); is("$zone: started by hand earlier today: still starts", $r[0], 1);
$r = $run(array("broadcast_schedule_type" => "daily", "broadcast_schedule_date" => null, "broadcast_status" => "completed"), "UPDATE v_call_broadcasts SET broadcast_last_run = NOW() - INTERVAL '1 day'"); is("$zone: daily", array_slice($r, 0, 3), array(1, 0, 1));
q("UPDATE v_call_broadcasts SET broadcast_status = 'completed'"); is("$zone: finished within its five minutes: not twice", broadcast_start_due($db, 'act_start', $log), 0);
$r = $run(array("broadcast_schedule_type" => "daily", "broadcast_status" => "running")); is("$zone: not while it still runs", $r[0], 0);
$r = $run(array("broadcast_schedule_type" => "daily", "broadcast_status" => "paused")); is("$zone: not while paused", $r[0], 0);
$r = $run(array("broadcast_schedule_type" => "weekly", "broadcast_schedule_days" => "mon, tue,wed,thu,fri,sat,sun")); is("$zone: weekly, today", $r[0], 1);
$days = implode(',', array_diff(array('mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'), array($at(0)['day']))); $r = $run(array("broadcast_schedule_type" => "weekly", "broadcast_schedule_days" => $days)); is("$zone: weekly, another day", $r[0], 0);
$r = $run(array("broadcast_schedule_type" => "daily", "broadcast_schedule_end_date" => '2020-01-01')); is("$zone: past its last day", $r[0], 0);
$r = $run(array("ago" => 8)); is("$zone: eight minutes late is too late", $r[0], 0);
$r = $run(array("ago" => 4)); is("$zone: four is not", $r[0], 1);
$r = $run(array("ago" => -2)); is("$zone: not before its time", $r[0], 0);
$r = $run(array("broadcast_schedule_enabled" => "false")); is("$zone: switched off", $r[0], 0);
$r = $run(array("broadcast_schedule_type" => "daily"), "UPDATE v_call_broadcasts SET update_date = NOW()"); is("$zone: saved after its time: tomorrow", $r[0], 0);
$r = $run(array("broadcast_destination_type" => "playback", "broadcast_destination_data" => "gone.wav")); is("$zone: cannot start: shown as failed", array($r[0], status()), array(0, 'failed'));
q("UPDATE v_call_broadcasts SET broadcast_destination_data = 'eid offer.wav'"); is("$zone: and tried again a minute later", array(broadcast_start_due($db, 'act_start', $log), status()), array(1, 'running'));

// ---- the predictive dialer asks and dials through FusionPBX's own connection, with the server's login
$u = campaign(array($a), array("broadcast_pacing_mode" => "predictive", "broadcast_destination_data" => "3000", "broadcast_status" => "running"));
q("INSERT INTO v_call_broadcast_leads (call_broadcast_uuid, domain_uuid, phone_number, lead_status) VALUES (:u, :d, :p, 'pending')", array("u" => $u, "d" => $D, "p" => $a));
$its_list = q("SELECT call_broadcast_lead_uuid, phone_number, lead_status FROM v_call_broadcast_leads", array(), 'row');
event_socket::$agents = "name|instance_id|uuid|type|contact|status|state|max_no_answer\nann|single_box||callback|user/1|Available|Waiting|3\nbob|single_box||callback|user/2|Available|In a queue call|3\n"
    . "eve|single_box||callback|user/3|Logged Out|Waiting|3\njoe|single_box||callback|user/4|Available|Waiting|3\n+OK\n";
is("$zone: dialer: the free agents", get_available_agents('3000', 'shop.example.com'), array('available' => 2, 'on_call' => 1, 'total' => 5));
originate_call($its_list, q("SELECT * FROM v_call_broadcasts", array(), 'row'), 'shop.example.com', $db);
is("$zone: dialer: the call", preg_match('/^bgapi originate \{\^\^:origination_uuid=[0-9a-f-]{36}:.*:call_broadcast_uuid=' . $u . '.*\}loopback\/' . $a . '\/shop\.example\.com 3000 XML shop\.example\.com$/', end(event_socket::$sent)), 1);
$w = $variables(preg_replace('/^bgapi originate \{\^\^:|\}loopback.*$/', '', end(event_socket::$sent)));
is("$zone: dialer: no variable hides the extension that is called", array(isset($w['destination_number']), $w['caller_destination'] ?? null), array(false, $a));

$sent = count(event_socket::$sent); $broadcast = q("SELECT * FROM v_call_broadcasts", array(), 'row'); $again = function () use ($its_list, $broadcast, $db, $sent) { return array(originate_call($its_list, $broadcast, 'shop.example.com', $db), count(event_socket::$sent) - $sent); };
is("$zone: dialer: the number is taken, and who still has it on an older list does not call it", array(leads()[$a], $again()), array('calling/1', array(false, 0)));
q("UPDATE v_call_broadcast_leads SET lead_status = 'pending'"); q("UPDATE v_call_broadcasts SET broadcast_status = 'stopped'");
is("$zone: dialer: stopped in the middle of its round: nobody more is called", array($again(), leads()[$a]), array(array(false, 0), 'pending/1'));

$u = campaign(array($a), array("broadcast_pacing_mode" => "predictive", "broadcast_status" => "running")); q("UPDATE v_call_broadcasts SET broadcast_last_run = NOW()"); $close = function () use ($db, $u) { return array(broadcast_close_predictive($db, $u), status()); };
$first = $close(); pass(130);
is("$zone: dialer: an empty list is the end only when the start has had two minutes", array($first, $close()), array(array(false, 'running'), array(true, 'completed')));
q("UPDATE v_call_broadcasts SET broadcast_status = 'running', broadcast_last_run = NOW()"); q("INSERT INTO v_call_broadcast_leads (call_broadcast_uuid, domain_uuid, phone_number, lead_status, last_attempt_at) VALUES (:u, :d, :p, 'answered', NOW() - INTERVAL '1 hour')", array("u" => $u, "d" => $D, "p" => $a));
$first = $close(); q("UPDATE v_call_broadcast_leads SET last_attempt_at = NOW()");
is("$zone: dialer: or when somebody was called since then, not in the run before", array($first, $close()), array(array(false, 'running'), array(true, 'completed')));
q("UPDATE v_call_broadcasts SET broadcast_status = 'stopped'"); is("$zone: dialer: a stopped one stays stopped", $close(), array(false, 'stopped'));

// ---- the predictive dialer's own look at the records
$pred = array("broadcast_pacing_mode" => "predictive", "broadcast_status" => "running", "broadcast_destination_type" => "queue", "broadcast_destination_data" => "3000");
$u = campaign(array($a), $pred); $call = uuid();
q("INSERT INTO v_call_broadcast_leads (call_broadcast_uuid, domain_uuid, phone_number, lead_status, attempts, max_attempts, last_attempt_at, call_uuid, hangup_cause) VALUES (:u, :d, :p, 'calling', 2, 2, NOW() - INTERVAL '40 seconds', :c, 'NO_ANSWER')", array("u" => $u, "d" => $D, "p" => $a, "c" => $call));
$all = q("SELECT * FROM v_call_broadcasts"); record($a, 400, 0, 'NO_ANSWER'); sync_cdr_for_predictive($db, $all);
is("$zone: dialer: the attempt before does not settle this one", leads()[$a], 'calling/2/NO_ANSWER');
pass(500); event_socket::$live = array($call); sync_cdr_for_predictive($db, $all); is("$zone: dialer: a nine minute conversation has not failed", leads()[$a], 'calling/2/NO_ANSWER');
event_socket::$live = array(); record($a, 538, 530); sync_cdr_for_predictive($db, $all); is("$zone: dialer: and gets its result", leads()[$a], 'answered/2/530s/NORMAL_CLEARING');
minute(); is("$zone: a running predictive campaign is the dialer's to finish", status(), 'running');
$look = function ($attempts, $cause, $talk = 0, $set = array()) use ($pred, $db, $D, $a) {
    $u = campaign(array($a), $set + $pred);
    q("INSERT INTO v_call_broadcast_leads (call_broadcast_uuid, domain_uuid, phone_number, lead_status, attempts, max_attempts, last_attempt_at) VALUES (:u, :d, :p, 'calling', $attempts, 2, NOW() - INTERVAL '40 seconds')", array("u" => $u, "d" => $D, "p" => $a));
    record($a, 38, $talk, $cause); sync_cdr_for_predictive($db, q("SELECT * FROM v_call_broadcasts")); return explode('/', leads()[$a])[0];
};
is("$zone: dialer: rang without an answer, first and last attempt, and engaged only", array($look(1, 'NORMAL_UNSPECIFIED'), $look(2, 'NORMAL_UNSPECIFIED'), $look(1, 'NORMAL_UNSPECIFIED', 0, array("broadcast_retry_causes" => "USER_BUSY"))), array('retry_pending', 'no_answer', 'no_answer'));
is("$zone: dialer: engaged, a dead number, and a conversation that ended oddly", array($look(1, 'USER_BUSY'), $look(2, 'USER_BUSY'), $look(1, 'UNALLOCATED_NUMBER'), $look(1, 'NORMAL_UNSPECIFIED', 20)), array('retry_pending', 'busy', 'failed', 'answered'));
}
foreach (array_unique(database::$errors) as $x) { $bad++; echo "FAIL  database: $x\n"; }
echo $bad ? "$bad FAILED of $ran\n" : "all $ran passed\n";
exit($bad ? 1 : 0);
