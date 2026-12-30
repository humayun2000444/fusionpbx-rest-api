<?php
require_once(__DIR__ . '/outbound-route-xml-helper.php');
require_once(__DIR__ . '/outbound-route-conditions-helper.php');
$required_params = array("dialplan_uuid");

function do_action($body) {
    // The values sent end up in the dialplan XML - continue="..." as is - or in
    // the bridge data and the condition expression, which FreeSWITCH expands when
    // the call runs (${system(...)} runs a command). The route is updated in
    // several steps, so all of it is checked first (2026-12 incident).
    if (!rest_is_uuid($body->dialplan_uuid)) {
        return rest_invalid("dialplan_uuid");
    }
    $dialplan_continue = isset($body->dialplan_continue) ? $body->dialplan_continue : null;
    if (is_bool($dialplan_continue)) {
        $dialplan_continue = $dialplan_continue ? "true" : "false";
    }
    if ($dialplan_continue !== null && $dialplan_continue !== "true" && $dialplan_continue !== "false") {
        return rest_invalid("dialplan_continue", "expected true or false");
    }
    if (isset($body->dialplan_context) && !rest_is_context($body->dialplan_context)) {
        return rest_invalid("dialplan_context");
    }
    if (isset($body->dialplan_order) && !preg_match('/\A[0-9]{1,9}\z/', (string) rest_str($body->dialplan_order))) {
        return rest_invalid("dialplan_order", "expected a number");
    }
    if (isset($body->gateway_uuid) && !rest_is_uuid($body->gateway_uuid)) {
        return rest_invalid("gateway_uuid");
    }
    if (isset($body->prefix) && $body->prefix !== '' && !preg_match('/\A[0-9+*#]{1,16}\z/', (string) rest_str($body->prefix))) {
        return rest_invalid("prefix", "digits, +, * and # only");
    }
    // a regex for the condition: no control characters and no ${api(...)} call
    if (isset($body->destination_pattern) && ($why = rest_dialplan_data_error($body->destination_pattern)) !== null) {
        return rest_invalid("destination_pattern", $why);
    }
    // FreeSWITCH expands variables in condition expressions too: no ${ at all in a pattern
    if (isset($body->destination_pattern) && strpos((string) $body->destination_pattern, '${') !== false) {
        return rest_invalid("destination_pattern", "no \${...} in a pattern");
    }

    $extra_conditions = outbound_route_extra_conditions($body);
    if (is_string($extra_conditions)) {
        return rest_invalid("extra_conditions", $extra_conditions);
    }

    // Check if route exists
    $sql = "SELECT dialplan_uuid, dialplan_context, domain_uuid FROM v_dialplans WHERE dialplan_uuid = :dialplan_uuid";
    $parameters = array("dialplan_uuid" => $body->dialplan_uuid);
    $database = new database;
    $existing = $database->select($sql, $parameters, "row");

    if(!$existing) {
        return array("error" => "Outbound route not found");
    }
    $context = $existing["dialplan_context"];
    unset($parameters);

    // Build update query dynamically
    $updates = array();
    $parameters = array();
    $parameters["dialplan_uuid"] = $body->dialplan_uuid;

    if(isset($body->dialplan_name)) {
        $updates[] = "dialplan_name = :dialplan_name";
        $parameters["dialplan_name"] = $body->dialplan_name;
    }
    if(isset($body->dialplan_number)) {
        $updates[] = "dialplan_number = :dialplan_number";
        $parameters["dialplan_number"] = $body->dialplan_number;
    }
    if(isset($body->dialplan_context)) {
        $updates[] = "dialplan_context = :dialplan_context";
        $parameters["dialplan_context"] = $body->dialplan_context;
        $context = $body->dialplan_context;
    }
    if(isset($body->dialplan_continue)) {
        $updates[] = "dialplan_continue = :dialplan_continue";
        $parameters["dialplan_continue"] = $dialplan_continue;
    }
    if(isset($body->dialplan_order)) {
        $updates[] = "dialplan_order = :dialplan_order";
        $parameters["dialplan_order"] = $body->dialplan_order;
    }
    if(isset($body->dialplan_enabled)) {
        $updates[] = "dialplan_enabled = :dialplan_enabled";
        $parameters["dialplan_enabled"] = $body->dialplan_enabled;
    }
    if(isset($body->dialplan_description)) {
        $updates[] = "dialplan_description = :dialplan_description";
        $parameters["dialplan_description"] = $body->dialplan_description;
    }

    // Update main dialplan record if there are updates
    if(!empty($updates)) {
        $updates[] = "update_date = NOW()";
        $sql = "UPDATE v_dialplans SET " . implode(", ", $updates) . " WHERE dialplan_uuid = :dialplan_uuid";
        $database = new database;
        $database->execute($sql, $parameters);
    }
    unset($parameters);

    // Update gateway if provided
    if(isset($body->gateway_uuid)) {
        // Verify gateway exists
        $sql = "SELECT gateway_uuid, gateway FROM v_gateways WHERE gateway_uuid = :gateway_uuid";
        $parameters = array("gateway_uuid" => $body->gateway_uuid);
        $database = new database;
        $gateway = $database->select($sql, $parameters, "row");

        if(!$gateway) {
            return array("error" => "Gateway not found");
        }
        unset($parameters);

        // Get prefix if provided
        $prefix = isset($body->prefix) ? $body->prefix : "";

        // Build new bridge data
        $bridge_data = "sofia/gateway/" . $body->gateway_uuid . "/" . $prefix . "\$1";

        // Update the bridge action
        $sql = "UPDATE v_dialplan_details SET dialplan_detail_data = :bridge_data, update_date = NOW()
                WHERE dialplan_uuid = :dialplan_uuid
                AND dialplan_detail_tag = 'action'
                AND dialplan_detail_type = 'bridge'";
        $parameters = array(
            "bridge_data" => $bridge_data,
            "dialplan_uuid" => $body->dialplan_uuid
        );
        $database = new database;
        $database->execute($sql, $parameters);
        unset($parameters);
    }

    // Add or change extra conditions if provided (extra_conditions)
    if (!empty($extra_conditions)) {
        outbound_route_put_conditions($body->dialplan_uuid, $existing["domain_uuid"], $extra_conditions);
    }

    // Update destination pattern if provided
    if(isset($body->destination_pattern)) {
        $sql = "UPDATE v_dialplan_details SET dialplan_detail_data = :pattern, update_date = NOW()
                WHERE dialplan_uuid = :dialplan_uuid
                AND dialplan_detail_tag = 'condition'
                AND dialplan_detail_type = 'destination_number'";
        $parameters = array(
            "pattern" => $body->destination_pattern,
            "dialplan_uuid" => $body->dialplan_uuid
        );
        $database = new database;
        $database->execute($sql, $parameters);
        unset($parameters);
    }

    // Rebuild the XML from the rows we just changed.
    //
    // FreeSWITCH executes v_dialplans.dialplan_xml, not v_dialplan_details.
    // Updating the details alone leaves the switch running the previous route
    // while the portal and the FusionPBX GUI both show the new one -- and the
    // reloadxml below then reloads the STALE blob, so the call reports success
    // and nothing actually changed. outbound-route-create.php has always done
    // this; update never did.
    $dp = $database->select(
        "SELECT dialplan_name, dialplan_continue FROM v_dialplans WHERE dialplan_uuid = :u",
        array("u" => $body->dialplan_uuid), 'row');
    if (!empty($dp)) {
        $regen = generate_dialplan_xml(
            $body->dialplan_uuid,
            $dp['dialplan_name'],
            isset($dp['dialplan_continue']) ? $dp['dialplan_continue'] : 'false');
        if ($regen) {
            update_dialplan_xml($body->dialplan_uuid, $regen);
        } else {
            // Do not reload against a blob we failed to rebuild: the switch
            // would keep the old route while we report success.
            return array("success" => false,
                "error" => "Could not regenerate the dialplan XML. The route was NOT applied to "
                         . "the switch; detail rows and XML would have diverged.");
        }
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

    // Return updated route
    $sql = "SELECT dialplan_uuid, domain_uuid, dialplan_name, dialplan_number,
            dialplan_context, dialplan_order, dialplan_enabled, dialplan_description,
            insert_date, update_date
            FROM v_dialplans WHERE dialplan_uuid = :dialplan_uuid";
    $parameters = array("dialplan_uuid" => $body->dialplan_uuid);
    $database = new database;
    $result = $database->select($sql, $parameters, "row");

    // Get bridge data and gateway info
    $detail_sql = "SELECT dialplan_detail_data FROM v_dialplan_details
                   WHERE dialplan_uuid = :dialplan_uuid
                   AND dialplan_detail_tag = 'action'
                   AND dialplan_detail_type = 'bridge'
                   ORDER BY dialplan_detail_order LIMIT 1";
    $database = new database;
    $bridge = $database->select($detail_sql, $parameters, "row");

    if($bridge && !empty($bridge["dialplan_detail_data"])) {
        $result["bridge_data"] = $bridge["dialplan_detail_data"];
        if(preg_match('/sofia\/gateway\/([a-f0-9\-]+)\//i', $bridge["dialplan_detail_data"], $matches)) {
            $result["gateway_uuid"] = $matches[1];
            $gw_sql = "SELECT gateway FROM v_gateways WHERE gateway_uuid = :gateway_uuid";
            $gw_params = array("gateway_uuid" => $matches[1]);
            $database = new database;
            $gw = $database->select($gw_sql, $gw_params, "row");
            $result["gateway_name"] = $gw ? $gw["gateway"] : null;
        }
    }

    // Get destination pattern
    $pattern_sql = "SELECT dialplan_detail_data FROM v_dialplan_details
                    WHERE dialplan_uuid = :dialplan_uuid
                    AND dialplan_detail_tag = 'condition'
                    AND dialplan_detail_type = 'destination_number'
                    ORDER BY dialplan_detail_order LIMIT 1";
    $database = new database;
    $pattern = $database->select($pattern_sql, $parameters, "row");
    if($pattern) {
        $result["destination_pattern"] = $pattern["dialplan_detail_data"];
    }

    $result["reloaded"] = $reload_success;
    $result["reload_output"] = trim($reload_output);

    return $result;
}
