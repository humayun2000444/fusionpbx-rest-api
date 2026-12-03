<?php

// Shared dialplan generation for boss-secretary feature
// Included by create, update, and mode PHP actions

define('BOSS_SEC_APP_UUID', 'b0555ec4-e7a4-4000-b055-000000000001');

function clear_dialplan_cache($domain_name) {
    // the name comes from the database and becomes part of a file path: only a plain domain name
    if (!rest_is_domain_name($domain_name)) {
        return;
    }
    $cache_file = '/var/cache/fusionpbx/dialplan.' . $domain_name;
    if (file_exists($cache_file)) {
        @unlink($cache_file);
    }
}

/**
 * Why $value may not be stored in column $column of v_boss_secretary, or null
 * when it may. The extensions, VIP numbers and caller ID prefix are written into
 * the pair's dialplan XML and the busy-check lua's command line, where
 * FreeSWITCH expands ${...} when the call runs - ${system(...)} runs a command
 * (2026-12 incident). Columns not listed here are not checked.
 */
function bs_value_error($column, $value) {
    switch ($column) {
        case 'boss_extension':
        case 'secretary_extension':
            return rest_is_extension($value) ? null : "expected an extension number";
        case 'boss_name':
        case 'secretary_name':
            return ($value === null || $value === '' || rest_is_quotable_text($value, 128)) ? null
                : "at most 128 characters, without quotes, braces or backslashes";
        case 'mode':
            return in_array($value, array('filter_all', 'vip_only', 'off'), true) ? null
                : "expected filter_all, vip_only or off";
        case 'vip_list':
            $list = $value === null ? '' : rest_str($value);
            if ($list === null) return "expected comma-separated numbers";
            foreach (explode(',', $list) as $item) {
                $item = trim($item);
                if ($item !== '' && !rest_is_caller_id_number($item) && !rest_is_extension($item)) {
                    return "expected comma-separated numbers";
                }
            }
            return null;
        case 'cid_prefix':
            // empty = no prefix; it also goes into the lua argv, spaces and all
            if ($value === null || $value === '') return null;
            return (rest_is_quotable_text($value, 64) && rest_dialplan_data_error($value) === null
                && strpos((string) $value, ',') === false) ? null
                : "at most 64 characters, without quotes, braces or commas";
    }
    return null;
}

/**
 * Writes the pair's dialplan. Returns false, writing nothing, when a value it
 * would write is not valid (a row stored before these were checked); true when
 * the dialplan was written.
 */
