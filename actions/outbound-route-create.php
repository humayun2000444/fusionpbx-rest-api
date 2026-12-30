<?php
require_once __DIR__ . '/outbound-route-conditions-helper.php';

$required_params = array("dialplan_name", "gateway_uuid", "destination_pattern");

function do_action($body) {
    global $domain_uuid;

    // Outbound routes app_uuid
    $outbound_app_uuid = '8c914ec3-9fc0-8ab5-4cda-6c9288bdc9a3';

    // Every value below is written into the dialplan XML - continue="..." as is -
    // or into action data and condition expressions, which FreeSWITCH expands when
    // the call runs (${system(...)} runs a command). The route is written in
    // several steps, so all of it is checked first (2026-12 incident).
    $dialplan_continue = isset($body->dialplan_continue) ? $body->dialplan_continue : "false";
    if (is_bool($dialplan_continue)) {
        $dialplan_continue = $dialplan_continue ? "true" : "false";
    }
    if ($dialplan_continue !== "true" && $dialplan_continue !== "false") {
        return rest_invalid("dialplan_continue", "expected true or false");
    }
    if (!rest_is_uuid($body->gateway_uuid)) {
        return rest_invalid("gateway_uuid");
    }
    // a regex for the condition: no control characters and no ${api(...)} call
    if (($why = rest_dialplan_data_error($body->destination_pattern)) !== null) {
        return rest_invalid("destination_pattern", $why);
    }
    // FreeSWITCH expands variables in condition expressions too: no ${ at all in a pattern
    if (strpos((string) $body->destination_pattern, '${') !== false) {
        return rest_invalid("destination_pattern", "no \${...} in a pattern");
    }
    if (isset($body->context) && $body->context !== '' && !rest_is_context($body->context)) {
        return rest_invalid("context");
    }
    if (isset($body->dialplan_order) && !preg_match('/\A[0-9]{1,9}\z/', (string) rest_str($body->dialplan_order))) {
        return rest_invalid("dialplan_order", "expected a number");
    }
    if (isset($body->prefix) && $body->prefix !== '' && !preg_match('/\A[0-9+*#]{1,16}\z/', (string) rest_str($body->prefix))) {
        return rest_invalid("prefix", "digits, +, * and # only");
    }
    // like "$1", "880$1" or "$1$2": no braces, so no ${...}
    foreach (array("bridge_suffix", "callee_id_number") as $field) {
        if (isset($body->$field) && $body->$field !== '' && !preg_match('/\A[0-9A-Za-z+*#$_.-]{1,64}\z/', (string) rest_str($body->$field))) {
            return rest_invalid($field, 'digits, letters, $n captures and + * # _ . - only');
        }
    }
    if (isset($body->continue_on_fail) && $body->continue_on_fail !== '' && !preg_match('/\A[0-9A-Za-z_,]{1,255}\z/', (string) rest_str($body->continue_on_fail))) {
        return rest_invalid("continue_on_fail", "expected comma-separated causes");
    }
    // the expression of a ${toll_allow} condition: one of the toll classes
    if (isset($body->toll_allow_type) && !in_array($body->toll_allow_type, array("", "domestic", "international", "local"), true)) {
        return rest_invalid("toll_allow_type", "expected domestic, international, local or empty");
    }

    $extra_conditions = outbound_route_extra_conditions($body);
    if (is_string($extra_conditions)) {
        return rest_invalid("extra_conditions", $extra_conditions);
    }

    // Get domain_uuid - use provided or global
    $route_domain_uuid = isset($body->domain_uuid) ? $body->domain_uuid : $domain_uuid;

    // Get context - use provided or get from domain
    $context = isset($body->context) ? $body->context : null;
    if(!$context && $route_domain_uuid) {
        $sql = "SELECT domain_name FROM v_domains WHERE domain_uuid = :domain_uuid";
        $parameters = array("domain_uuid" => $route_domain_uuid);
        $database = new database;
        $domain = $database->select($sql, $parameters, "row");
        $context = $domain ? $domain["domain_name"] : "public";
        unset($parameters);
    }
    if(!$context) {
        $context = "public";
    }

    // Verify gateway exists
    $sql = "SELECT gateway_uuid, gateway FROM v_gateways WHERE gateway_uuid = :gateway_uuid";
    $parameters = array("gateway_uuid" => $body->gateway_uuid);
    $database = new database;
    $gateway = $database->select($sql, $parameters, "row");

    if(!$gateway) {
        return array("error" => "Gateway not found");
    }
    unset($parameters);

    // Get order - default to 100 or use provided
    $dialplan_order = isset($body->dialplan_order) ? $body->dialplan_order : 100;

    // Get prefix - optional
    $prefix = isset($body->prefix) ? $body->prefix : "";

    // Build bridge data
    // Optional overrides for routes that are not "send capture group 1 as dialled":
    //   bridge_suffix        what follows sofia/gateway/<uuid>/   (default: <prefix>$1)
    //   callee_id_number     value for callee_id_number           (default: $1)
    //   skip_call_direction  true = do not add the companion call_direction-outbound
    //                        dialplan (the domain already has one for that pattern
    //                        family, e.g. short-code and landline routes)
    // The international route needs these: pattern ^(00|\+)(\d+)$ with bridge $2
    // strips the 00/+ before the gateway while callee_id_number $1$2 keeps the
    // dialled form in CDRs.
    $bridge_suffix = (isset($body->bridge_suffix) && $body->bridge_suffix !== '') ? $body->bridge_suffix : $prefix . "\$1";
    $bridge_data = "sofia/gateway/" . $body->gateway_uuid . "/" . $bridge_suffix;
    $callee_id_number = (isset($body->callee_id_number) && $body->callee_id_number !== '') ? $body->callee_id_number : "\$1";
    $skip_call_direction = isset($body->skip_call_direction) && filter_var($body->skip_call_direction, FILTER_VALIDATE_BOOLEAN);

    // Get enabled status
    $dialplan_enabled = isset($body->dialplan_enabled) ? $body->dialplan_enabled : "true";

    // Get description
    $dialplan_description = isset($body->dialplan_description) ? $body->dialplan_description : null;

    // Detect toll_allow type from destination pattern or explicit parameter
    // Domestic: 11-digit (starts with 0) or 13-digit (starts with 880)
    // International: starts with 00 or +, variable length
    $toll_allow_type = null;
    if (isset($body->toll_allow_type)) {
        $toll_allow_type = $body->toll_allow_type;
    } else {
        $pattern = $body->destination_pattern;
        if (preg_match('/\^0|880|d\{11\}|d\{13\}|\{11\}|\{13\}/', $pattern)) {
            $toll_allow_type = 'domestic';
        } elseif (preg_match('/00|\\\\?\+/', $pattern)) {
            $toll_allow_type = 'international';
        }
    }

    // ========================================
    // DIALPLAN 1: call_direction-outbound (order 22)
    // ========================================
    $dialplan_uuid_1 = null;
    if (!$skip_call_direction) {
    $dialplan_uuid_1 = uuid();

    $sql = "INSERT INTO v_dialplans (dialplan_uuid, domain_uuid, app_uuid, dialplan_name,
            dialplan_number, dialplan_context, dialplan_continue, dialplan_order,
            dialplan_enabled, dialplan_description, insert_date)
            VALUES (:dialplan_uuid, :domain_uuid, :app_uuid, :dialplan_name,
            :dialplan_number, :dialplan_context, :dialplan_continue, :dialplan_order,
            :dialplan_enabled, :dialplan_description, NOW())";

    $parameters = array();
    $parameters["dialplan_uuid"] = $dialplan_uuid_1;
    $parameters["domain_uuid"] = $route_domain_uuid;
    $parameters["app_uuid"] = $outbound_app_uuid;
    $parameters["dialplan_name"] = "call_direction-outbound";
    $parameters["dialplan_number"] = null;
    $parameters["dialplan_context"] = $context;
    $parameters["dialplan_continue"] = "true";  // IMPORTANT: continue to next dialplan
    $parameters["dialplan_order"] = 22;
    $parameters["dialplan_enabled"] = $dialplan_enabled;
    $parameters["dialplan_description"] = $dialplan_description;

    $database = new database;
    $database->execute($sql, $parameters);
    unset($parameters);

    // Insert details for call_direction-outbound
    $detail_order = 0;

    // Condition: user_exists = false
    insert_detail($dialplan_uuid_1, $route_domain_uuid, 'condition', '${user_exists}', 'false', 0, $detail_order += 10);

    // Condition: call_direction = ^$ (empty)
    insert_detail($dialplan_uuid_1, $route_domain_uuid, 'condition', '${call_direction}', '^$', 0, $detail_order += 10);

    // Condition: destination_number pattern
    insert_detail($dialplan_uuid_1, $route_domain_uuid, 'condition', 'destination_number', $body->destination_pattern, 0, $detail_order += 10);

    // Action: export call_direction=outbound (inline)
    insert_detail_inline($dialplan_uuid_1, $route_domain_uuid, 'action', 'export', 'call_direction=outbound', 0, $detail_order += 10, 'true');
    } // end !skip_call_direction

    // ========================================
    // DIALPLAN 2: The actual route (order from request)
    // ========================================
    $dialplan_uuid_2 = uuid();

    $sql = "INSERT INTO v_dialplans (dialplan_uuid, domain_uuid, app_uuid, dialplan_name,
            dialplan_number, dialplan_context, dialplan_continue, dialplan_order,
            dialplan_enabled, dialplan_description, insert_date)
            VALUES (:dialplan_uuid, :domain_uuid, :app_uuid, :dialplan_name,
            :dialplan_number, :dialplan_context, :dialplan_continue, :dialplan_order,
            :dialplan_enabled, :dialplan_description, NOW())";

    $parameters = array();
    $parameters["dialplan_uuid"] = $dialplan_uuid_2;
    $parameters["domain_uuid"] = $route_domain_uuid;
    $parameters["app_uuid"] = $outbound_app_uuid;
    $parameters["dialplan_name"] = $body->dialplan_name;
    $parameters["dialplan_number"] = isset($body->dialplan_number) ? $body->dialplan_number : null;
    $parameters["dialplan_context"] = $context;
    $parameters["dialplan_continue"] = $dialplan_continue;
    $parameters["dialplan_order"] = $dialplan_order;
    $parameters["dialplan_enabled"] = $dialplan_enabled;
    $parameters["dialplan_description"] = $dialplan_description;

    $database = new database;
    $database->execute($sql, $parameters);
    unset($parameters);

    // Insert details for the actual route
    $detail_order = 0;

    // Condition: user_exists = false
    insert_detail($dialplan_uuid_2, $route_domain_uuid, 'condition', '${user_exists}', 'false', 0, $detail_order += 10);
    // extra conditions (extra_conditions), right after user_exists
    outbound_route_put_conditions($dialplan_uuid_2, $route_domain_uuid, $extra_conditions);

    // Condition: toll_allow check (if domestic or international detected)
    if ($toll_allow_type) {
        insert_detail($dialplan_uuid_2, $route_domain_uuid, 'condition', '${toll_allow}', $toll_allow_type, 0, $detail_order += 10);
    }

    // Condition: destination_number pattern
    insert_detail($dialplan_uuid_2, $route_domain_uuid, 'condition', 'destination_number', $body->destination_pattern, 0, $detail_order += 10);

    // Action: set accountcode
    insert_detail($dialplan_uuid_2, $route_domain_uuid, 'action', 'set', 'sip_h_accountcode=${accountcode}', 0, $detail_order += 10);

    // Action: export call_direction (inline)
    insert_detail_inline($dialplan_uuid_2, $route_domain_uuid, 'action', 'export', 'call_direction=outbound', 0, $detail_order += 10, 'true');

    // Action: unset call_timeout
    insert_detail($dialplan_uuid_2, $route_domain_uuid, 'action', 'unset', 'call_timeout', 0, $detail_order += 10);

    // Action: set hangup_after_bridge
    insert_detail($dialplan_uuid_2, $route_domain_uuid, 'action', 'set', 'hangup_after_bridge=true', 0, $detail_order += 10);

    // Action: set effective_caller_id_name
    insert_detail($dialplan_uuid_2, $route_domain_uuid, 'action', 'set', 'effective_caller_id_name=${outbound_caller_id_name}', 0, $detail_order += 10);

    // Action: set effective_caller_id_number
    insert_detail($dialplan_uuid_2, $route_domain_uuid, 'action', 'set', 'effective_caller_id_number=${outbound_caller_id_number}', 0, $detail_order += 10);

    // Action: set inherit_codec
    insert_detail($dialplan_uuid_2, $route_domain_uuid, 'action', 'set', 'inherit_codec=true', 0, $detail_order += 10);

    // Action: set ignore_display_updates
    insert_detail($dialplan_uuid_2, $route_domain_uuid, 'action', 'set', 'ignore_display_updates=true', 0, $detail_order += 10);

    // Action: set callee_id_number
    insert_detail($dialplan_uuid_2, $route_domain_uuid, 'action', 'set', 'callee_id_number=' . $callee_id_number, 0, $detail_order += 10);

    // Action: set continue_on_fail
    $continue_on_fail = isset($body->continue_on_fail) ? $body->continue_on_fail : '1,2,3,6,18,21,27,28,31,34,38,41,42,44,58,88,111,403,501,602,607,809';
    insert_detail($dialplan_uuid_2, $route_domain_uuid, 'action', 'set', 'continue_on_fail=' . $continue_on_fail, 0, $detail_order += 10);

    // Action: bridge to gateway
    insert_detail($dialplan_uuid_2, $route_domain_uuid, 'action', 'bridge', $bridge_data, 0, $detail_order += 10);

    // ========================================
    // Generate dialplan_xml for both dialplans
    // ========================================

    // Generate XML for call_direction-outbound dialplan
    if ($dialplan_uuid_1) {
        $xml_1 = generate_dialplan_xml($dialplan_uuid_1, "call_direction-outbound", "true");
        update_dialplan_xml($dialplan_uuid_1, $xml_1);
    }

    // Generate XML for the actual route dialplan
    $dialplan_continue_2 = $dialplan_continue;
    $xml_2 = generate_dialplan_xml($dialplan_uuid_2, $body->dialplan_name, $dialplan_continue_2);
    update_dialplan_xml($dialplan_uuid_2, $xml_2);

    // Ensure the Lua script exists on the server
    if ($toll_allow_type) {
        $lua_path = '/usr/share/freeswitch/scripts/set_toll_allow.lua';
        if (!file_exists($lua_path)) {
            $conf_file = file_exists('/etc/fusionpbx/config.conf') ? '/etc/fusionpbx/config.conf' : '/usr/local/etc/fusionpbx/config.conf';
            $db_password = '';
            $db_user = 'fusionpbx';
            $db_name = 'fusionpbx';
            $db_host = '127.0.0.1';
            if (file_exists($conf_file)) {
                $lines = file($conf_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                foreach ($lines as $line) {
                    if (strpos($line, 'database.0.password') !== false) {
                        $db_password = trim(explode('=', $line, 2)[1]);
                    } elseif (strpos($line, 'database.0.username') !== false) {
                        $db_user = trim(explode('=', $line, 2)[1]);
                    } elseif (strpos($line, 'database.0.name') !== false) {
                        $db_name = trim(explode('=', $line, 2)[1]);
                    } elseif (strpos($line, 'database.0.host') !== false) {
                        $db_host = trim(explode('=', $line, 2)[1]);
                    }
                }
            }
            $lua_content = <<<'LUA'
local caller = session:getVariable("caller_id_number")
local domain = session:getVariable("domain_name")
if caller and domain then
    local dbh = freeswitch.Dbh("pgsql://hostaddr=__DB_HOST__ dbname=__DB_NAME__ user=__DB_USER__ password=__DB_PASS__")
    if dbh:connected() then
        local sql = string.format(
            "SELECT e.toll_allow FROM v_extensions e JOIN v_domains d ON e.domain_uuid = d.domain_uuid WHERE e.extension = '%s' AND d.domain_name = '%s' AND e.enabled = 'true' LIMIT 1",
            caller:gsub("'", "''"), domain:gsub("'", "''")
        )
        dbh:query(sql, function(row)
            if row.toll_allow and row.toll_allow ~= "" then
                session:setVariable("toll_allow", row.toll_allow)
                freeswitch.consoleLog("NOTICE", "[set_toll_allow] Refreshed toll_allow=" .. row.toll_allow .. " for " .. caller .. "@" .. domain .. "\n")
            end
        end)
        dbh:release()
    end
end
LUA;
            $lua_content = str_replace(
                array('__DB_HOST__', '__DB_NAME__', '__DB_USER__', '__DB_PASS__'),
                array($db_host, $db_name, $db_user, $db_password),
                $lua_content
            );
            @file_put_contents($lua_path, $lua_content);
            @chmod($lua_path, 0644);
        }
    }

    // Create toll_allow_refresh dialplan if it doesn't exist for this domain
    // This Lua script refreshes toll_allow from DB on every outbound call,
    // so permission changes take effect instantly without re-registration
    if ($toll_allow_type) {
        $sql = "SELECT COUNT(*) as cnt FROM v_dialplans WHERE dialplan_context = :context AND dialplan_name = 'toll_allow_refresh'";
        $database = new database;
        $check = $database->select($sql, array("context" => $context), "row");

        if (empty($check) || $check['cnt'] == 0) {
            $refresh_uuid = uuid();
            $refresh_xml = '<extension name="toll_allow_refresh" continue="true">' . "\n"
                . "\t" . '<condition field="destination_number" expression="^(0\d{10}|880\d{10}|(00|\+)\d+)$">' . "\n"
                . "\t\t" . '<action application="lua" data="set_toll_allow.lua"/>' . "\n"
                . "\t" . '</condition>' . "\n"
                . '</extension>';

            $sql = "INSERT INTO v_dialplans (dialplan_uuid, domain_uuid, app_uuid, dialplan_name,
                    dialplan_context, dialplan_order, dialplan_enabled, dialplan_description, dialplan_xml, insert_date)
                    VALUES (:dialplan_uuid, :domain_uuid, :app_uuid, 'toll_allow_refresh',
                    :dialplan_context, 21, 'true', 'Refresh toll_allow from DB on every outbound call', :dialplan_xml, NOW())";
            $parameters = array(
                "dialplan_uuid" => $refresh_uuid,
                "domain_uuid" => $route_domain_uuid,
                "app_uuid" => $outbound_app_uuid,
                "dialplan_context" => $context,
                "dialplan_xml" => $refresh_xml
            );
            $database = new database;
            $database->execute($sql, $parameters);
        }
    }

    // A route added where agents have their own gateway follows those
    // assignments too (crm-agent-gateway-helper.php). No-op everywhere else.
    if (file_exists(__DIR__ . '/crm-agent-gateway-helper.php')) {
        require_once(__DIR__ . '/crm-agent-gateway-helper.php');
        crm_agw_sync_routes(new database, $route_domain_uuid, $context);
    }

    // Clear cache and reload dialplan
    $reload_output = "";
    $reload_success = false;

    if (class_exists('event_socket')) {
        $esl = event_socket::create();
        if ($esl) {
            $hostname = trim(event_socket::api('switchname'));

            // Clear dialplan cache
            if (class_exists('cache')) {
                $cache = new cache;
                $cache->delete("dialplan:" . $context);
            }

            // Reload XML
            $reload_output = event_socket::api('reloadxml');
            $reload_success = true;
        }
    }

    if (!$reload_success) {
        $reload_output = shell_exec("/usr/bin/fs_cli -x 'reloadxml' 2>&1");
        $reload_success = ($reload_output !== null);
    }

    // Return created route (return the main route, not the call_direction one)
    $sql = "SELECT dialplan_uuid, domain_uuid, dialplan_name, dialplan_number,
            dialplan_context, dialplan_order, dialplan_enabled, dialplan_description, insert_date
            FROM v_dialplans WHERE dialplan_uuid = :dialplan_uuid";
    $parameters = array("dialplan_uuid" => $dialplan_uuid_2);
    $database = new database;
    $result = $database->select($sql, $parameters, "row");

    $result["call_direction_dialplan_uuid"] = $dialplan_uuid_1;
    $result["gateway_uuid"] = $body->gateway_uuid;
    $result["gateway_name"] = $gateway["gateway"];
    $result["destination_pattern"] = $body->destination_pattern;
    $result["bridge_data"] = $bridge_data;
    $result["reloaded"] = $reload_success;
    $result["reload_output"] = trim($reload_output);

    return $result;
}

