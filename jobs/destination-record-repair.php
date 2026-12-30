<?php
/**
 * Make "Record Calls" on inbound routes actually record.
 *
 *   php destination-record-repair.php plan [--xml]       what would change (--xml: the XML after repair)
 *   php destination-record-repair.php apply <plan-id>    do it; refuses if the plan has changed since
 *   php destination-record-repair.php rollback <dir>     put every repaired route back
 *
 * Run as root: the backup goes to /var/backups/destination-record-repair-<time>/.
 *
 * Before 2026-11-23, destination-create.php / destination-update.php wrote the
 * record rows into v_dialplan_details only. FreeSWITCH runs v_dialplans.
 * dialplan_xml verbatim, which never had them, so a route saved through the
 * portal with "Record Calls" on recorded nothing at the route level (on BTCL:
 * 91 routes on 84 domains). The actions are fixed; this repairs what they
 * already wrote.
 *
 * Per route with destination_record = 'true' and no record_session in its XML:
 *  - dialplan_xml: the GUI's seven record rows (destination-helper.php,
 *    destination_record_xml) go in where the GUI puts them - after domain_name
 *    and any caller id / bridge preamble, before hold music, ringback and the
 *    routing action. Nothing else in the XML changes.
 *  - details: the old REST record rows (5, no inline flag, ${record_ext}) are
 *    replaced by the GUI's seven, at the same place in the order.
 *  - the dialplan cache for the route's context and number is cleared.
 * Routes that already record, or have recording off, are not touched.
 *
 * Skipped and reported, never changed: a route whose XML has no domain_name
 * line to anchor on (not the shape either the GUI or the API writes).
 *
 * What changes for callers: these numbers start recording at the route. When
 * the answering extension records too, there is still only one recording: the
 * global user_record dialplan starts its own only while ${record_path} is empty.
 *
 * FUSIONPBX_ROOT overrides the FusionPBX directory (for running a copy of this
 * file from outside app/rest_api/jobs).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$fusionpbx_root = getenv('FUSIONPBX_ROOT') ?: dirname(__DIR__, 3);
chdir($fusionpbx_root);
set_include_path($fusionpbx_root);
if (empty($_SERVER['DOCUMENT_ROOT'])) {
    $_SERVER['DOCUMENT_ROOT'] = $fusionpbx_root;
}
require_once $fusionpbx_root . '/resources/require.php';
require_once dirname(__DIR__) . '/actions/destination-helper.php';

/** detail rows the old REST code wrote for recording */
function drr_is_record_detail($r) {
    if ($r['dialplan_detail_tag'] !== 'action') { return false; }
    if ($r['dialplan_detail_type'] === 'record_session') { return true; }
    if ($r['dialplan_detail_type'] !== 'set') { return false; }
    return (bool) preg_match('/^(record_path|record_name|record_append|record_in_progress|record_stereo_swap|recording_follow_transfer)=/', (string) $r['dialplan_detail_data']);
}

function drr_routes($database) {
    $sql = "select d.destination_uuid, d.destination_number, d.destination_enabled, d.destination_context, "
         . "p.dialplan_uuid, p.dialplan_xml, p.dialplan_context, p.domain_uuid, dom.domain_name "
         . "from v_destinations d "
         . "join v_dialplans p on p.dialplan_uuid = d.dialplan_uuid "
         . "left join v_domains dom on dom.domain_uuid = d.domain_uuid "
         . "where d.destination_record = 'true' and coalesce(p.dialplan_xml, '') not like '%record_session%' "
         . "order by dom.domain_name, d.destination_number";
    return $database->select($sql, null, 'all') ?: array();
}

function drr_details($database, $uuid) {
    $rows = $database->select("select * from v_dialplan_details where dialplan_uuid = :u", array('u' => $uuid), 'all') ?: array();
    usort($rows, function ($a, $b) {
        $g = intval($a['dialplan_detail_group']) - intval($b['dialplan_detail_group']);
        if ($g !== 0) { return $g; }
        return intval($a['dialplan_detail_order']) - intval($b['dialplan_detail_order']);
    });
    return $rows;
}

/**
 * The XML with the GUI's record rows inserted, or null if there is nowhere to
 * anchor them. The GUI order is: call_direction, domain_uuid, domain_name,
 * provider_uuid, the bridge preamble, the caller id name prefix, then the
 * record rows - so skip past any of those that follow domain_name.
 */
function drr_new_xml($xml, $record_extension) {
    $lines = preg_split('/(?<=\n)/', $xml);
    $at = null;
    foreach ($lines as $i => $line) {
        if (preg_match('/<action application="set" data="domain_name=/', $line)) { $at = $i + 1; break; }
    }
    if ($at === null) { return null; }
    while (isset($lines[$at]) && preg_match('/<action application="set" data="(provider_uuid|presence_id|hangup_after_bridge|continue_on_fail|effective_caller_id_name)=/', $lines[$at])) {
        $at++;
    }
    array_splice($lines, $at, 0, array(destination_record_xml(true, $record_extension)));
    return implode('', $lines);
}

