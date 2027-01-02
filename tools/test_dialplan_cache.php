<?php
/*
 * Does everybody who changes a dialplan row or an extension also clear FusionPBX's cached text of it, and in the way that is heard of?
 * See lib/dialplan_cache.php. Needs PHP only: no database, no FreeSWITCH.
 *
 *     php tools/test_dialplan_cache.php
 *
 * Exits 0 when every case passes, 1 otherwise.
 */
error_reporting(E_ALL);

/** FusionPBX's class: remembers what was to be cleared. */
class cache {
    static $cleared = array();
    function delete($key) { self::$cleared[] = $key; }
}

$root = dirname(__DIR__);
require_once "$root/lib/input_validation.php";
require_once "$root/lib/dialplan_cache.php";
require_once "$root/actions/boss-secretary-dialplan.php";
require_once "$root/actions/speed-dial-dialplan.php";

$failed = 0;
function check($what, $good) {
    global $failed;
    if (!$good) { $failed++; }
    echo ($good ? 'ok    ' : 'FAIL  ') . $what . "\n";
}

foreach (array('dialplan_cache_clear', 'clear_dialplan_cache', 'clear_speed_dial_cache') as $clears) {
    cache::$cleared = array();
    $clears('shop.example.com');
    $clears('../shop.example.com');
    $clears('*');
    $clears('');
    $clears(null);
    check("$clears clears the text of a domain, and nothing for what is no domain", cache::$cleared === array('dialplan:shop.example.com'));
}

/** A file together with the files of ours that it loads. */
function with_what_it_loads($file) {
    $text = file_get_contents($file);
    preg_match_all('~(?:require|include)_once\s*\(?\s*(?:__DIR__|dirname\(__FILE__\))\s*\.\s*[\'"]/([^\'"]+)[\'"]~', $text, $loads);
    foreach ($loads[1] as $loaded) { $text .= file_get_contents(dirname($file) . '/' . $loaded); }
    return $text;
}

$clears = '/dialplan_cache_clear\(|->delete\(\s*[\'"]dialplan:/';
foreach (glob("$root/actions/*.php") as $file) {
    $text = file_get_contents($file);
    if (!preg_match('/insert\s+into\s+v_dialplans\b|update\s+v_dialplans\b|delete\s+from\s+v_dialplans\b|\[[\'"]dialplans[\'"]\]/i', $text)) { continue; }
    // a helper leaves it to the action that loads it
    if (preg_match('/-helper\.php$/', $file)) { continue; }
    check(basename($file) . ' clears the text of what it changes', preg_match($clears, with_what_it_loads($file)) === 1);
}
foreach (glob("$root/actions/*.php") as $file) {
    $text = file_get_contents($file);
    if (strpos($text, '/var/cache/fusionpbx/dialplan.') === false) { continue; }
    check(basename($file) . ' does not only delete the file', preg_match($clears, $text) === 1);
}

// The same for what belongs to an extension: its login is cached too, and RouteSphere reads the settings again when it hears of it.
$clears = '/->delete\(\s*[\'"]directory:/';
foreach (glob("$root/actions/*.php") as $file) {
    $text = file_get_contents($file);
    if (!preg_match('/(?:insert\s+into|update|delete\s+from)\s+v_(?:extensions|extension_settings|follow_me|follow_me_destinations)\b|\[[\'"](?:extensions|extension_settings|follow_me|follow_me_destinations)[\'"]\]/i', $text)) { continue; }
    if (preg_match('/-helper\.php$/', $file)) { continue; }
    check(basename($file) . ' clears the login of what it changes', preg_match($clears, $text) === 1);
}

// The queues, their agents and who works where: FreeSWITCH reads all of them out of one cached text, whenever a queue is loaded again. With an
// old text the queue gets its old settings and agents back. An agent's status alone changes all day, and FreeSWITCH is told by a command.
foreach (glob("$root/actions/*.php") as $file) {
    $text = file_get_contents($file);
    if (!preg_match('/(?:insert\s+into|update|delete\s+from)\s+v_call_center_(?:queues|agents|tiers)\b/i', $text) || basename($file) === 'call-center-agent-set-status.php') { continue; }
    $cleared = strpos($text, "remove_config_from_cache('configuration:callcenter.conf')");
    $loaded = preg_match('/callcenter_config queue (?:re)?load /', $text, $command, PREG_OFFSET_CAPTURE) ? $command[0][1] : strlen($text);
    check(basename($file) . ' clears the text of the queues before one is loaded', $cleared !== false && $cleared < $loaded);
}