function insert_detail($dialplan_uuid, $domain_uuid, $tag, $type, $data, $group, $order) {
    $sql = "INSERT INTO v_dialplan_details (dialplan_detail_uuid, domain_uuid, dialplan_uuid,
            dialplan_detail_tag, dialplan_detail_type, dialplan_detail_data,
            dialplan_detail_group, dialplan_detail_order, dialplan_detail_enabled, insert_date)
            VALUES (:dialplan_detail_uuid, :domain_uuid, :dialplan_uuid,
            :dialplan_detail_tag, :dialplan_detail_type, :dialplan_detail_data,
            :dialplan_detail_group, :dialplan_detail_order, :dialplan_detail_enabled, NOW())";

    $parameters = array();
    $parameters["dialplan_detail_uuid"] = uuid();
    $parameters["domain_uuid"] = $domain_uuid;
    $parameters["dialplan_uuid"] = $dialplan_uuid;
    $parameters["dialplan_detail_tag"] = $tag;
    $parameters["dialplan_detail_type"] = $type;
    $parameters["dialplan_detail_data"] = $data;
    $parameters["dialplan_detail_group"] = $group;
    $parameters["dialplan_detail_order"] = $order;
    $parameters["dialplan_detail_enabled"] = "true";

    $database = new database;
    $database->execute($sql, $parameters);
}

