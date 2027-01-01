<?php

$required_params = array("conference_uuid");

function do_action($body) {
    global $domain_uuid;

    $conference_uuid = $body->conference_uuid;
    // written into the dialplan XML below (set conference_uuid=...)
    if (!rest_is_uuid($conference_uuid)) {
        return rest_invalid("conference_uuid");
    }
    // The values sent that make up the dialplan: the extension goes into the
    // destination_number expression (regex-quoted below - 1.* would otherwise
    // take every call), pin, profile and flags into the conference action's
    // data, which FreeSWITCH expands - ${system(...)} runs a command (2026-12 incident).
    if (isset($body->conference_extension) && !rest_is_extension($body->conference_extension)) {
        return rest_invalid("conference_extension", "expected an extension number");
    }
    if (!empty($body->conference_pin_number) && !preg_match('/\A[0-9]{1,16}\z/', (string) rest_str($body->conference_pin_number))) {
        return rest_invalid("conference_pin_number", "digits only");
    }
    if (isset($body->conference_profile) && !preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', (string) rest_str($body->conference_profile))) {
        return rest_invalid("conference_profile", "expected a profile name");
    }
    if (isset($body->conference_flags) && ($why = rest_dialplan_data_error($body->conference_flags)) !== null) {
        return rest_invalid("conference_flags", $why);
    }

    // Get current conference details
    $sql = "SELECT c.*, d.domain_name FROM v_conferences c
            JOIN v_domains d ON c.domain_uuid = d.domain_uuid
            WHERE c.conference_uuid = :conference_uuid";
    $parameters = array("conference_uuid" => $conference_uuid);

    $database = new database;
    $conf = $database->select($sql, $parameters, "row");

    if (!$conf) {
        return array("error" => "Conference not found");
    }

    $conf_domain_uuid = $conf["domain_uuid"];
    $domain_name = $conf["domain_name"];
    $dialplan_uuid = $conf["dialplan_uuid"];
    // written into the conference action's data below
    if (!rest_is_domain_name($domain_name)) {
        return array("error" => "Domain name is not usable in a dialplan", "code" => 500);
    }

    // Get updated values or keep existing.
    //
    // An optional field that is sent empty, as null or "", is emptied, as the
    // GUI does with a field left blank. The portal sends null for it, and
    // isset() is false for null, so the old value stayed: a PIN could be set
    // but never taken off again. A field that is not sent keeps its value.
    $conf_optional = function ($field) use ($body, $conf) {
        if (!property_exists($body, $field)) {
            return $conf[$field];
        }
        return $body->$field === "" ? null : $body->$field;
    };
    $conference_name = isset($body->conference_name) ? preg_replace("/[^A-Za-z0-9\- ]/", "", $body->conference_name) : $conf["conference_name"];
    $conference_extension = isset($body->conference_extension) ? $body->conference_extension : $conf["conference_extension"];
    $conference_pin_number = $conf_optional("conference_pin_number");
    $conference_profile = isset($body->conference_profile) ? $body->conference_profile : $conf["conference_profile"];
    $conference_flags = isset($body->conference_flags) ? $body->conference_flags : $conf["conference_flags"];
    $conference_email_address = $conf_optional("conference_email_address");
    $conference_account_code = $conf_optional("conference_account_code");
    $conference_order = isset($body->conference_order) ? (int)$body->conference_order : $conf["conference_order"];
    $conference_description = $conf_optional("conference_description");
    $conference_context = $domain_name;

    // Handle enabled field
    if (isset($body->conference_enabled)) {
        $conference_enabled = ($body->conference_enabled === true || $body->conference_enabled === "true") ? "true" : "false";
    } else {
        $conference_enabled = $conf["conference_enabled"];
    }

    // Build the dialplan XML (the extension regex-quoted: it only matches itself)
    $pin_number = !empty($conference_pin_number) ? '+' . $conference_pin_number : '';
    $dialplan_xml = "<extension name=\"" . rest_xml($conference_name) . "\" continue=\"\" uuid=\"" . $dialplan_uuid . "\">\n";
    $dialplan_xml .= "	<condition field=\"destination_number\" expression=\"^" . rest_xml(preg_quote((string) $conference_extension, '/')) . "$\">\n";
    $dialplan_xml .= "		<action application=\"answer\" data=\"\"/>\n";
    $dialplan_xml .= "		<action application=\"set\" data=\"conference_uuid=" . $conference_uuid . "\" inline=\"true\"/>\n";
    $dialplan_xml .= "		<action application=\"set\" data=\"conference_extension=" . rest_xml($conference_extension) . "\" inline=\"true\"/>\n";
    $dialplan_xml .= "		<action application=\"conference\" data=\"" . rest_xml($conference_extension) . "@" . rest_xml($domain_name) . "@" . rest_xml($conference_profile . $pin_number) . "+flags{'" . rest_xml($conference_flags) . "'}\"/>\n";
    $dialplan_xml .= "	</condition>\n";
    $dialplan_xml .= "</extension>\n";

    // Update conference record using direct SQL
    $sql = "UPDATE v_conferences SET
            conference_name = :conference_name,
            conference_extension = :conference_extension,
            conference_pin_number = :conference_pin_number,
            conference_profile = :conference_profile,
            conference_flags = :conference_flags,
            conference_email_address = :conference_email_address,
            conference_account_code = :conference_account_code,
            conference_order = :conference_order,
            conference_description = :conference_description,
            conference_context = :conference_context,
            conference_enabled = :conference_enabled,
            update_date = NOW()
            WHERE conference_uuid = :conference_uuid";

    $parameters = array();
    $parameters["conference_uuid"] = $conference_uuid;
    $parameters["conference_name"] = $conference_name;
    $parameters["conference_extension"] = $conference_extension;
    $parameters["conference_pin_number"] = $conference_pin_number;
    $parameters["conference_profile"] = $conference_profile;
    $parameters["conference_flags"] = $conference_flags;
    $parameters["conference_email_address"] = $conference_email_address;
    $parameters["conference_account_code"] = $conference_account_code;
    $parameters["conference_order"] = $conference_order;
    $parameters["conference_description"] = $conference_description;
    $parameters["conference_context"] = $conference_context;
    $parameters["conference_enabled"] = $conference_enabled;

    $database = new database;
    $database->execute($sql, $parameters);
    unset($parameters);

    // Update dialplan record using direct SQL
    $sql = "UPDATE v_dialplans SET
            dialplan_name = :dialplan_name,
            dialplan_number = :dialplan_number,
            dialplan_context = :dialplan_context,
            dialplan_xml = :dialplan_xml,
            dialplan_order = :dialplan_order,
            dialplan_enabled = :dialplan_enabled,
            dialplan_description = :dialplan_description,
            update_date = NOW()
            WHERE dialplan_uuid = :dialplan_uuid";

    $parameters = array();
    $parameters["dialplan_uuid"] = $dialplan_uuid;
    $parameters["dialplan_name"] = $conference_name;
    $parameters["dialplan_number"] = $conference_extension;
    $parameters["dialplan_context"] = $conference_context;
    $parameters["dialplan_xml"] = $dialplan_xml;
    $parameters["dialplan_order"] = $conference_order;
    $parameters["dialplan_enabled"] = $conference_enabled;
    $parameters["dialplan_description"] = $conference_description;

    $database = new database;
    $database->execute($sql, $parameters);
    unset($parameters);

    // Clear the dialplan cache
    if (class_exists('cache')) {
        $cache = new cache;
        $cache->delete("dialplan:" . $domain_name);
    }

    return array(
        "success" => true,
        "message" => "Conference updated successfully",
        "conferenceUuid" => $conference_uuid,
        "conferenceName" => $conference_name,
        "conferenceExtension" => $conference_extension,
        "conferenceProfile" => $conference_profile,
        "conferenceEnabled" => $conference_enabled === "true"
    );
}
