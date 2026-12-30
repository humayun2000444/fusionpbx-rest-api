<?php
/*
 * Tests for destination_target_error() in actions/destination-helper.php, with a
 * made-up domain in place of the database.
 * Run:  php tools/test_destination_target.php
 * Exits 0 when every case passes, 1 otherwise.
 */
class database {
    static $down = false;
    function select($sql, $p = null, $type = 'all') {
        if (self::$down) return false;
        $extensions = array('1001', '1001a', '101', '1757312111');   // 101 is a number_alias
        $numbers = array('200', '3000', '5');                        // ring group, IVR, queue
        if ($type === 'column') {
            if ($p['d1'] !== 'dom' || $p['d2'] !== 'dom' || $p['t1'] !== $p['t2'] || $p['t1'] !== $p['t3']) return 0;
            return (int) in_array($p['t1'], $extensions, true) + (int) in_array($p['t1'], $numbers, true);
        }
        // as the query returns them: dialplans that do something, not "set" / "export" only
        return array(
            array('pattern' => '^(16\d{3})$'), array('pattern' => '^(999|333|109)$'), array('pattern' => '^\*98$'),
            array('pattern' => ''), array('pattern' => '^(\+?880~1\d+)$'), array('pattern' => '^(broken'),
        );
    }
}
require_once dirname(__DIR__) . '/actions/destination-helper.php';

$ok = 'accepted'; $no = 'refused';
$cases = array(
    array('transfer', '1001 XML shop.example.com', $ok, 'extension'),
    array('transfer', '1001', $ok, 'extension, no context'),
    array('transfer', '101 XML shop.example.com', $ok, 'number alias'),
    array('transfer', '200 XML shop.example.com', $ok, 'ring group'),
    array('transfer', '5 XML shop.example.com', $ok, 'one digit that exists'),
    array('transfer', '1757312111 XML shop.example.com', $ok, 'extension named like a mobile number'),
    array('transfer', '16263 XML shop.example.com', $ok, 'short code with an outbound route'),
    array('transfer', '999 XML shop.example.com', $ok, 'emergency number'),
    array('transfer', '01712345678 XML shop.example.com', $ok, 'outside number'),
    array('transfer', '*991001 XML shop.example.com', $ok, 'voicemail'),
    array('transfer', '*98 XML shop.example.com', $ok, 'feature code'),
    array('transfer', 'Raincyber XML shop.example.com', $ok, 'extension with a name'),
    array('bridge', '1002', $ok, 'not a transfer'),
    array('transfer', '', $ok, 'empty: another check says so'),
    array('transfer', '1002 XML other.example.com', $ok, 'into another domain, which has its own numbers'),
    array('transfer', '1002 XML features', $ok, 'into another context'),
    array('transfer', '1002 XML shop.example.com', $no, 'extension that is not there'),
    array('transfer', '1002 xml SHOP.example.com', $no, 'the same in other letter case'),
    array('transfer', '1002 XML ${domain_name}', $no, 'the domain as a variable'),
    array('transfer', '1001 XML ${domain_name}', $ok, 'the domain as a variable, extension exists'),
    array('transfer', '1002', $no, 'no context'),
    array('transfer', '1 XML shop.example.com', $no, 'one digit'),
    array('transfer', '717156 XML shop.example.com', $no, 'six digits'),
    array('transfer', '1001,1002,1003 XML shop.example.com', $no, 'list, even when each one exists'),
    array('transfer', '1001, 1002 XML shop.example.com', $no, 'list with a space'),
);
$bad = 0;
foreach ($cases as $c) {
    $why = destination_target_error($c[0], $c[1], 'dom', 'shop.example.com');
    $got = $why === null ? $ok : $no;
    if ($got !== $c[2]) $bad++;
    echo ($got === $c[2] ? 'PASS' : 'FAIL') . "  $c[3]: $got" . ($why !== null ? " ($why)" : '') . "\n";
}
database::$down = true;
$got = destination_target_error('transfer', '1002 XML shop.example.com', 'dom', 'shop.example.com');
echo ($got === null ? 'PASS' : 'FAIL') . "  database gives no answer: accepted\n";
if ($got !== null) $bad++;
echo $bad ? "$bad FAILED\n" : "all " . (count($cases) + 1) . " passed\n";
exit($bad ? 1 : 0);