function insert_detail_inline($dialplan_uuid, $domain_uuid, $tag, $type, $data, $group, $order, $inline) {
    $sql = "INSERT INTO v_dialplan_details (dialplan_detail_uuid, domain_uuid, dialplan_uuid,
            dialplan_detail_tag, dialplan_detail_type, dialplan_detail_data, dialplan_detail_inline,
            dialplan_detail_group, dialplan_detail_order, dialplan_detail_enabled, insert_date)
            VALUES (:dialplan_detail_uuid, :domain_uuid, :dialplan_uuid,
            :dialplan_detail_tag, :dialplan_detail_type, :dialplan_detail_data, :dialplan_detail_inline,
            :dialplan_detail_group, :dialplan_detail_order, :dialplan_detail_enabled, NOW())";

    $parameters = array();
    $parameters["dialplan_detail_uuid"] = uuid();
    $parameters["domain_uuid"] = $domain_uuid;
    $parameters["dialplan_uuid"] = $dialplan_uuid;
    $parameters["dialplan_detail_tag"] = $tag;
    $parameters["dialplan_detail_type"] = $type;
    $parameters["dialplan_detail_data"] = $data;
    $parameters["dialplan_detail_inline"] = $inline;
    $parameters["dialplan_detail_group"] = $group;
    $parameters["dialplan_detail_order"] = $order;
    $parameters["dialplan_detail_enabled"] = "true";

    $database = new database;
    $database->execute($sql, $parameters);
}

