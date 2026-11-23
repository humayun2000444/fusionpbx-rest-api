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

/*
 * "Record Calls" on an inbound route.
 *
 * The GUI (destination_edit.php) writes seven rows when destination_record is
 * true. The XML and the detail rows carry the same rows in a slightly
 * different order, and both are mirrored here exactly:
 *
 *   XML:     record_path, record_name, record_append, record_in_progress,
 *            recording_follow_transfer, record_stereo_swap, record_session
 *            - right after domain_name (and the caller id name prefix),
 *              before hold music / ringback / the routing action;
 *   details: the same, with record_stereo_swap before
 *            recording_follow_transfer - after ringback/accountcode/hold
 *            music, before the routing action.
 *
 * The REST actions used to write the record rows into the details only, never
 * into dialplan_xml, which is what FreeSWITCH runs - so "Record Calls" on a
 * route saved through the API recorded nothing.
 *
 * Setting record_path here also stops the global user_record dialplan from
 * starting a second recording when the answering extension records too (its
 * last block requires an empty ${record_path}).
 */

if (!function_exists('destination_is_true')) {
	/** "true"/true/1 from any client; the column itself holds "true"/"false". */
	function destination_is_true($v) {
		if ($v === true || $v === 1) { return true; }
		return is_string($v) && in_array(strtolower(trim($v)), array('true', '1', 't', 'yes', 'on'), true);
	}
}

if (!function_exists('destination_record_extension')) {
	/** The GUI's $record_extension: call_recordings / record_extension, default mp3. */
	function destination_record_extension() {
		$database = new database;
		$row = $database->select(
			"SELECT default_setting_value FROM v_default_settings "
			."WHERE default_setting_category = 'call_recordings' "
			."AND default_setting_subcategory = 'record_extension' "
			."AND default_setting_enabled = 'true' LIMIT 1",
			null, "row"
		);
		$ext = !empty($row['default_setting_value']) ? trim($row['default_setting_value']) : 'mp3';
		return preg_match('/^[A-Za-z0-9]+$/', $ext) ? $ext : 'mp3';
	}
}

if (!function_exists('destination_record_rows')) {
	/**
	 * The GUI's record rows as array(application, data, inline), in the order of
	 * $for = 'xml' or 'details'. Empty when $record is off.
	 */
	function destination_record_rows($record, $record_extension, $for) {
		if (!$record) { return array(); }
		$path   = array('set', 'record_path=${recordings_dir}/${domain_name}/archive/${strftime(%Y)}/${strftime(%b)}/${strftime(%d)}', 'true');
		$name   = array('set', 'record_name=${uuid}.' . $record_extension, 'true');
		$append = array('set', 'record_append=true', 'true');
		$inprog = array('set', 'record_in_progress=true', 'true');
		$follow = array('set', 'recording_follow_transfer=true', 'true');
		$swap   = array('set', 'record_stereo_swap=true', 'true');
		$start  = array('record_session', '${record_path}/${record_name}', 'false');
		return $for === 'xml'
			? array($path, $name, $append, $inprog, $follow, $swap, $start)
			: array($path, $name, $append, $inprog, $swap, $follow, $start);
	}
}

if (!function_exists('destination_record_xml')) {
	/** The record rows as the GUI's XML lines (tab-indented like the REST XML). */
	function destination_record_xml($record, $record_extension) {
		$xml = '';
		foreach (destination_record_rows($record, $record_extension, 'xml') as $r) {
			$xml .= "\t\t" . '<action application="' . $r[0] . '" data="' . htmlspecialchars($r[1]) . '" inline="' . $r[2] . '"/>' . "\n";
		}
		return $xml;
	}
}