function generate_boss_secretary_dialplan($database, $dialplan_uuid, $domain_uuid, $domain_name,
    $boss_ext, $secretary_ext, $mode, $vip_list, $ring_timeout, $cid_prefix, $boss_name) {

    if (!rest_is_domain_name($domain_name)
        || bs_value_error('boss_extension', $boss_ext) !== null
        || bs_value_error('secretary_extension', $secretary_ext) !== null
        || bs_value_error('vip_list', $vip_list) !== null
        || bs_value_error('cid_prefix', $cid_prefix) !== null) {
        return false;
    }
    $ring_timeout = (int) $ring_timeout;

    // XML-escaped forms of what is written below; the boss extension also
    // regex-quoted for the expressions, so it only ever matches itself
    $x_boss = rest_xml($boss_ext);
    $x_boss_re = rest_xml(preg_quote((string) $boss_ext, '/'));
    $x_secretary = rest_xml($secretary_ext);
    $x_domain = rest_xml($domain_name);
    $x_prefix = rest_xml($cid_prefix);

    // Build dialplan XML as multiple extensions
    $xml = '';

    // Extension 1: VIP bypass (if VIP list exists)
    if (!empty($vip_list) && $mode !== 'off') {
        $vip_numbers = array_filter(array_map('trim', explode(',', $vip_list)));
        if (!empty($vip_numbers)) {
            $vip_regex = '^(' . implode('|', array_map(function($n) { return preg_quote($n, '/'); }, $vip_numbers)) . ')$';
            $xml .= '<extension name="Boss-Secretary VIP: ' . $x_boss . '" continue="true">' . "\n";
            $xml .= '	<condition field="destination_number" expression="^' . $x_boss_re . '$"/>' . "\n";
            $xml .= '	<condition field="caller_id_number" expression="' . rest_xml($vip_regex) . '">' . "\n";
            $xml .= '		<action application="set" data="boss_secretary_screened=true" inline="true"/>' . "\n";
            $xml .= '	</condition>' . "\n";
            $xml .= '</extension>' . "\n";
        }
    }

    if ($mode !== 'off') {
        // Extension 2: Screened call - Lua checks busy + bridges or routes back
        $xml .= '<extension name="Boss-Secretary Bridge: ' . $x_boss . '" continue="false">' . "\n";
        $xml .= '	<condition field="destination_number" expression="^' . $x_boss_re . '$"/>' . "\n";
        $xml .= '	<condition field="${boss_secretary_screened}" expression="^true$">' . "\n";
        // Lua checks busy and either bridges to boss or transfers back to secretary
        $xml .= '		<action application="lua" data="boss-secretary-busy-check.lua ' . $x_boss . ' ' . $x_domain . ' ' . $x_secretary . ' ' . $x_prefix . '"/>' . "\n";
        $xml .= '	</condition>' . "\n";
        $xml .= '</extension>' . "\n";

        // Extension 4: First time call - route to secretary
        $xml .= '<extension name="Boss-Secretary: ' . $x_boss . '" continue="false" uuid="' . rest_xml($dialplan_uuid) . '">' . "\n";
        $xml .= '	<condition field="destination_number" expression="^' . $x_boss_re . '$">' . "\n";
        $xml .= '		<action application="export" data="boss_secretary_screened=true"/>' . "\n";
        $xml .= '		<action application="set" data="effective_caller_id_name=' . $x_prefix . '${caller_id_name}"/>' . "\n";
        $xml .= '		<action application="set" data="call_timeout=' . $ring_timeout . '"/>' . "\n";
        $xml .= '		<action application="transfer" data="' . $x_secretary . ' XML ' . $x_domain . '"/>' . "\n";
        $xml .= '	</condition>' . "\n";
        $xml .= '</extension>';
    }

    // Insert dialplan entry WITH dialplan_xml
    $sql = "INSERT INTO v_dialplans (
        dialplan_uuid, domain_uuid, app_uuid, dialplan_name, dialplan_number,
        dialplan_context, dialplan_continue, dialplan_order, dialplan_enabled,
        dialplan_description, dialplan_xml, insert_date
    ) VALUES (
        :uuid, :domain, :app_uuid, :name, :number,
        :context, 'false', '295', 'true',
        :desc, :xml, NOW()
    )";
    $database->execute($sql, array(
        "uuid" => $dialplan_uuid, "domain" => $domain_uuid,
        "app_uuid" => BOSS_SEC_APP_UUID,
        "name" => "Boss-Secretary: $boss_ext",
        "number" => $boss_ext,
        "context" => $domain_name,
        "desc" => "Boss-Secretary filter for extension $boss_ext" . ($boss_name ? " ($boss_name)" : ""),
        "xml" => $xml
    ));

    // Also store details for our own API reference
    $group = 100;
    if (!empty($vip_list) && $mode !== 'off') {
        $vip_numbers = array_filter(array_map('trim', explode(',', $vip_list)));
        if (!empty($vip_numbers)) {
            $vip_regex = '^(' . implode('|', array_map(function($n) { return preg_quote($n, '/'); }, $vip_numbers)) . ')$';
            bs_insert_detail($database, $domain_uuid, $dialplan_uuid, 'condition', 'destination_number', '^' . $boss_ext . '$', 10, $group);
            bs_insert_detail($database, $domain_uuid, $dialplan_uuid, 'condition', 'caller_id_number', $vip_regex, 20, $group);
            bs_insert_detail($database, $domain_uuid, $dialplan_uuid, 'action', 'transfer', "$boss_ext XML $domain_name", 30, $group);
            $group += 10;
        }
    }
    if ($mode !== 'off') {
        bs_insert_detail($database, $domain_uuid, $dialplan_uuid, 'condition', 'destination_number', '^' . $boss_ext . '$', 10, $group);
        bs_insert_detail($database, $domain_uuid, $dialplan_uuid, 'action', 'set', "effective_caller_id_name=${cid_prefix}\${caller_id_name}", 20, $group);
        bs_insert_detail($database, $domain_uuid, $dialplan_uuid, 'action', 'set', "call_timeout=$ring_timeout", 30, $group);
        bs_insert_detail($database, $domain_uuid, $dialplan_uuid, 'action', 'transfer', "$secretary_ext XML $domain_name", 40, $group);
    }
    return true;
}

function bs_insert_detail($database, $domain_uuid, $dialplan_uuid, $tag, $type, $data, $order, $group) {
    $sql = "INSERT INTO v_dialplan_details (
        dialplan_detail_uuid, domain_uuid, dialplan_uuid,
        dialplan_detail_tag, dialplan_detail_type, dialplan_detail_data,
        dialplan_detail_order, dialplan_detail_group
    ) VALUES (:uuid, :domain, :dialplan, :tag, :type, :data, :order, :group)";
    $database->execute($sql, array(
        "uuid" => uuid(), "domain" => $domain_uuid, "dialplan" => $dialplan_uuid,
        "tag" => $tag, "type" => $type, "data" => $data, "order" => $order, "group" => $group
    ));
}
