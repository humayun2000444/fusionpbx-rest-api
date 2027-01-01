<?php

$required_params = array("callBlockUuid");

if (!function_exists('call_block_action_error')) {
    /**
     * The block action is run by FusionPBX's call-block script when a blocked
     * number calls (e.g. session:execute(app, data) / "transfer <data> XML ..."),
     * so it is held to the same rule as any dialplan action: no system-type
     * application, no inline or path-based lua, no ${api()} in the data
     * (2026-12 incident). call_block_action may be "app" or "app:data".
     */
    function call_block_action_error($app, $data, $action) {
        $why = rest_dialplan_app_error($app, $data);
        if ($why !== null) {
            return $why;
        }
        if ($action !== null && $action !== '') {
            $parts = explode(':', (string) rest_str($action), 2);
            return rest_dialplan_app_error($parts[0], isset($parts[1]) ? $parts[1] : '');
        }
        return null;
    }
}

function do_action($body) {
    global $domain_uuid;

    $db_domain_uuid = isset($body->domain_uuid) ? $body->domain_uuid :
                     (isset($body->domainUuid) ? $body->domainUuid : $domain_uuid);

    $call_block_uuid = isset($body->callBlockUuid) ? $body->callBlockUuid :
                      (isset($body->call_block_uuid) ? $body->call_block_uuid : null);

    if (empty($call_block_uuid)) {
        return array(
            "success" => false,
            "error" => "callBlockUuid is required"
        );
    }

    $database = new database;

    // Verify call block exists and belongs to domain
    $check_sql = "SELECT call_block_uuid FROM v_call_block
                  WHERE call_block_uuid = :call_block_uuid AND domain_uuid = :domain_uuid";
    $check_result = $database->select($check_sql, array(
        "call_block_uuid" => $call_block_uuid,
        "domain_uuid" => $db_domain_uuid
    ), "row");

    if (empty($check_result)) {
        return array(
            "success" => false,
            "error" => "Call block not found or access denied"
        );
    }

    // A new app, data or action is checked as the pair that will be stored
    // (the other half from the existing row), before anything is written.
    $new_app = isset($body->callBlockApp) ? $body->callBlockApp : (isset($body->call_block_app) ? $body->call_block_app : null);
    $new_data = isset($body->callBlockData) ? $body->callBlockData : (isset($body->call_block_data) ? $body->call_block_data : null);
    $new_action = isset($body->callBlockAction) ? $body->callBlockAction : (isset($body->call_block_action) ? $body->call_block_action : null);
    if ($new_app !== null || $new_data !== null || $new_action !== null) {
        $stored = $database->select("SELECT call_block_app, call_block_data FROM v_call_block
                  WHERE call_block_uuid = :call_block_uuid", array("call_block_uuid" => $call_block_uuid), "row");
        $block_error = call_block_action_error(
            $new_app !== null ? $new_app : (isset($stored['call_block_app']) ? (string) $stored['call_block_app'] : 'reject'),
            $new_data !== null ? $new_data : (isset($stored['call_block_data']) ? (string) $stored['call_block_data'] : ''),
            $new_action);
        if ($block_error !== null) {
            return array("success" => false, "error" => "invalid call block action: " . $block_error, "code" => 400);
        }
    }

    // Build update fields
    $update_fields = array();
    $parameters = array(
        "call_block_uuid" => $call_block_uuid,
        "domain_uuid" => $db_domain_uuid
    );

    // Updateable fields
    $field_mappings = array(
        "callBlockName" => "call_block_name",
        "call_block_name" => "call_block_name",
        "callBlockNumber" => "call_block_number",
        "call_block_number" => "call_block_number",
        "callBlockDirection" => "call_block_direction",
        "call_block_direction" => "call_block_direction",
        "callBlockCountryCode" => "call_block_country_code",
        "call_block_country_code" => "call_block_country_code",
        "callBlockAction" => "call_block_action",
        "call_block_action" => "call_block_action",
        "callBlockApp" => "call_block_app",
        "call_block_app" => "call_block_app",
        "callBlockData" => "call_block_data",
        "call_block_data" => "call_block_data",
        "callBlockEnabled" => "call_block_enabled",
        "call_block_enabled" => "call_block_enabled",
        "callBlockDescription" => "call_block_description",
        "call_block_description" => "call_block_description",
        "extensionUuid" => "extension_uuid",
        "extension_uuid" => "extension_uuid"
    );

    foreach ($field_mappings as $input_field => $db_field) {
        // The extension sent empty, as null or "", makes the block count for the
        // whole domain again. isset() is false for the null the portal sends, so
        // the block stayed on the one extension.
        $clear = $db_field === 'extension_uuid' && property_exists($body, $input_field)
            && ($body->$input_field === null || $body->$input_field === '');
        if ($clear || isset($body->$input_field)) {
            $value = $clear ? null : $body->$input_field;

            // Normalize enabled value
            if ($db_field === 'call_block_enabled') {
                if ($value === true || $value === 'true' || $value === '1') {
                    $value = 'true';
                } else {
                    $value = 'false';
                }
            }

            // A number column: no country code is NULL, not ''
            if ($db_field === 'call_block_country_code' && $value === '') {
                $value = null;
            }

            // Avoid duplicates
            if (!in_array("{$db_field} = :{$db_field}", $update_fields)) {
                $update_fields[] = "{$db_field} = :{$db_field}";
                $parameters[$db_field] = $value;
            }
        }
    }

    if (empty($update_fields)) {
        return array(
            "success" => false,
            "error" => "No fields to update"
        );
    }

    // Add update timestamp
    $update_fields[] = "update_date = NOW()";

    $sql = "UPDATE v_call_block SET " . implode(", ", $update_fields) .
           " WHERE call_block_uuid = :call_block_uuid AND domain_uuid = :domain_uuid";

    // false, not an exception, is how the database class says no
    if ($database->execute($sql, $parameters) === false) {
        return array("success" => false, "error" => "Failed to update call block");
    }

    return array(
        "success" => true,
        "message" => "Call block updated successfully",
        "callBlockUuid" => $call_block_uuid
    );
}
