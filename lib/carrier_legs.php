<?php
/**
 * What FreeSWITCH says about a running call, for an answer that a customer gets.
 *
 * On a FreeSWITCH that it shares with FusionPBX, RouteSphere calls the carrier itself, without a gateway. The carrier's address would then
 * stand in the answer. RouteSphere gives each of its legs a name without the address:
 *
 *     [origination_channel_name=sofia/external/8801700000000]sofia/external/sip:8801700000000@<address>
 */

/** What the call runs: the legs' names in the place of what is dialled. Everything else comes back as it is. */
function dialled_without_address($application_data) {
	return preg_match_all('/\[origination_channel_name=([^\],]+)/', (string) $application_data, $legs)
		? implode('|', array_unique($legs[1])) : $application_data;
}

/** Whether the leg is one that RouteSphere made to a carrier. $channel = the leg's uuid_dump. */
function is_leg_to_carrier($channel) {
	return !empty($channel['variable_origination_channel_name']);
}
?>
