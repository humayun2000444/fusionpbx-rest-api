<?php

$required_params = array("speedDialUuid");

function do_action($body) {
    global $domain_uuid;

    $sd_uuid = isset($body->speedDialUuid) ? $body->speedDialUuid : $body->speed_dial_uuid;

    // The same rules as in speed-dial-create
    if (isset($body->speedDialCode) && !preg_match('/\A\*\d{1,3}\z/', (string) rest_str($body->speedDialCode))) {
        return array("error" => "Speed dial code must be * followed by 1-3 digits (e.g., *01, *12)");
    }
    if (isset($body->speedDialNumber)) {
        $body->speedDialNumber = trim((string) rest_str($body->speedDialNumber));
        if (!rest_is_dial_number($body->speedDialNumber)) {
            return rest_invalid("speedDialNumber", "digits, letters and . _ - * # + only");
        }
    }

    $database = new database;

    $existing = $database->select("SELECT * FROM v_speed_dials WHERE speed_dial_uuid = :uuid",
        array("uuid" => $sd_uuid), "row");
    if (!$existing) return array("error" => "Speed dial not found");

    $updates = array();
    $params = array("uuid" => $sd_uuid);

    $field_map = array(
        "speedDialNumber" => "speed_dial_number",
        "speedDialLabel" => "speed_dial_label",
        "speedDialCode" => "speed_dial_code",
        "enabled" => "enabled"
    );

    foreach ($field_map as $api_key => $db_key) {
        if (isset($body->$api_key)) {
            $updates[] = "$db_key = :$db_key";
            $params[$db_key] = $body->$api_key;
        }
    }

    if (!empty($updates)) {
        $updates[] = "update_date = NOW()";
        $sql = "UPDATE v_speed_dials SET " . implode(", ", $updates) . " WHERE speed_dial_uuid = :uuid";
        $database->execute($sql, $params);
    }

    return array(
        "success" => true,
        "speedDialUuid" => $sd_uuid,
        "message" => "Speed dial updated"
    );
}
