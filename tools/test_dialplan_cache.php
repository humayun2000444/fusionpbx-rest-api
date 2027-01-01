<?php
/*
 * Does everybody who changes a dialplan row also clear FusionPBX's cached text of it, and in the way that is heard of?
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

echo $failed ? "$failed FAILED\n" : "all passed\n";
exit($failed ? 1 : 0);
