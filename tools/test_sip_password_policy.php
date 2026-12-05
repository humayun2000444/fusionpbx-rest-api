<?php
/*
 * Tests for lib/sip_password_policy.php.  Run:  php tools/test_sip_password_policy.php
 * Exits 0 when every case passes, 1 otherwise.
 */
require_once dirname(__DIR__) . '/lib/sip_password_policy.php';

// password, extension, expected: true = accepted, false = refused
$cases = array(
    array('1234',               '1001', false),  // too short (a real portal value on 2026-12-05)
    array('123456',             '1001', false),  // too short
    array('123456789012',       '1001', false),  // digits only
    array('abcdefghijkl',       '1001', false),  // lowercase only
    array('Abcdefghijkl',       '1001', true),   // two kinds
    array('aB3dE5gH7jK9',       '1001', true),   // what generate_extension_password(12) produces
    array('Office1001xyz',      '1001', false),  // contains the extension number
    array('Office100xyzA',      '10',   true),   // extensions shorter than 3 digits are not checked
    array('Abc<script>12',      '1001', false),  // XML syntax
    array('Abc$(id)12345',      '1001', false),  // shell syntax
    array('Abc"quote"123',      '1001', false),  // quote
    array('Abc def 12345',      '1001', false),  // space
    array("Abcdefgh1234\n",     '1001', false),  // trailing newline
    array('Abcd-efgh_12.3',     '1001', true),   // allowed symbols
    array('!#%+,-./:=?@^_~a',   '1001', true),   // every allowed symbol
    array(str_repeat('Ab1', 22), '1001', false), // 66 characters, too long
    array(123456789012,         '1001', false),  // not text
);

$failed = 0;
foreach ($cases as $i => $c) {
    list($password, $extension, $expected) = $c;
    $problem = sip_password_problem($password, $extension);
    $accepted = ($problem === null);
    if ($accepted !== $expected) {
        $failed++;
        echo "FAIL case $i: " . var_export($password, true) . " ext=$extension expected "
            . ($expected ? 'accepted' : 'refused') . ", got " . ($accepted ? 'accepted' : "refused ($problem)") . "\n";
    }
}
echo ($failed === 0 ? "OK" : "FAILED") . ": " . (count($cases) - $failed) . "/" . count($cases) . " cases passed\n";
exit($failed === 0 ? 0 : 1);