function drr_plan($database) {
    $ext = destination_record_extension();
    $plan = array(); $report = array();
    foreach (drr_routes($database) as $r) {
        $label = ($r['domain_name'] ?? '?') . ' / ' . $r['destination_number'] . ($r['destination_enabled'] === 'true' ? '' : ' (route disabled)');
        $new_xml = drr_new_xml((string) $r['dialplan_xml'], $ext);
        if ($new_xml === null) {
            $report[] = "  SKIP   $label: no domain_name line in its XML";
            continue;
        }
        $details = drr_details($database, $r['dialplan_uuid']);
        $old_rec = array_values(array_filter($details, 'drr_is_record_detail'));
        $report[] = "  REPAIR $label: add the 7 record rows to the XML; details " . count($old_rec) . " old record row(s) -> the GUI's 7";
        $plan[] = array('uuid' => $r['dialplan_uuid'], 'label' => $label, 'route' => $r,
                        'old_xml_md5' => md5((string) $r['dialplan_xml']), 'new_xml' => $new_xml,
                        'details' => $details, 'old_rec' => $old_rec);
    }
    return array($plan, $report, $ext);
}

function drr_plan_id($plan) {
    $key = array();
    foreach ($plan as $p) { $key[] = array($p['uuid'], $p['old_xml_md5'], count($p['old_rec'])); }
    return substr(sha1(json_encode($key)), 0, 12);
}

/** cache keys the destination actions clear, for both dialplan modes */
function drr_flush($routes) {
    if (!class_exists('cache')) { return; }
    $cache = new cache;
    $done = array();
    foreach ($routes as $r) {
        $ctx = $r['dialplan_context'] ?: ($r['destination_context'] ?: 'public');
        foreach (array("dialplan:$ctx", "dialplan:$ctx:" . $r['destination_number'], "dialplan:$ctx:+" . $r['destination_number']) as $k) {
            if (isset($done[$k])) { continue; }
            $cache->delete($k);
            $done[$k] = true;
        }
    }
}

function drr_sql_value($v) {
    if (is_bool($v)) { return $v ? 'true' : 'false'; }
    return $v;
}

function drr_apply($database, $plan_id) {
    list($plan, $report, $ext) = drr_plan($database);
    if (drr_plan_id($plan) !== $plan_id) {
        fwrite(STDERR, "ABORT: the plan is now " . drr_plan_id($plan) . ", not $plan_id. Run plan again and review it.\n");
        exit(1);
    }
    if (!$plan) { echo "nothing to do\n"; return 0; }

    $dir = '/var/backups/destination-record-repair-' . date('Ymd-His');
    if (!mkdir($dir, 0700, true)) { fwrite(STDERR, "cannot create $dir (run as root)\n"); exit(1); }
    $before = array();
    foreach ($plan as $p) {
        $before[$p['uuid']] = array(
            'dialplan' => $database->select("select * from v_dialplans where dialplan_uuid = :u", array('u' => $p['uuid']), 'row'),
            'details' => $database->select("select * from v_dialplan_details where dialplan_uuid = :u", array('u' => $p['uuid']), 'all') ?: array(),
        );
    }
    file_put_contents("$dir/before.json", json_encode($before, JSON_PRETTY_PRINT));
    file_put_contents("$dir/plan.txt", implode("\n", $report) . "\n");
    $journal = array('repaired' => array());
    echo "backup: $dir\n";

    $bad = 0;
    foreach ($plan as $p) {
        $u = $p['uuid'];
        $r = $p['route'];

        // details: the old record rows out, the GUI's seven in at the same place
        if ($p['old_rec']) {
            $start = intval($p['old_rec'][0]['dialplan_detail_order']);
            $group = intval($p['old_rec'][0]['dialplan_detail_group']);
            foreach ($p['old_rec'] as $old) {
                $database->execute("delete from v_dialplan_details where dialplan_detail_uuid = :d", array('d' => $old['dialplan_detail_uuid']));
            }
        } else {
            // none written: just after the last inline set/export row
            $start = 0; $group = 0;
            foreach ($p['details'] as $d) {
                if ($d['dialplan_detail_tag'] === 'action' && in_array($d['dialplan_detail_type'], array('set', 'export'), true)) {
                    $start = max($start, intval($d['dialplan_detail_order']) + 1);
                    $group = intval($d['dialplan_detail_group']);
                }
            }
        }
        $i = 0;
        foreach (destination_record_rows(true, $ext, 'details') as $row) {
            $database->execute(
                "insert into v_dialplan_details (dialplan_detail_uuid, domain_uuid, dialplan_uuid, dialplan_detail_tag, "
                . "dialplan_detail_type, dialplan_detail_data, dialplan_detail_inline, dialplan_detail_group, "
                . "dialplan_detail_order, dialplan_detail_enabled, insert_date) values "
                . "(:id, :dom, :u, 'action', :type, :data, :inline, :grp, :ord, 'true', now())",
                array('id' => uuid(), 'dom' => $r['domain_uuid'], 'u' => $u, 'type' => $row[0], 'data' => $row[1],
                      'inline' => $row[2], 'grp' => $group, 'ord' => $start + $i));
            $i++;
        }

        // the XML, only if nobody changed it since the plan was made
        $database->execute("update v_dialplans set dialplan_xml = :x, update_date = now() where dialplan_uuid = :u and md5(coalesce(dialplan_xml, '')) = :s",
            array('x' => $p['new_xml'], 'u' => $u, 's' => $p['old_xml_md5']));

        $journal['repaired'][] = $u;
        file_put_contents("$dir/journal.json", json_encode($journal, JSON_PRETTY_PRINT));

        // check what landed rather than trusting the calls above
        $xml = (string) $database->select("select dialplan_xml from v_dialplans where dialplan_uuid = :u", array('u' => $u), 'column');
        $rec_rows = count(array_filter(drr_details($database, $u), 'drr_is_record_detail'));
        $problems = array();
        if (strpos($xml, '<action application="record_session"') === false) { $problems[] = 'no record_session in the XML'; }
        if ($rec_rows !== 7) { $problems[] = "$rec_rows record detail rows, not 7"; }
        if ($problems) { $bad++; }
        echo sprintf("  %-7s %s%s\n", $problems ? 'FAILED' : 'ok', $p['label'], $problems ? '  [' . implode('; ', $problems) . ']' : '');
    }
    drr_flush(array_column($plan, 'route'));
    echo "repaired " . (count($plan) - $bad) . " of " . count($plan) . ($bad ? " - see FAILED above" : "") . "\n";
    echo "undo: php " . __FILE__ . " rollback $dir\n";
    return $bad ? 1 : 0;
}

