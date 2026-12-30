<?php
/*
 * Tests for the character-reference checks in lib/input_validation.php.
 * Run:  php tools/test_char_references.php
 * Exits 0 when every case passes, 1 otherwise.
 */
require_once dirname(__DIR__) . '/lib/input_validation.php';

// data of an IVR option / dialplan action, expected: true = accepted, false = refused
$cases = array(
    // the CRM's IVR actions, as they are stored today: these must keep working
    array('{url=http://127.0.0.1:8795/ivr/step?s=4&t=ab12&caller=${caller_id_number}&cb=&#36;{call_broadcast_uuid}&uuid=${uuid}}', true),
    array('{url=http://127.0.0.1:8795/ivr/step?s=4&t=ab12&caller=${caller_id_number}&cb=${call_broadcast_uuid}&uuid=${uuid}}', true),
    array('1001 XML example.com', true),
    array('Sales & Support #1', true),
    array('Q&#A; &#; &#x; &#zz;', true),                       // not references: nothing to decode
    // "$" and "{" spelled as references, every way they are read back and a few they are not
    array('${cmd(x)}', false),
    array('&#36;{cmd(x)}', false),
    array('&#036;{cmd(x)}', false),
    array('&#x24;{cmd(x)}', false),
    array('&#x0x24;{cmd(x)}', false),
    array('&# 36;{cmd(x)}', false),
    array('&#+36;{cmd(x)}', false),
    array('&#-220;{cmd(x)}', false),
    array('$&#123;cmd(x)}', false),
    array('&#36;&#123;cmd(x)&#125;', false),
    array('&#36;{a&#36;{b}c}', false),                         // nested
    array('&#3&#36;{x}6;{cmd(x)}', false),                 // one hidden inside another
    array('set &#97;pi_on_answer=x', false),
    array('1001 &#105;nline', false),
);

$failed = 0;
foreach ($cases as $i => $c) {
    $problem = rest_dialplan_data_error($c[0]);
    if (($problem === null) !== $c[1]) {
        $failed++;
        echo "FAIL case $i: " . $c[0] . " was " . ($problem === null ? 'accepted' : "refused ($problem)") . "\n";
    }
}

// a whole request, as rest.php checks it: request, the field it must name (null = accepted)
$requests = array(
    array('{"action":"extension-update","effective_caller_id_name":"Rahim & Sons #2"}', null),
    array('{"action":"ivr-update","options":[{"digits":"1","param":"httapi {url=http://x/?cb=&#36;{call_broadcast_uuid}}"}]}', null),
    array('{"action":"extension-update","effective_caller_id_name":"&#36;&#123;cmd(x)&#125;"}', 'effective_caller_id_name'),
    array('{"action":"extension-update","effective_caller_id_name":"\\u0026#36;{cmd(x)}"}', 'effective_caller_id_name'),
    array('{"action":"ivr-update","options":[{"digits":"1","param":"x"},{"digits":"2","param":"&#x24;{cmd(x)}"}]}', 'param'),
    array('{"action":"x","list":["ok","&#36;{cmd(x)}"]}', 'list[1]'),
    array('null', null),
);
foreach ($requests as $i => $c) {
    $field = rest_find_char_reference(json_decode($c[0]));
    if ($field !== $c[1]) {
        $failed++;
        echo "FAIL request $i: named " . var_export($field, true) . ", expected " . var_export($c[1], true) . "\n";
    }
}
$total = count($cases) + count($requests);
echo ($failed === 0 ? "OK" : "FAILED") . ": " . ($total - $failed) . "/" . $total . " cases passed\n";
exit($failed === 0 ? 0 : 1);
