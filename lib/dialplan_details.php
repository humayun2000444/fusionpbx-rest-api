<?php

/**
 * FusionPBX keeps a dialplan entry twice: the XML, which FreeSWITCH runs (and RouteSphere reads), and the detail rows, out of which
 * FusionPBX's page makes the XML anew when somebody saves the entry there. A step that is only in the XML is lost then, and so is the
 * whole entry when it has no detail rows at all.
 */

/**
 * Write the detail rows of an entry, in place of those it has.
 *
 * @param array $details one for each condition and action, in the order of the XML: array(tag, type, data, group, break).
 *                       A group is a condition with its actions. Without group and break: group 0, and FreeSWITCH's own break (on-false)
 */
function dialplan_details_write($database, $domain_uuid, $dialplan_uuid, $details) {
    $database->execute("DELETE FROM v_dialplan_details WHERE dialplan_uuid = :dialplan", array("dialplan" => $dialplan_uuid));
    $order = 0;
    foreach ($details as $detail) {
        $order += 10;
        $database->execute("INSERT INTO v_dialplan_details (
                dialplan_detail_uuid, domain_uuid, dialplan_uuid, dialplan_detail_tag, dialplan_detail_type, dialplan_detail_data,
                dialplan_detail_group, dialplan_detail_break, dialplan_detail_order, dialplan_detail_enabled, insert_date
            ) VALUES (
                :uuid, :domain, :dialplan, :tag, :type, :data, :group, :break, :order, 'true', NOW()
            )", array(
            "uuid" => uuid(), "domain" => $domain_uuid, "dialplan" => $dialplan_uuid,
            "tag" => $detail[0], "type" => $detail[1], "data" => $detail[2],
            "group" => isset($detail[3]) ? $detail[3] : 0, "break" => isset($detail[4]) ? $detail[4] : null, "order" => $order
        ));
    }
}

/** The detail rows that say the same as the XML of one entry, for dialplan_details_write. Each condition is a group of its own. */
function dialplan_details_of($xml) {
    $details = array();
    $group = 0;
    foreach (simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET)->condition as $condition) {
        $group++;
        $details[] = array('condition', (string) $condition['field'], (string) $condition['expression'], $group, isset($condition['break']) ? (string) $condition['break'] : null);
        foreach ($condition->children() as $step) {
            $details[] = array($step->getName(), (string) $step['application'], (string) $step['data'], $group);
        }
    }
    return $details;
}
