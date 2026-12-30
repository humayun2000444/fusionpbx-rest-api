<?php
/*
 * Tests for the values sip-profile-create / sip-profile-update store and for the extra_conditions of an outbound route.
 * Run:  php tools/test_sip_profile_settings.php
 * Exits 0 when every case passes, 1 otherwise.
 */
require_once dirname(__DIR__) . '/lib/input_validation.php';
require_once dirname(__DIR__) . '/actions/sip-profile-helper.php';
require_once dirname(__DIR__) . '/actions/outbound-route-conditions-helper.php';

// profile setting, value, expected: true = stored, false = refused
$cases = array(
    array('dialplan', 'XML', true),
    array('dialplan', 'XML,enum', true),
    array('dialplan', 'inline:park', true),
    array('dialplan', 'inline:m:^:set:process_cdr=false^park', true),  // jobs/no-pbx
    array('sip-ip', '$${local_ip_v4}', true),
    array('sip-port', '5060', true),
    array('inbound-codec-prefs', '$${global_codec_prefs}', true),
    array('user-agent-string', 'My PBX (v1.0)', true),
    // "inline" without applications runs the number the caller dialled as applications
    array('dialplan', 'inline', false),
    array('dialplan', ' inline ', false),
    array('dialplan', 'XML,inline', false),
    array('dialplan', 'inline:', false),
    // applications and dialplans that run code, however the list is written
    array('dialplan', 'inline:system:id', false),
    array('dialplan', 'INLINE:system:id', false),
    array('dialplan', 'inline:park,inline:system:id', false),
    array('dialplan', 'inline:m:^:park^system:id', false),
    array('dialplan', 'inline:m:^:park^ system:id', false),
    array('dialplan', 'inline:m:^:set:api_on_answer=x^park', false),
    array('dialplan', 'inline:set:x=${system(id)}', false),
    array('dialplan', "inline:'system:id'", false),
    array('dialplan', 'inline:pa\\rk', false),
    array('dialplan', 'inline:lua:/tmp/x.lua', false),
    array('dialplan', 'inline:lua:~x()', false),
    array('dialplan', 'lua:x.lua', false),
    array('dialplan', 'LUA', false),
    array('Dialplan', 'inline:system:id', false),
    // values that would leave their XML attribute, start a new line or call an API
    array('user-agent-string', 'x"/><param name="y', false),
    array('user-agent-string', 'x<y', false),
    array('user-agent-string', "x\ny", false),
    array('user-agent-string', '${system(id)}', false),
    array('user-agent-string', '&#36;{system(id)}', false),
    array('user-agent-string', str_repeat('x', 1025), false),
);
$failed = 0;
foreach ($cases as $i => $c) {
    $problem = sip_profile_value_error($c[0], $c[1]);
    if (($problem === null) !== $c[2]) {
        $failed++;
        echo "FAIL setting $i: " . $c[0] . '=' . substr($c[1], 0, 60) . " was " . ($problem === null ? 'accepted' : "refused ($problem)") . "\n";
    }
}

$names = array(array('no-pbx', true), array('internal-ipv6', true), array("x\n", false), array('a b', false), array('../x', false), array('', false), array(5, false));
foreach ($names as $i => $c) {
    if (sip_profile_valid_name($c[0]) !== $c[1]) {
        $failed++;
        echo "FAIL name $i: " . json_encode($c[0]) . "\n";
    }
}

// field, expression, expected: true = stored, false = refused
$conditions = array(
    array('${from_user_exists}', '^true$', true),
    array('${toll_allow}', 'domestic', true),
    array('caller_id_number', '^(?<n>\d+)$', true),
    array('${from_user_exists}', '${system(id)}', false),
    array('${from_user_exists}', '^${other}$', false),       // expanded before it is compared
    array('${system(id)}', '^x$', false),
    array("\${from_user_exists}\n", '^true$', false),
    array('destination_number', '^1$', false),               // that is destination_pattern
    array('caller_id_number', 'a"b', false),
    array('caller_id_number', "a\nb", false),
    array('caller_id_number', '', false),
);
foreach ($conditions as $i => $c) {
    $got = outbound_route_extra_conditions((object) array('extra_conditions' => array((object) array('field' => $c[0], 'expression' => $c[1]))));
    if (is_array($got) !== $c[2]) {
        $failed++;
        echo "FAIL condition $i: " . $c[0] . '=' . $c[1] . " was " . (is_array($got) ? 'accepted' : "refused ($got)") . "\n";
    }
}
$total = count($cases) + count($names) + count($conditions);
echo ($total - $failed) . " of $total passed\n";
exit($failed ? 1 : 0);
