<?php
/*
 * The report of outgoing calls: whom the company called, which number they saw, and who hung up. A campaign that RouteSphere
 * runs leaves one record for a call, where FusionPBX's own way leaves two.
 *
 * Needs PHP with SQLite. No FusionPBX database: the tables are in memory.
 *
 *     php tools/test_cdr_outbound_details.php
 *
 * Exits 0 when every case passes, 1 otherwise.
 */
class database {
    static $pdo;
    function select($sql, $parameters = null, $type = 'all') {
        $statement = self::$pdo->prepare($sql);
        $statement->execute($parameters ?: null);
        return $type === 'column' ? $statement->fetchColumn() : $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
database::$pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$columns = array('xml_cdr_uuid', 'domain_uuid', 'direction', 'sip_call_id', 'caller_id_number', 'caller_id_name', 'caller_destination', 'destination_number', 'extension_uuid',
    'sip_hangup_disposition', 'billsec', 'duration', 'start_epoch', 'answer_epoch', 'end_epoch', 'hangup_cause', 'start_stamp', 'end_stamp', 'hold_accum_seconds', 'record_name', 'record_length');
database::$pdo->exec('create table v_xml_cdr (' . implode(', ', $columns) . ')');
database::$pdo->exec('create table v_xml_cdr_json (xml_cdr_uuid, json)');
database::$pdo->exec('create table v_extensions (extension_uuid, extension, effective_caller_id_name)');
database::$pdo->exec('create table v_call_broadcasts (call_broadcast_uuid, broadcast_caller_id_number)');
database::$pdo->exec('create table v_call_broadcast_leads (call_broadcast_uuid, domain_uuid, xml_cdr_uuid)');
database::$pdo->exec("insert into v_extensions values ('e1', '103', 'Ann')");

/** A record: the first nine columns are given, the call rang for 5 seconds and lasted $talk more. */
function record($id, $direction, $sip, $caller, $dialled, $destination, $extension, $ended, $talk) {
    global $columns;
    $row = array($id, 'd1', $direction, $sip, $caller, $caller, $dialled, $destination, $extension, $ended, $talk, $talk + 5, 1000, $talk ? 1005 : 0, 1005 + $talk,
        $talk ? 'NORMAL_CLEARING' : 'NO_ANSWER', date('Y-m-d') . " 10:00:$id", date('Y-m-d') . ' 11:00:00', 0, null, 0);
    database::$pdo->prepare('insert into v_xml_cdr values (' . implode(', ', array_fill(0, count($columns), '?')) . ')')->execute($row);
}
$company = '09600000001'; $customer = '01700000001';
record('10', 'outbound', 's1', $company, $customer, $customer, 'e1', 'recv_bye', 30);    // the agent 103 has dialled
record('11', 'outbound', 's2', $company, $customer, $customer, null, 'recv_bye', 30);    // a campaign of FusionPBX: the leg to the customer
record('12', 'outbound', null, $customer, $customer, '810', 'e1', null, 30);             // ... and its leg inside the PBX
record('13', 'outbound', 's3', $company, $customer, $customer, null, 'send_bye', 30);    // a campaign of RouteSphere: a recording
record('14', 'outbound', 's4', $customer, $customer, '810', 'e1', 'recv_bye', 30);       // ... to a queue, and the customer hangs up
record('15', 'outbound', 's5', $customer, $customer, '810', 'e1', 'send_bye', 30);       // ... and the agent hangs up
record('16', 'outbound', 's6', $customer, $customer, '810', null, 'recv_bye', 30);       // ... and gives up, and the record has no details any more, and the campaign is gone
record('17', 'local', 's7', $customer, $customer, '810', 'e1', 'recv_bye', 30);          // no outgoing call
record('18', 'outbound', 's8', $customer, $customer, '810', 'e1', 'recv_bye', 30);       // a server without details: the campaign has one number
record('19', 'outbound', 's9', $customer, $customer, '810', 'e1', 'recv_bye', 30);       // ... and this campaign has two, so nobody knows which one it was
database::$pdo->exec("insert into v_call_broadcasts values ('b1', ' $company '), ('b2', '$company,09600000002')");
database::$pdo->exec("insert into v_call_broadcast_leads values ('b1', 'd1', '18'), ('b2', 'd1', '19'), ('b1', 'd2', '16')");
foreach (array('14', '15') as $id) { database::$pdo->exec("insert into v_xml_cdr_json values ('$id', '{\"variables\": {\"sip_from_user\": \"$company\"}}')"); }

require dirname(__DIR__) . '/actions/cdr-outbound-details.php';
$said = array();
foreach (do_action((object) array('domain_uuid' => 'd1'))['calls'] as $call) {
    $said[$call['call_id']] = array($call['did'], $call['customer_number'], $call['destination'], $call['campaign'], $call['agent_extension'], $call['hangup_initiator'], $call['talk_time']);
}
$failed = 0;
foreach (array(
    '10' => array($company, $customer, $customer, false, '103', 'agent', 30),
    '11' => array($company, $customer, $customer, true, null, 'customer', 30),
    '12' => array($customer, '810', '810', false, '103', '', 30),
    '13' => array($company, $customer, $customer, true, null, 'system', 30),
    '14' => array($company, $customer, $customer, true, '103', 'customer', 30),
    '15' => array($company, $customer, $customer, true, '103', 'agent', 30),
    '16' => array('', $customer, $customer, true, null, 'customer', 30),
    '18' => array($company, $customer, $customer, true, '103', 'customer', 30),
    '19' => array('', $customer, $customer, true, '103', 'customer', 30)) as $id => $want) {
    $good = ($said[$id] ?? null) === $want;
    $failed += !$good;
    echo ($good ? 'ok    ' : 'FAIL  ') . "record $id" . ($good ? '' : ': got ' . json_encode($said[$id] ?? null) . ', want ' . json_encode($want)) . "\n";
}
if (count($said) !== 9) { $failed++; echo 'FAIL  nine outgoing calls: got ' . count($said) . "\n"; }
echo $failed ? "$failed FAILED\n" : "all passed\n";
exit($failed ? 1 : 0);
