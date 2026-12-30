<?php

/**
 * busy-announcement-helper.php
 *
 * The per-extension "busy announcement": a caller to an extension that is
 * already on a call hears a message, then voicemail (jobs/busy-announcement).
 *
 * It is stored the way the FusionPBX GUI stores any per-extension variable:
 * an Extension Setting (v_extension_settings, type "variable", name
 * "busy_announcement"), written through the ORM with the GUI's app_uuid and
 * followed by the GUI's directory cache clear (app/extension_settings/
 * extension_setting_edit.php). The directory hands it to the dialplan as
 * ${user_data <ext>@<domain> var busy_announcement}, so a value set in the GUI
 * and one set here behave the same.
 *
 * Values:
 *   ''          off (the setting is removed)
 *   'default'   the default message
 *   '/abs/path' one of the extension's own domain's recordings
 */

require_once __DIR__ . '/destination-helper.php';

if (!function_exists('busy_announcement_resolve')) {
	/**
	 * Check a value from a client and turn it into what is stored.
	 * Accepts off/false/'' (off), default/true/on (default message),
	 * "recording:<uuid>" (resolved against THIS domain's recordings, as the
	 * ringback and hold music fields do) or a stored absolute path.
	 * Returns array(value, error).
	 */
	function busy_announcement_resolve($value, $domain_uuid, $domain_name) {
		if ($value === true) { $value = 'default'; }
		if ($value === false || $value === null) { $value = ''; }
		$value = trim((string) $value);
		$lower = strtolower($value);

		if ($lower === '' || $lower === 'off' || $lower === 'false' || $lower === '0') { return array('', null); }
		if ($lower === 'default' || $lower === 'true' || $lower === 'on' || $lower === '1') { return array('default', null); }
		if ($domain_name === '') { return array('', 'busy announcement: unknown domain'); }

		$database = new database;
		$rec_prefix = destination_recordings_dir() . '/' . $domain_name . '/';

		if (preg_match('/^recording:([0-9a-fA-F-]{36})$/', $value, $m)) {
			$rec = $database->select(
				"SELECT recording_filename FROM v_recordings WHERE recording_uuid = :recording_uuid AND domain_uuid = :domain_uuid",
				array("recording_uuid" => $m[1], "domain_uuid" => $domain_uuid), "row");
			if (empty($rec['recording_filename'])) {
				return array('', 'busy announcement: that recording does not exist in this domain');
			}
			return array($rec_prefix . $rec['recording_filename'], null);
		}

		if (strpos($value, $rec_prefix) === 0) {
			$n = $database->select(
				"SELECT count(*) FROM v_recordings WHERE domain_uuid = :domain_uuid AND recording_filename = :file",
				array("domain_uuid" => $domain_uuid, "file" => substr($value, strlen($rec_prefix))), "column");
			if ((int) $n > 0) { return array($value, null); }
			return array('', 'busy announcement: that recording does not exist in this domain');
		}

		return array('', 'busy announcement: use off, default, or one of this domain\'s recordings');
	}
}

if (!function_exists('busy_announcement_values')) {
	/** extension_uuid => stored value, for the enabled settings of a domain */
	function busy_announcement_values($domain_uuid) {
		$rows = (new database)->select(
			"SELECT extension_uuid, extension_setting_value FROM v_extension_settings "
			."WHERE domain_uuid = :domain_uuid AND extension_setting_name = 'busy_announcement' "
			."AND extension_setting_type = 'variable' AND extension_setting_enabled = 'true' "
			."ORDER BY insert_date",
			array("domain_uuid" => $domain_uuid), "all");
		$map = array();
		foreach (($rows ?: array()) as $r) {
			if (!isset($map[$r['extension_uuid']])) { $map[$r['extension_uuid']] = (string) $r['extension_setting_value']; }
		}
		return $map;
	}
}

if (!function_exists('busy_announcement_save')) {
	/**
	 * Store a resolved value for one extension: '' removes the setting.
	 * Returns null on success, or the error. The caller clears the
	 * directory cache (call-forward-update.php already does).
	 */
	function busy_announcement_save($extension_uuid, $domain_uuid, $value) {
		$database = new database;
		$rows = $database->select(
			"SELECT extension_setting_uuid FROM v_extension_settings "
			."WHERE extension_uuid = :extension_uuid AND extension_setting_name = 'busy_announcement' ORDER BY insert_date",
			array("extension_uuid" => $extension_uuid), "all") ?: array();

		// The ORM gates on the GUI's permissions; there is no logged-in user
		// over REST, so grant them for this save only, as call-forward-update does.
		$permission = permissions::new();
		foreach (array('extension_setting_add', 'extension_setting_edit', 'extension_setting_delete') as $p) {
			$permission->add($p, 'temp');
		}

		$delete = array();
		$keep = null;
		if ($value !== '' && !empty($rows)) {
			$keep = $rows[0]['extension_setting_uuid'];
			$rows = array_slice($rows, 1);
		}
		foreach ($rows as $i => $r) {
			$delete['extension_settings'][$i]['extension_setting_uuid'] = $r['extension_setting_uuid'];
		}
		if ($delete) {
			$db = new database;
			$db->app_name = 'extension settings';
			$db->app_uuid = '1416a250-f6e1-4edc-91a6-5c9b883638fd';
			$db->delete($delete);
		}

		if ($value !== '') {
			$uuid = $keep ?: uuid();
			$array['extension_settings'][0]['extension_setting_uuid'] = $uuid;
			$array['extension_settings'][0]['extension_uuid'] = $extension_uuid;
			$array['extension_settings'][0]['domain_uuid'] = $domain_uuid;
			$array['extension_settings'][0]['extension_setting_type'] = 'variable';
			$array['extension_settings'][0]['extension_setting_name'] = 'busy_announcement';
			$array['extension_settings'][0]['extension_setting_value'] = $value;
			$array['extension_settings'][0]['extension_setting_enabled'] = 'true';
			$array['extension_settings'][0]['extension_setting_description'] = 'Busy announcement: a caller hears a message when this extension is already on a call';
			$db = new database;
			$db->app_name = 'extension settings';
			$db->app_uuid = '1416a250-f6e1-4edc-91a6-5c9b883638fd';
			$db->save($array);
		}

		foreach (array('extension_setting_add', 'extension_setting_edit', 'extension_setting_delete') as $p) {
			$permission->delete($p, 'temp');
		}

		// confirm it landed, so a refused save is never reported as a success
		$now = $database->select(
			"SELECT extension_setting_value FROM v_extension_settings "
			."WHERE extension_uuid = :extension_uuid AND extension_setting_name = 'busy_announcement' "
			."AND extension_setting_type = 'variable' AND extension_setting_enabled = 'true'",
			array("extension_uuid" => $extension_uuid), "all") ?: array();
		if ($value === '' && count($now) === 0) { return null; }
		if ($value !== '' && count($now) === 1 && (string) $now[0]['extension_setting_value'] === $value) { return null; }
		return 'the busy announcement was not saved';
	}
}
