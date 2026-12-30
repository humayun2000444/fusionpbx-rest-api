<?php
/**
 * The Default Setting busy_announcement / outside_callers (type text): how a
 * caller from outside (through the carrier or an SBC) hears the busy
 * announcement.
 *
 *   php setting.php show                 the current value (and any Domain Setting overrides)
 *   php setting.php outside early        before answer: not billed; no voicemail = never answered
 *   php setting.php outside answer       answered first, then the message (the default when not set)
 *   php setting.php remove               delete the Default Setting (back to "answer")
 *
 * "early" needs the SBC in front of the PBX to pass the PBX's early media
 * through: yes on CCL (carriers reach the PBX directly), no on BTCL (sbc1
 * ignore_early_media). Internal callers always hear it before answer.
 *
 * The row is the one the GUI's Advanced -> Default Settings writes (category
 * busy_announcement, subcategory outside_callers, type text), so it can be
 * changed there too, and a Domain Setting of the same name overrides it for
 * one domain. The script reads it on every busy call: nothing to reload.
 *
 * FUSIONPBX_ROOT overrides the FusionPBX directory.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$fusionpbx_root = getenv('FUSIONPBX_ROOT');
if (!$fusionpbx_root) {
    $guess = dirname(__DIR__, 4);
    $fusionpbx_root = file_exists($guess . '/resources/require.php') ? $guess : '/var/www/fusionpbx';
}
chdir($fusionpbx_root);
set_include_path($fusionpbx_root);
if (empty($_SERVER['DOCUMENT_ROOT'])) {
    $_SERVER['DOCUMENT_ROOT'] = $fusionpbx_root;
}
require_once $fusionpbx_root . '/resources/require.php';

const BAS_CATEGORY = 'busy_announcement';
const BAS_SUBCATEGORY = 'outside_callers';
const BAS_NAME = 'text';
const BAS_DESCRIPTION = 'Busy announcement for callers from outside: early = before answer (not billed; needs an SBC that passes early media), answer = answered first (default)';

function bas_rows($database) {
    return $database->select(
        "select default_setting_uuid, default_setting_value, cast(default_setting_enabled as text) as enabled "
        . "from v_default_settings where default_setting_category = :c and default_setting_subcategory = :s "
        . "order by insert_date",
        array('c' => BAS_CATEGORY, 's' => BAS_SUBCATEGORY), 'all') ?: array();
}

function bas_show($database) {
    $rows = bas_rows($database);
    if (!$rows) {
        echo "outside_callers: not set -> answer (callers from outside are answered first)\n";
    }
    foreach ($rows as $r) {
        echo "outside_callers: " . $r['default_setting_value'] . "  (enabled " . $r['enabled'] . ", " . $r['default_setting_uuid'] . ")\n";
    }
    $domains = $database->select(
        "select d.domain_name, s.domain_setting_value, cast(s.domain_setting_enabled as text) as enabled "
        . "from v_domain_settings s join v_domains d on d.domain_uuid = s.domain_uuid "
        . "where s.domain_setting_category = :c and s.domain_setting_subcategory = :s order by 1",
        array('c' => BAS_CATEGORY, 's' => BAS_SUBCATEGORY), 'all') ?: array();
    foreach ($domains as $d) {
        echo "  domain override: " . $d['domain_name'] . " = " . $d['domain_setting_value'] . " (enabled " . $d['enabled'] . ")\n";
    }
}

$cmd = isset($argv[1]) ? $argv[1] : '';
$database = new database;

if ($cmd === 'show') {
    bas_show($database);
    exit(0);
}

if ($cmd === 'outside') {
    $value = isset($argv[2]) ? $argv[2] : '';
    if ($value !== 'early' && $value !== 'answer') {
        fwrite(STDERR, "usage: php " . basename(__FILE__) . " outside early|answer\n");
        exit(2);
    }
    $rows = bas_rows($database);
    if (count($rows) > 1) {
        fwrite(STDERR, "ABORT: " . count($rows) . " rows for busy_announcement/outside_callers; keep one in Advanced -> Default Settings first\n");
        bas_show($database);
        exit(1);
    }
    if ($rows && $rows[0]['default_setting_value'] === $value && $rows[0]['enabled'] === 'true') {
        echo "outside_callers: already $value\n";
        exit(0);
    }
    if ($rows) {
        $r = $database->execute(
            "update v_default_settings set default_setting_value = :v, default_setting_enabled = 'true', update_date = now() "
            . "where default_setting_uuid = :u",
            array('v' => $value, 'u' => $rows[0]['default_setting_uuid']));
    } else {
        $r = $database->execute(
            "insert into v_default_settings (default_setting_uuid, default_setting_category, default_setting_subcategory, "
            . "default_setting_name, default_setting_value, default_setting_order, default_setting_enabled, default_setting_description, insert_date) "
            . "values (:u, :c, :s, :n, :v, 0, 'true', :d, now())",
            array('u' => uuid(), 'c' => BAS_CATEGORY, 's' => BAS_SUBCATEGORY, 'n' => BAS_NAME, 'v' => $value, 'd' => BAS_DESCRIPTION));
    }
    if ($r === false) {
        fwrite(STDERR, "ABORT: writing the Default Setting failed\n");
        exit(1);
    }
    bas_show($database);
    exit(0);
}

if ($cmd === 'remove') {
    $rows = bas_rows($database);
    if (!$rows) { echo "outside_callers: not set\n"; exit(0); }
    foreach ($rows as $r) {
        $database->execute("delete from v_default_settings where default_setting_uuid = :u", array('u' => $r['default_setting_uuid']));
        echo "removed outside_callers = " . $r['default_setting_value'] . " (" . $r['default_setting_uuid'] . ")\n";
    }
    exit(0);
}

fwrite(STDERR, "usage: php " . basename(__FILE__) . " show | outside early|answer | remove\n");
exit(2);
