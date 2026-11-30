<?php
/**
 * The global dialplan "busy_announcement" (order 885, just before
 * local_extension at 890).
 *
 *   php dialplan.php plan       what apply would do; changes nothing
 *   php dialplan.php apply      add the dialplan (refuses if one exists that differs)
 *   php dialplan.php rollback   remove it
 *
 * It runs scripts/app/busy_announcement/index.lua (install.sh puts it there)
 * only for calls to an extension that has the Extension Setting
 * busy_announcement (type variable). For every other call it matches
 * nothing and the call goes on to local_extension exactly as before.
 *
 * Written the way FusionPBX stores a global dialplan: one v_dialplans row
 * (domain_uuid NULL, context global) whose dialplan_xml FreeSWITCH runs, and
 * the v_dialplan_details rows the GUI's editor builds that same XML from, so
 * saving it in Dialplan Manager changes nothing. The dialplan cache is
 * cleared the way the GUI's dialplan_edit.php does for a global dialplan
 * (dialplan:*).
 *
 * FUSIONPBX_ROOT overrides the FusionPBX directory.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

// run from the repo copy (e.g. /tmp/rest_api-src/jobs/busy-announcement):
// sync-rest-api.sh does not deploy jobs/ subfolders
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

const BA_APP_UUID = '5b0d6a2e-7c41-4f3e-9a8d-2e6f1c0b9a37';
const BA_NAME = 'busy_announcement';
const BA_ORDER = 885;
const BA_DESCRIPTION = 'Callers to an extension that is already on a call hear a message, then voicemail (Extension Setting busy_announcement)';

/** the detail rows, in the GUI's terms: tag, type (field / application), data (expression / data), break, inline, group, order */
function ba_details() {
    return array(
        array('condition', '${user_exists}', '^true$', null, null, 0, 10),
        array('action', 'set', 'busy_announcement=${user_data ${destination_number}@${domain_name} var busy_announcement}', null, 'true', 0, 20),
        array('condition', '${busy_announcement}', '^.+$', null, null, 1, 30),
        array('action', 'lua', 'app.lua busy_announcement', null, null, 1, 40),
    );
}

/** the XML the GUI's dialplan class builds from those rows */
function ba_xml($dialplan_uuid) {
    $x = '<extension name="' . BA_NAME . '" continue="true" uuid="' . $dialplan_uuid . '">' . "\n";
    $open = null;
    foreach (ba_details() as $d) {
        list($tag, $type, $data, $break, $inline, $group) = $d;
        if ($tag === 'condition') {
            if ($open !== null) { $x .= "\t</condition>\n"; }
            $x .= "\t<condition field=\"" . htmlspecialchars($type) . "\" expression=\"" . htmlspecialchars($data) . "\""
                . ($break ? " break=\"$break\"" : '') . ">\n";
            $open = $group;
        } else {
            $x .= "\t\t<action application=\"" . htmlspecialchars($type) . "\" data=\"" . htmlspecialchars($data) . "\""
                . ($inline ? " inline=\"$inline\"" : '') . "/>\n";
        }
    }
    if ($open !== null) { $x .= "\t</condition>\n"; }
    return $x . "</extension>\n";
}

function ba_existing($database) {
    return $database->select(
        "select dialplan_uuid, dialplan_name, dialplan_order, dialplan_enabled, dialplan_xml from v_dialplans "
        . "where domain_uuid is null and (app_uuid = :a or dialplan_name = :n)",
        array('a' => BA_APP_UUID, 'n' => BA_NAME), 'all') ?: array();
}

function ba_flush() {
    if (class_exists('cache')) {
        $cache = new cache;
        $cache->delete("dialplan:*");
    }
}

function ba_lua_installed() {
    $dir = '/usr/share/freeswitch/scripts';
    $row = (new database)->select("select default_setting_value from v_default_settings where default_setting_category = 'switch' "
        . "and default_setting_subcategory = 'scripts' and default_setting_enabled = 'true' limit 1", null, 'row');
    if (!empty($row['default_setting_value'])) { $dir = rtrim($row['default_setting_value'], '/'); }
    return file_exists($dir . '/app/busy_announcement/index.lua') ? $dir . '/app/busy_announcement/index.lua' : null;
}

$cmd = isset($argv[1]) ? $argv[1] : '';
$database = new database;
$existing = ba_existing($database);