function generate_dialplan_xml($dialplan_uuid, $dialplan_name, $dialplan_continue) {
    // Get dialplan details from database
    $sql = "SELECT dialplan_detail_tag, dialplan_detail_type, dialplan_detail_data,
            dialplan_detail_break, dialplan_detail_inline, dialplan_detail_group,
            dialplan_detail_order, dialplan_detail_enabled
            FROM v_dialplan_details
            WHERE dialplan_uuid = :dialplan_uuid AND dialplan_detail_enabled = 'true'
            ORDER BY dialplan_detail_group, dialplan_detail_order";
    $parameters = array("dialplan_uuid" => $dialplan_uuid);
    $database = new database;
    $details = $database->select($sql, $parameters, "all");

    if (!$details || count($details) == 0) {
        return null;
    }

    // Build XML. Every value is escaped: continue="..." used to be written raw,
    // and a quote there could add a whole <condition>/<action> (2026-12 incident).
    $xml = '<extension name="' . rest_xml($dialplan_name) . '" continue="' . rest_xml($dialplan_continue) . '" uuid="' . rest_xml($dialplan_uuid) . '">' . "\n";

    $conditions = array();
    $actions = array();

    // Group details by group number
    foreach ($details as $detail) {
        $group = $detail['dialplan_detail_group'];
        if (!isset($conditions[$group])) {
            $conditions[$group] = array();
            $actions[$group] = array();
        }

        if ($detail['dialplan_detail_tag'] == 'condition') {
            $conditions[$group][] = $detail;
        } else {
            $actions[$group][] = $detail;
        }
    }

    // Generate XML for each group
    foreach ($conditions as $group => $group_conditions) {
        $group_actions = isset($actions[$group]) ? $actions[$group] : array();

        // Process conditions
        $condition_count = count($group_conditions);
        for ($i = 0; $i < $condition_count; $i++) {
            $cond = $group_conditions[$i];
            $is_last_condition = ($i == $condition_count - 1);

            $field = rest_xml($cond['dialplan_detail_type']);
            $expression = rest_xml($cond['dialplan_detail_data']);

            if ($is_last_condition && count($group_actions) > 0) {
                // Last condition contains the actions
                $xml .= "\t" . '<condition field="' . $field . '" expression="' . $expression . '">' . "\n";

                // Add actions
                foreach ($group_actions as $action) {
                    $app = rest_xml($action['dialplan_detail_type']);
                    $data = rest_xml($action['dialplan_detail_data']);
                    $inline = $action['dialplan_detail_inline'];

                    $action_xml = "\t\t" . '<action application="' . $app . '" data="' . $data . '"';
                    if ($inline == 'true') {
                        $action_xml .= ' inline="true"';
                    }
                    $action_xml .= '/>' . "\n";
                    $xml .= $action_xml;
                }

                $xml .= "\t" . '</condition>' . "\n";
            } else {
                // Standalone condition (no actions)
                $xml .= "\t" . '<condition field="' . $field . '" expression="' . $expression . '"/>' . "\n";
            }
        }
    }

    $xml .= '</extension>';

    return $xml;
}

function update_dialplan_xml($dialplan_uuid, $xml) {
    if (!$xml) return;

    $sql = "UPDATE v_dialplans SET dialplan_xml = :dialplan_xml, update_date = NOW()
            WHERE dialplan_uuid = :dialplan_uuid";
    $parameters = array(
        "dialplan_uuid" => $dialplan_uuid,
        "dialplan_xml" => $xml
    );
    $database = new database;
    $database->execute($sql, $parameters);
}
