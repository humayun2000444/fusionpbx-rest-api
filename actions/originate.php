<?php
$required_params = array("domain_uuid", "caller_id_number", "destination_a", "destination_b");

function do_action($body) {
  // All three are pasted into the originate command below (unquoted, inside a
  // {..} block and a '&bridge(...)'): digits for the caller ID, an extension or
  // number for each destination - nothing that can add a variable, an argument
  // or a new ESL command.
  if(!rest_is_caller_id_number($body->caller_id_number)) {
    return rest_invalid('caller_id_number', 'digits and + only');
  }
  if(!rest_is_dial_number($body->destination_a)) {
    return rest_invalid('destination_a', 'expected a number or extension');
  }
  if(!rest_is_dial_number($body->destination_b)) {
    return rest_invalid('destination_b', 'expected a number or extension');
  }

  $sql = "SELECT domain_name FROM v_domains WHERE domain_uuid = :domain_uuid";
  $parameters['domain_uuid'] = $body->domain_uuid;
  $database = new database;
  $domain_name = $database->select($sql, $parameters, 'column');
  unset($parameters);
  if(!$domain_name) {
      return array("error" => "domain not found", "code" => 404);
  }
  if(!rest_is_domain_name($domain_name)) {
      return array("error" => "domain name of this domain is not usable", "code" => 500);
  }

  $fp = event_socket_create($_SESSION['event_socket_ip_address'], $_SESSION['event_socket_port'], $_SESSION['event_socket_password']);
  if (!$fp) {
    return array("error" => "internal_server_error", "message" => "failed to connect to FreeSWITCH");
  }

  // An extension sees effective_caller_id_number. An outside route puts outbound_caller_id_number in its place: when that is missing, the
  // server's default goes out (0000000000), and a carrier that checks the caller's number refuses the call.
  $caller = ",effective_caller_id_number=".$body->caller_id_number.",outbound_caller_id_number=".$body->caller_id_number;
  if($body->caller_id_name) {
    $cid_name = rawurlencode($body->caller_id_name);
    $caller .= ",effective_caller_id_name=".$cid_name.",outbound_caller_id_name=".$cid_name;
  }
  $leg_prefix = "{ignore_early_media=true,originate_timeout=30".$caller."}loopback/";
  $leg_suffix = "/".$domain_name;

  $command = "api originate ".$leg_prefix.$body->destination_b.$leg_suffix." '&bridge(".$leg_prefix.$body->destination_a.$leg_suffix.")'";
  $response = event_socket_request($fp, $command);
  $response = explode(" ", $response, 2);
  $success = False;
  $call_uuid = NULL;
  if($response[0] == "+OK") {
    $success = True;
    $call_uuid = trim($response[1]);
  }

  return array("success"=>$success, "call_uuid"=>$call_uuid);
}
