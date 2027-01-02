<?php

/**
 * The row of a call center queue in the dialplan. What a caller goes through before and after the queue itself stands there, not in
 * the queue's own table: the greeting, a prefix before the caller's name, the keys that end the waiting, and what comes after it.
 */

/** The applications that a greeting can be. The wait of a second belongs to it. */
const QUEUE_GREETINGS = array('sleep', 'playback', 'say', 'phrase');

/** The steps for a greeting, as FusionPBX's page writes them. A recording of the domain can be named without its folder. */
function queue_greeting_steps($database, $greeting, $domain_name) {
    $greeting = trim((string) $greeting);
    if ($greeting === '') { return array(); }
    if (preg_match('/^(say|phrase):(.*)$/s', $greeting, $parts)) { return array(array('sleep', '1000'), array($parts[1], $parts[2])); }
    $recordings = $database->select("SELECT default_setting_value FROM v_default_settings WHERE default_setting_category = 'switch'
        AND default_setting_subcategory = 'recordings' AND default_setting_enabled = 'true' LIMIT 1", null, "column");
    $file = rtrim($recordings ?: '/var/lib/freeswitch/recordings', '/') . "/$domain_name/$greeting";
    return array(array('sleep', '1000'), array('playback', strpos($greeting, '..') === false && is_file($file) ? $file : $greeting));
}

/** "app:data" of a queue's field queue_timeout_action, as a step. */
function queue_step_of($action) {
    $parts = explode(':', (string) $action, 2);
    return array($parts[0], $parts[1] ?? '');
}

/**
 * A queue's row with its new number, and with what was changed of the queue's other fields. All other steps stay as they are:
 * FusionPBX's page writes more of them than our create action.
 *
 * @param array $changed by the queue's column; a field that is not in it has not changed
 * @return string|null null = this is not the row of a queue
 */
function queue_row_changed($database, $xml, $extension, $domain_name, $changed) {
    $row = new DOMDocument;
    $errors = libxml_use_internal_errors(true);
    $can_be_read = $xml && $row->loadXML((string) $xml, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($errors);
    if (!$can_be_read) { return null; }
    $queue = null;
    foreach ($row->getElementsByTagName('action') as $action) {
        if ($action->getAttribute('application') === 'callcenter') { $queue = $action; }
    }
    if ($queue === null) { return null; }

    $queue->setAttribute('data', "$extension@$domain_name");
    $condition = $queue->parentNode;
    $page_also_lets_in = '^(callcenter\+)?';
    $begins = strpos($condition->getAttribute('expression'), $page_also_lets_in) === 0 ? $page_also_lets_in : '^';
    $condition->setAttribute('expression', $begins . preg_quote($extension, '/') . '$');    // an "extension" such as 1.* must not match every number
    foreach ($row->getElementsByTagName('condition') as $other) {
        // An earlier version of our update action wrote the queue's number into this one too. Then every caller lost their name
        $does = queue_steps_in($other);
        if (!$other->isSameNode($condition) && count($does) === 1 && $does[0]->getAttribute('data') === 'caller_id_name=$2') {
            $other->setAttribute('expression', '^([^#]+#)(.*)$');
        }
    }

    if (isset($changed['queue_name'])) { $row->documentElement->setAttribute('name', $changed['queue_name']); }
    if (array_key_exists('queue_greeting', $changed)) {
        $had_one = false;
        $comes_then = null;                                                                 // the new one comes where the old one was
        foreach (queue_steps_in($condition) as $step) {
            if (in_array($step->getAttribute('application'), QUEUE_GREETINGS, true)) {
                queue_step_out($step);
                $had_one = true;
            } elseif ($had_one && $comes_then === null) { $comes_then = $step; }
            if ($step->isSameNode($queue)) { break; }
        }
        foreach (queue_greeting_steps($database, $changed['queue_greeting'], $domain_name) as $step) { queue_step_in($condition, $step, $comes_then ?? $queue); }
    }
    foreach (array('queue_cid_prefix' => array('effective_caller_id_name=', '#${caller_id_name}'), 'queue_cc_exit_keys' => array('cc_exit_keys=', '')) as $field => $around) {
        if (!array_key_exists($field, $changed)) { continue; }
        $value = (string) $changed[$field];                                                 // "0" is a key
        $is_there = false;
        foreach (queue_steps_in($condition) as $step) {
            if ($step->getAttribute('application') !== 'set' || strpos($step->getAttribute('data'), $around[0]) !== 0) { continue; }
            if ($value === '' || $is_there) { queue_step_out($step); continue; }
            $step->setAttribute('data', $around[0] . $value . $around[1]);
            $is_there = true;
        }
        if ($value !== '' && !$is_there) { queue_step_in($condition, array('set', $around[0] . $value . $around[1]), $queue); }
    }
    if (array_key_exists('queue_timeout_action', $changed)) {
        $is_behind = false;
        foreach (queue_steps_in($condition) as $step) {
            // our create action ends with a "hangup", and that stays
            if ($is_behind && ($step->getAttribute('application') !== 'hangup' || $step->getAttribute('data') !== '')) { queue_step_out($step); }
            $is_behind = $is_behind || $step->isSameNode($queue);
        }
        if ((string) $changed['queue_timeout_action'] !== '') {
            $steps = queue_steps_in($condition);
            $last = end($steps);
            queue_step_in($condition, queue_step_of($changed['queue_timeout_action']), $last->isSameNode($queue) ? null : $last);
        }
    }
    $row->encoding = 'UTF-8';                                                               // or a name in Bangla becomes a row of numbers
    return $row->saveXML($row->documentElement);
}

/** The steps of a condition, in their order. */
function queue_steps_in($condition) {
    $steps = array();
    foreach ($condition->childNodes as $node) {
        if ($node instanceof DOMElement) { $steps[] = $node; }
    }
    return $steps;
}

/** Puts a step in, on a line of its own. $before null = behind all others. */
function queue_step_in($condition, $step, $before) {
    $new = $condition->ownerDocument->createElement('action');
    $new->setAttribute('application', $step[0]);
    $new->setAttribute('data', $step[1]);
    $line = $condition->ownerDocument->createTextNode("\n\t\t");
    if ($before !== null) {
        $condition->insertBefore($new, $before);
        $condition->insertBefore($line, $before);
        return;
    }
    $steps = queue_steps_in($condition);
    $behind = end($steps)->nextSibling;
    $condition->insertBefore($line, $behind);
    $condition->insertBefore($new, $behind);
}

function queue_step_out($step) {
    $line = $step->previousSibling;
    if ($line instanceof DOMText && trim($line->data) === '') { $step->parentNode->removeChild($line); }
    $step->parentNode->removeChild($step);
}