if ($cmd === 'plan' || $cmd === 'apply') {
    $lua = ba_lua_installed();
    echo "script:   " . ($lua ? $lua : "NOT INSTALLED (run install.sh first)") . "\n";

    if ($existing) {
        foreach ($existing as $e) {
            $same = ($e['dialplan_xml'] === ba_xml($e['dialplan_uuid']));
            echo "dialplan: present  " . $e['dialplan_uuid'] . "  order " . $e['dialplan_order'] . "  enabled " . $e['dialplan_enabled']
                . ($same ? "  (as this job writes it)" : "  (DIFFERS from what this job writes)") . "\n";
        }
        if ($cmd === 'apply') {
            $ok = count($existing) === 1 && $existing[0]['dialplan_xml'] === ba_xml($existing[0]['dialplan_uuid']);
            echo $ok ? "nothing to do\n" : "ABORT: a busy_announcement dialplan already exists and differs; look at it in Dialplan Manager or roll it back first\n";
            exit($ok ? 0 : 1);
        }
        exit(0);
    }

    $uuid = uuid();
    echo "dialplan: absent; apply adds global '" . BA_NAME . "' at order " . BA_ORDER . ":\n\n" . ba_xml($uuid) . "\n";
    if ($cmd === 'plan') { exit(0); }
    if (!$lua) {
        fwrite(STDERR, "ABORT: install the script first (install.sh), so no call reaches a dialplan without it\n");
        exit(1);
    }

    // details first, the dialplan row last: FreeSWITCH reads only v_dialplans,
    // so nothing runs until the row is complete
    foreach (ba_details() as $d) {
        list($tag, $type, $data, $break, $inline, $group, $order) = $d;
        $r = $database->execute(
            "insert into v_dialplan_details (domain_uuid, dialplan_uuid, dialplan_detail_uuid, dialplan_detail_tag, dialplan_detail_type, "
            . "dialplan_detail_data, dialplan_detail_break, dialplan_detail_inline, dialplan_detail_group, dialplan_detail_order, "
            . "dialplan_detail_enabled, insert_date) values (null, :u, :du, :tag, :type, :data, :brk, :inl, :grp, :ord, true, now())",
            array('u' => $uuid, 'du' => uuid(), 'tag' => $tag, 'type' => $type, 'data' => $data, 'brk' => $break,
                  'inl' => $inline, 'grp' => $group, 'ord' => $order));
        if ($r === false) {
            fwrite(STDERR, "ABORT: inserting a detail row failed; removing what was written\n");
            $database->execute("delete from v_dialplan_details where dialplan_uuid = :u", array('u' => $uuid));
            exit(1);
        }
    }
    $r = $database->execute(
        "insert into v_dialplans (dialplan_uuid, domain_uuid, app_uuid, hostname, dialplan_context, dialplan_name, dialplan_number, "
        . "dialplan_destination, dialplan_continue, dialplan_xml, dialplan_order, dialplan_enabled, dialplan_description, insert_date, update_date) "
        . "values (:u, null, :a, null, 'global', :n, null, null, 'true', :x, :o, 'true', :desc, now(), now())",
        array('u' => $uuid, 'a' => BA_APP_UUID, 'n' => BA_NAME, 'x' => ba_xml($uuid), 'o' => BA_ORDER, 'desc' => BA_DESCRIPTION));
    if ($r === false) {
        fwrite(STDERR, "ABORT: inserting the dialplan failed; removing the detail rows\n");
        $database->execute("delete from v_dialplan_details where dialplan_uuid = :u", array('u' => $uuid));
        exit(1);
    }
    ba_flush();

    $check = ba_existing($database);
    $ok = count($check) === 1 && $check[0]['dialplan_xml'] === ba_xml($uuid);
    echo $ok ? "added $uuid; dialplan cache cleared\n" : "WARNING: re-read does not match what was written\n";
    exit($ok ? 0 : 1);
}

if ($cmd === 'rollback') {
    if (!$existing) { echo "nothing to remove\n"; exit(0); }
    foreach ($existing as $e) {
        // the row first, so FreeSWITCH stops running it before its details go
        $database->execute("delete from v_dialplans where dialplan_uuid = :u", array('u' => $e['dialplan_uuid']));
        $database->execute("delete from v_dialplan_details where dialplan_uuid = :u", array('u' => $e['dialplan_uuid']));
        echo "removed " . $e['dialplan_uuid'] . "\n";
    }
    ba_flush();
    echo "dialplan cache cleared\n";
    exit(0);
}

fwrite(STDERR, "usage: php " . basename(__FILE__) . " plan | apply | rollback\n");
exit(2);
