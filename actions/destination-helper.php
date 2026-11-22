<?php

/**
 * destination-helper.php
 *
 * Shared by destination-create.php and destination-update.php: the ringback an
 * inbound route (destination) plays, checked and written the way the FusionPBX
 * GUI does it in app/destinations/destination_edit.php.
 *
 * What the GUI does with destination_ringback:
 *  - accepts it only if ringbacks::valid() knows it (app/switch/resources/
 *    classes/ringbacks.php): a ${ringtone} or ${tone} from v_vars, a music on
 *    hold stream, one of this domain's recordings as an absolute path, or a
 *    stream location;
 *  - writes two detail rows, "set ringback=<v>" and "set transfer_ringback=<v>",
 *    inline, after the record rows and before the routing action;
 *  - writes the same two into dialplan_xml as inline "export" actions. That XML
 *    is what FreeSWITCH runs; the detail rows only feed the GUI's editor.
 *
 * Because they are exported on the inbound leg, every call to the number hears
 * that ringback, wherever it is routed: an extension, a ring group with no
 * ringback of its own, a queue. A ring group or IVR that sets its own ringback
 * still overrides it for its part of the call.
 */

if (!function_exists('destination_ringback_resolve')) {
	/**
	 * Check a ringback value from a client and turn it into what the GUI stores.
	 *
	 * Besides everything ringbacks::valid() accepts, "recording:<uuid>" is taken
	 * and resolved against THIS domain's recordings, the contract ivr-update.php
	 * and extension-update.php already use. A browser cannot build the absolute
	 * path itself: the recordings directory is a server-side setting.
	 *
	 * Returns array(value, error). value '' means no ringback. error is null
	 * when the value is usable. Unlike the GUI, which silently drops a value it
	 * does not recognise, an unknown value is an error here so the caller finds
	 * out instead of saving a route that plays nothing.
	 */
	function destination_ringback_resolve($value, $domain_uuid) {
		$value = is_string($value) ? trim($value) : '';
		if ($value === '') { return array('', null); }

		$database = new database;
		$dom = $database->select(
			"SELECT domain_name FROM v_domains WHERE domain_uuid = :domain_uuid",
			array("domain_uuid" => $domain_uuid), "row"
		);
		$domain_name = !empty($dom['domain_name']) ? $dom['domain_name'] : '';
		if ($domain_name === '') { return array('', 'ringback: unknown domain'); }

		$rec_prefix = destination_recordings_dir().'/'.$domain_name.'/';

		// recording:<uuid> -> the absolute path list_recordings() keys it by
		if (preg_match('/^recording:([0-9a-fA-F-]{36})$/', $value, $m)) {
			$rec = $database->select(
				"SELECT recording_filename FROM v_recordings "
				."WHERE recording_uuid = :recording_uuid AND domain_uuid = :domain_uuid",
				array("recording_uuid" => $m[1], "domain_uuid" => $domain_uuid), "row"
			);
			if (empty($rec['recording_filename'])) {
				return array('', 'ringback: that recording does not exist in this domain');
			}
			return array($rec_prefix.$rec['recording_filename'], null);
		}

		// ${name}: a ringtone or a tone
		if (preg_match('/^\$\{([A-Za-z0-9_.-]+)\}$/', $value, $m)) {
			$n = $database->select(
				"SELECT count(*) FROM v_vars "
				."WHERE var_category IN ('Ringtones', 'Tones') AND var_name = :var_name",
				array("var_name" => $m[1]), "column"
			);
			if ((int) $n > 0) { return array($value, null); }
			return array('', 'ringback: unknown tone '.$value);
		}

		// local_stream://<name> (global) or local_stream://<domain>/<name>
		if (strpos($value, 'local_stream://') === 0) {
			$name = substr($value, strlen('local_stream://'));
			$n = $database->select(
				"SELECT count(*) FROM v_music_on_hold m "
				."LEFT JOIN v_domains d ON d.domain_uuid = m.domain_uuid "
				."WHERE (m.domain_uuid IS NULL AND m.music_on_hold_name = :name) "
				."OR (m.domain_uuid = :domain_uuid AND d.domain_name || '/' || m.music_on_hold_name = :name)",
				array("name" => $name, "domain_uuid" => $domain_uuid), "column"
			);
			if ((int) $n > 0) { return array($value, null); }
			return array('', 'ringback: unknown music on hold '.$value);
		}

		// an absolute path to one of this domain's recordings
		if (strpos($value, $rec_prefix) === 0) {
			$file = substr($value, strlen($rec_prefix));
			$n = $database->select(
				"SELECT count(*) FROM v_recordings "
				."WHERE domain_uuid = :domain_uuid AND recording_filename = :file",
				array("domain_uuid" => $domain_uuid, "file" => $file), "column"
			);
			if ((int) $n > 0) { return array($value, null); }
			return array('', 'ringback: that recording does not exist in this domain');
		}

		// a stream (only if this install has the streams app's table)
		$has_streams = $database->select("SELECT to_regclass('public.v_streams') IS NOT NULL", null, "column");
		if ($has_streams === true || $has_streams === 't' || $has_streams === 'true' || $has_streams === 1) {
			$n = $database->select(
				"SELECT count(*) FROM v_streams "
				."WHERE stream_location = :value AND stream_enabled = 'true' "
				."AND (domain_uuid = :domain_uuid OR domain_uuid IS NULL)",
				array("value" => $value, "domain_uuid" => $domain_uuid), "column"
			);
			if ((int) $n > 0) { return array($value, null); }
		}

		return array('', 'ringback: not a ringtone, music on hold, recording or stream available to this domain');
	}
}

if (!function_exists('destination_recordings_dir')) {
	/** The recordings directory the GUI uses (switch / recordings / dir). */
	function destination_recordings_dir() {
		$database = new database;
		$row = $database->select(
			"SELECT default_setting_value FROM v_default_settings "
			."WHERE default_setting_category = 'switch' "
			."AND default_setting_subcategory = 'recordings' "
			."AND default_setting_enabled = 'true' LIMIT 1",
			null, "row"
		);
		return !empty($row['default_setting_value'])
			? rtrim($row['default_setting_value'], '/')
			: '/var/lib/freeswitch/recordings';
	}
}

if (!function_exists('destination_ringback_variables')) {
	/**
	 * The variables the GUI sets for a ringback, in its order. Empty when there
	 * is no ringback. The detail rows use them with "set", the XML with
	 * "export", exactly as destination_edit.php does.
	 */
	function destination_ringback_variables($ringback) {
		$ringback = is_string($ringback) ? trim($ringback) : '';
		if ($ringback === '') { return array(); }
		return array('ringback='.$ringback, 'transfer_ringback='.$ringback);
	}
}