// An IVR menu inside another one: FreeSWITCH gets both in one text, which belongs to the outer one. 3 is inside 2, and 2 inside 1.
function uuid() { return '00000000-0000-4000-8000-00000000000f'; }
class database {
    static $inside = array();
    function execute($sql, $parameters = array()) {
        if (strpos($sql, 'UPDATE v_ivr_menus SET ivr_menu_parent_uuid') === 0 && $parameters['domain_uuid'] === uuid()) {
            self::$inside[$parameters['child_uuid']] = $parameters['parent_uuid'];
        }
        return true;
    }
    function select($sql, $parameters = array(), $type = 'all') {
        if (strpos($sql, 'SELECT ivr_menu_parent_uuid') === 0) { return array('ivr_menu_parent_uuid' => self::$inside[$parameters['u']] ?? null); }
        if (strpos($sql, 'FROM v_ivr_menus m') !== false) {
            return array('domain_uuid' => uuid(), 'domain_name' => 'shop.example.com', 'dialplan_uuid' => uuid(), 'ivr_menu_name' => 'a menu', 'ivr_menu_extension' => '700')
                + array_fill_keys(array('ivr_menu_greet_long', 'ivr_menu_greet_short', 'ivr_menu_invalid_sound', 'ivr_menu_exit_sound', 'ivr_menu_timeout', 'ivr_menu_exit_app',
                    'ivr_menu_exit_data', 'ivr_menu_direct_dial', 'ivr_menu_ringback', 'ivr_menu_cid_prefix', 'ivr_menu_enabled', 'ivr_menu_description', 'ivr_menu_confirm_attempts',
                    'ivr_menu_inter_digit_timeout', 'ivr_menu_max_failures', 'ivr_menu_max_timeouts', 'ivr_menu_digit_len', 'ivr_menu_language', 'ivr_menu_dialect', 'ivr_menu_voice'), '');
        }
        return null;
    }
}
require_once "$root/actions/ivr-update.php";
list($one, $two, $three) = array_map(function ($n) { return "00000000-0000-4000-8000-00000000000$n"; }, array(1, 2, 3));
function texts_cleared_by_a_change_of($menu, $options = null) {
    cache::$cleared = array();
    $answer = do_action((object) array_filter(array('ivr_menu_uuid' => $menu, 'description' => 'changed', 'options' => $options)));
    $of_menus = array_filter(cache::$cleared, function ($key) { return strpos($key, 'configuration:ivr.conf:') === 0; });
    sort($of_menus);
    return empty($answer['success']) ? json_encode($answer) : array_map(function ($key) { return substr($key, strlen('configuration:ivr.conf:')); }, $of_menus);
}
database::$inside = array($three => strtoupper($two), $two => $one);
check('a change of a menu inside others clears the text of each menu around it', texts_cleared_by_a_change_of($three) === array($one, $two, $three));
check('a change of the outer menu clears only its own text', texts_cleared_by_a_change_of($one) === array($one));
check('a key that leads to a menu inside clears the text of that one too', texts_cleared_by_a_change_of($two, array(array('digits' => '0', 'action' => 'menu-sub', 'param' => $three))) === array($one, $two, $three));
database::$inside = array();
texts_cleared_by_a_change_of($one, array(array('digits' => '0', 'action' => 'menu-sub', 'param' => $two)));
check('a key that leads to another menu puts that one inside', database::$inside === array($two => $one));
database::$inside = array($three => $two, $two => $one);
check('a menu around this one is not put inside it', ivr_sync_submenu_parents(new database, $three, uuid(), array(array('action' => 'menu-sub', 'param' => $one))) === array());
database::$inside = array($one => $two, $two => $one);
check('two menus that are inside each other do no harm', texts_cleared_by_a_change_of($one) === array($one, $one, $two));

echo $failed ? "$failed FAILED\n" : "all passed\n";
exit($failed ? 1 : 0);
