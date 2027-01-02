<?php

$required_params = array("callCenterQueueUuid");

/**
 * Point the queue's dialplan at the queue as mod_callcenter knows it:
 * destination ^<extension>$ -> callcenter <extension>@<domain>.
 *
 * This action used to leave the dialplan alone, so a changed extension kept
 * answering on the old number, and a queue created by the old create action
 * (which wrote the queue NAME, "test@domain") stayed unreachable. Rewritten on
 * every save, so saving such a queue once also repairs it.
 */
function cc_queue_sync_dialplan($database, $dialplan_uuid, $extension, $domain_name) {
    // Both go into the XML and a cache file name; a stored value is not trusted.
    if (empty($dialplan_uuid) || !rest_is_extension($extension) || !rest_is_domain_name($domain_name)) return false;
    $xml = $database->select("SELECT dialplan_xml FROM v_dialplans WHERE dialplan_uuid = :u",
        array("u" => $dialplan_uuid), "column");
    if ($xml) {
        $target = $extension . '@' . $domain_name;
        $xml = preg_replace('/(application="callcenter" data=")[^"]*(")/', '${1}' . rest_xml($target) . '${2}', $xml);
        // preg_quote: an "extension" such as 1.* must not match every number
        $xml = preg_replace('/(field="destination_number" expression="\^)[^"]*(\$")/', '${1}' . rest_xml(preg_quote($extension, '/')) . '${2}', $xml);
        $database->execute("UPDATE v_dialplans SET dialplan_xml = :x, dialplan_number = :n, update_date = NOW()
            WHERE dialplan_uuid = :u", array("x" => $xml, "n" => $extension, "u" => $dialplan_uuid));
        $database->execute("UPDATE v_dialplan_details SET dialplan_detail_data = :d
            WHERE dialplan_uuid = :u AND dialplan_detail_tag = 'action' AND dialplan_detail_type = 'callcenter'",
            array("d" => $target, "u" => $dialplan_uuid));
        $database->execute("UPDATE v_dialplan_details SET dialplan_detail_data = :d
            WHERE dialplan_uuid = :u AND dialplan_detail_tag = 'condition' AND dialplan_detail_type = 'destination_number'",
            array("d" => '^' . preg_quote($extension, '/') . '$', "u" => $dialplan_uuid));
    }
    if (class_exists('cache')) {
        $cache = new cache;
        $cache->delete("dialplan:" . $domain_name);
    }
    $cache_file = '/var/cache/fusionpbx/dialplan.' . $domain_name;
    if (file_exists($cache_file)) @unlink($cache_file);
    return true;
}

/**
 * The 400 reply for the first queue value that may not reach the dialplan XML,
 * callcenter.conf or an ESL command, or null when all may. Data that runs or
 * plays at call time may not call an API through ${...} (2026-12 incident:
 * a dialplan ran inline Lua). $v maps snake_case field => value; a field that
 * is not in $v (not sent) is not checked.
 */
if (!function_exists('cc_queue_input_error')) {
function cc_queue_input_error($v) {
    if (array_key_exists('queue_extension', $v) && !rest_is_extension($v['queue_extension'])) {
        return rest_invalid("queueExtension");
    }
    // a mod_callcenter strategy name: ring-all, longest-idle-agent, ...
    if (isset($v['queue_strategy']) && $v['queue_strategy'] !== ''
        && preg_match('/\A[a-z0-9-]{1,32}\z/', (string) rest_str($v['queue_strategy'])) !== 1) {
        return rest_invalid("queueStrategy");
    }
    // "app:data", run in the queue's dialplan when the caller leaves the queue
    if (!empty($v['queue_timeout_action'])) {
        $action = rest_str($v['queue_timeout_action']);
        $parts = $action === null ? array(null) : explode(":", $action, 2);
        $why = rest_dialplan_app_error($parts[0], isset($parts[1]) ? $parts[1] : '');
        if ($why !== null) {
            return rest_invalid("queueTimeoutAction", $why);
        }
    }
    $data_fields = array('queue_greeting' => 'queueGreeting', 'queue_cid_prefix' => 'queueCidPrefix',
        'queue_cc_exit_keys' => 'queueCcExitKeys', 'queue_moh_sound' => 'queueMohSound',
        'queue_announce_sound' => 'queueAnnounceSound');
    foreach ($data_fields as $field => $name) {
        if (!empty($v[$field])) {
            $why = rest_dialplan_data_error($v[$field]);
            if ($why !== null) {
                return rest_invalid($name, $why);
            }
        }
    }
    // mod_callcenter expands record-template when an agent answers. The GUI's
    // default calls ${strftime(...)}: that one API is allowed, nothing else.
    if (!empty($v['queue_record_template'])) {
        $template = rest_str($v['queue_record_template']);
        $why = $template === null ? "must be a string" : rest_dialplan_data_error(
            preg_replace('/\$\{strftime\([%A-Za-z0-9 _:.\/-]*\)\}/', '', $template));
        if ($why !== null) {
            return rest_invalid("queueRecordTemplate", $why);
        }
    }
    return null;
}
}

function do_action($body) {
    global $domain_uuid;

    $queue_uuid = isset($body->callCenterQueueUuid) ? $body->callCenterQueueUuid : $body->call_center_queue_uuid;

    $database = new database;

    // Get existing queue
    $sql = "SELECT q.*, d.domain_name FROM v_call_center_queues q
            LEFT JOIN v_domains d ON q.domain_uuid = d.domain_uuid
            WHERE q.call_center_queue_uuid = :queue_uuid";
    $queue = $database->select($sql, array("queue_uuid" => $queue_uuid), "row");

    if (!$queue) {
        return array("error" => "Queue not found");
    }

    $domain_name = $queue['domain_name'];
    $old_extension = $queue['queue_extension'];
    // It goes into the dialplan XML, a cache file name and ESL commands.
    if (!rest_is_domain_name($domain_name)) {
        return array("error" => "domain name of this domain is not usable");
    }

    // Build update query dynamically based on provided fields
    $update_fields = array();
    $parameters = array("queue_uuid" => $queue_uuid);

    // Map camelCase to snake_case
    $field_mapping = array(
        'queueName' => 'queue_name',
        'queueExtension' => 'queue_extension',
        'queueGreeting' => 'queue_greeting',
        'queueStrategy' => 'queue_strategy',
        'queueMohSound' => 'queue_moh_sound',
        'queueRecordTemplate' => 'queue_record_template',
        'queueTimeBaseScore' => 'queue_time_base_score',
        'queueMaxWaitTime' => 'queue_max_wait_time',
        'queueMaxWaitTimeWithNoAgent' => 'queue_max_wait_time_with_no_agent',
        'queueTierRulesApply' => 'queue_tier_rules_apply',
        'queueTierRuleWaitSecond' => 'queue_tier_rule_wait_second',
        'queueTierRuleNoAgentNoWait' => 'queue_tier_rule_no_agent_no_wait',
        'queueTimeoutAction' => 'queue_timeout_action',
        'queueDiscardAbandonedAfter' => 'queue_discard_abandoned_after',
        'queueAbandonedResumeAllowed' => 'queue_abandoned_resume_allowed',
        'queueCidPrefix' => 'queue_cid_prefix',
        'queueAnnouncePosition' => 'queue_announce_position',
        'queueAnnounceSound' => 'queue_announce_sound',
        'queueAnnounceFrequency' => 'queue_announce_frequency',
        'queueCcExitKeys' => 'queue_cc_exit_keys',
        'queueDescription' => 'queue_description'
    );

    foreach ($field_mapping as $camel => $snake) {
        if (isset($body->$camel)) {
            $update_fields[] = "$snake = :$snake";
            $parameters[$snake] = $body->$camel;
        } elseif (isset($body->$snake)) {
            $update_fields[] = "$snake = :$snake";
            $parameters[$snake] = $body->$snake;
        }
    }

    if (empty($update_fields)) {
        return array("error" => "No fields to update");
    }

    // The values this request sent, checked before anything is written.
    $queue_input_error = cc_queue_input_error($parameters);
    if ($queue_input_error !== null) {
        return $queue_input_error;
    }

    $update_fields[] = "update_date = NOW()";

    $sql_update = "UPDATE v_call_center_queues SET " . implode(", ", $update_fields) .
                  " WHERE call_center_queue_uuid = :queue_uuid";

    $database->execute($sql_update, $parameters);

    // Get the new extension if changed
    $new_extension = isset($body->queueExtension) ? $body->queueExtension : (isset($body->queue_extension) ? $body->queue_extension : $old_extension);

    // The dialplan has to follow, or calls go to the old number / no queue.
    cc_queue_sync_dialplan($database, $queue['dialplan_uuid'], $new_extension, $domain_name);

    // A reload reads the queues, agents and tiers out of a text that FusionPBX keeps. With the old text the queue gets
    // its old settings back, and with a new extension it is not found at all.
    require_once "resources/switch.php";
    remove_config_from_cache('configuration:callcenter.conf');

    // Reload queue in FreeSWITCH
    $esl = event_socket::create();
    $esl_result = null;
    if ($esl) {
        // If extension changed, unload old queue and load new. Only well-formed
        // queue ids go into these commands (the old extension is a stored value).
        if ($old_extension != $new_extension && rest_is_extension($old_extension)) {
            $old_queue_id = $old_extension . '@' . $domain_name;
            event_socket::api("callcenter_config queue unload $old_queue_id");
        }

        if (rest_is_extension($new_extension)) {
            $queue_id = $new_extension . '@' . $domain_name;
            $esl_result = event_socket::api("callcenter_config queue reload $queue_id");
        }

        // Reload XML
        event_socket::api("reloadxml");
    }

    // Get updated queue
    $sql = "SELECT * FROM v_call_center_queues WHERE call_center_queue_uuid = :queue_uuid";
    $updated_queue = $database->select($sql, array("queue_uuid" => $queue_uuid), "row");

    return array(
        "success" => true,
        "callCenterQueueUuid" => $queue_uuid,
        "queueName" => $updated_queue['queue_name'],
        "queueExtension" => $updated_queue['queue_extension'],
        "queueStrategy" => $updated_queue['queue_strategy'],
        "eslResult" => $esl_result ? trim($esl_result) : "Event socket not available"
    );
}