function drr_rollback($database, $dir) {
    $before = json_decode((string) @file_get_contents("$dir/before.json"), true);
    $journal = json_decode((string) @file_get_contents("$dir/journal.json"), true);
    if (!is_array($before) || !is_array($journal)) { fwrite(STDERR, "no usable backup in $dir\n"); exit(1); }
    $routes = array();
    foreach ($journal['repaired'] as $u) {
        if (!isset($before[$u])) { continue; }
        $snap = $before[$u];
        $database->execute("delete from v_dialplan_details where dialplan_uuid = :u", array('u' => $u));
        foreach ($snap['details'] as $row) {
            $cols = array_keys($row);
            $params = array();
            foreach ($row as $k => $v) { $params[$k] = drr_sql_value($v); }
            $database->execute("insert into v_dialplan_details (" . implode(', ', $cols) . ") values (:" . implode(', :', $cols) . ")", $params);
        }
        $database->execute("update v_dialplans set dialplan_xml = :x, update_date = :d where dialplan_uuid = :u",
            array('x' => $snap['dialplan']['dialplan_xml'], 'd' => $snap['dialplan']['update_date'], 'u' => $u));
        $routes[] = array('dialplan_context' => $snap['dialplan']['dialplan_context'], 'destination_context' => '',
                          'destination_number' => $snap['dialplan']['dialplan_number']);
        echo "  restored " . $snap['dialplan']['dialplan_context'] . " / " . $snap['dialplan']['dialplan_name'] . "\n";
    }
    drr_flush($routes);
    echo "rolled back " . count($routes) . " route(s) from $dir\n";
}

$database = new database;
switch ($argv[1] ?? '') {
    case 'plan':
        list($plan, $report, $ext) = drr_plan($database);
        echo implode("\n", $report) . ($report ? "\n" : '');
        if (in_array('--xml', $argv, true)) {
            foreach ($plan as $p) { echo "\n--- XML after repair: {$p['label']}\n{$p['new_xml']}\n"; }
        }
        echo "record extension: $ext\n";
        echo "plan " . drr_plan_id($plan) . ": " . count($plan) . " to repair. Apply with: php " . __FILE__ . " apply " . drr_plan_id($plan) . "\n";
        break;
    case 'apply':
        if (empty($argv[2])) { fwrite(STDERR, "usage: apply <plan-id>\n"); exit(2); }
        exit(drr_apply($database, $argv[2]));
    case 'rollback':
        if (empty($argv[2])) { fwrite(STDERR, "usage: rollback <backup-dir>\n"); exit(2); }
        drr_rollback($database, rtrim($argv[2], '/'));
        break;
    default:
        fwrite(STDERR, "usage: php destination-record-repair.php plan [--xml] | apply <plan-id> | rollback <backup-dir>\n");
        exit(2);
}
