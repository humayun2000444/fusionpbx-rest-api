<?php

$required_params = array("extensionUuid");

function do_action($body) {
    global $domain_uuid;

    $db_domain_uuid = isset($body->domain_uuid) ? $body->domain_uuid :
                     (isset($body->domainUuid) ? $body->domainUuid : $domain_uuid);

    $extension_uuid = isset($body->extensionUuid) ? $body->extensionUuid :
                     (isset($body->extension_uuid) ? $body->extension_uuid : null);

    if (empty($extension_uuid)) {
        return array(
            "success" => false,
            "error" => "extensionUuid is required"
        );
    }

    $database = new database;

    // Verify extension exists and belongs to domain
    $check_sql = "SELECT extension_uuid, toll_allow FROM v_extensions
                  WHERE extension_uuid = :extension_uuid AND domain_uuid = :domain_uuid";
    $check_result = $database->select($check_sql, array(
        "extension_uuid" => $extension_uuid,
        "domain_uuid" => $db_domain_uuid
    ), "row");

    if (empty($check_result)) {
        return array(
            "success" => false,
            "error" => "Extension not found or access denied"
        );
    }

    // Build toll_allow string from permissions
    $permissions = array();

    // Check for individual permission flags
    $local = isset($body->local) ? $body->local :
            (isset($body->permissions->local) ? $body->permissions->local : null);
    $domestic = isset($body->domestic) ? $body->domestic :
               (isset($body->permissions->domestic) ? $body->permissions->domestic :
               (isset($body->nationwide) ? $body->nationwide :
               (isset($body->permissions->nationwide) ? $body->permissions->nationwide : null)));
    $international = isset($body->international) ? $body->international :
                    (isset($body->permissions->international) ? $body->permissions->international : null);
    $emergency = isset($body->emergency) ? $body->emergency :
                (isset($body->permissions->emergency) ? $body->permissions->emergency : null);

    // If toll_allow is provided directly, use it
    if (isset($body->toll_allow) || isset($body->tollAllow)) {
        $toll_allow = isset($body->toll_allow) ? $body->toll_allow : $body->tollAllow;
    } else {
        // Build from individual permissions
        if ($local === true || $local === 'true' || $local === '1') {
            $permissions[] = 'local';
        }
        if ($domestic === true || $domestic === 'true' || $domestic === '1') {
            $permissions[] = 'domestic';
        }
        if ($international === true || $international === 'true' || $international === '1') {
            $permissions[] = 'international';
        }
        if ($emergency === true || $emergency === 'true' || $emergency === '1') {
            $permissions[] = 'emergency';
        }

        $toll_allow = implode(',', $permissions);
    }

    // toll_allow is written into the extension's directory entry, which the
    // switch reads as XML: class names only (local,domestic,...).
    if (!rest_is_toll_allow($toll_allow)) {
        return array(
            "success" => false,
            "error" => "invalid toll_allow: letters, digits and _ . : , - only",
            "code" => 400
        );
    }

    // Update extension
    $sql = "UPDATE v_extensions SET toll_allow = :toll_allow, update_date = NOW()
            WHERE extension_uuid = :extension_uuid AND domain_uuid = :domain_uuid";

    $parameters = array(
        "toll_allow" => $toll_allow,
        "extension_uuid" => $extension_uuid,
        "domain_uuid" => $db_domain_uuid
    );

    try {
        $database->execute($sql, $parameters);
    } catch (Exception $e) {
        return array(
            "success" => false,
            "error" => "Failed to update call permissions: " . $e->getMessage()
        );
    }

    // Clear cache and reload XML so FreeSWITCH picks up the change
    $cache_dir = $_SESSION['server']['temp']['dir'] ?? '/var/cache/fusionpbx';
    if (is_dir($cache_dir)) {
        array_map('unlink', glob($cache_dir . '/*'));
    }
    exec("fs_cli -x " . escapeshellarg("reloadxml") . " 2>/dev/null");

    // Get extension number and domain to flush registration
    $ext_sql = "SELECT e.extension, e.number_alias, e.user_context, d.domain_name FROM v_extensions e JOIN v_domains d ON e.domain_uuid = d.domain_uuid WHERE e.extension_uuid = :extension_uuid";
    $ext_row = $database->select($ext_sql, array("extension_uuid" => $extension_uuid), "row");
    if (!empty($ext_row)) {
        $ext = $ext_row['extension'];
        $domain = $ext_row['domain_name'];
        // As the extension page does. The files are gone already, but only FusionPBX's class tells other servers, and RouteSphere, that
        // this extension has changed.
        $context = $ext_row['user_context'] ?: $domain;
        $cache = new cache;
        foreach (array($ext, $ext_row['number_alias']) as $user) {
            if (rest_is_extension($user) && rest_is_context($context)) { $cache->delete("directory:" . $user . "@" . $context); }
        }
        // Both come from the database, not from this request, but they were
        // pasted into a shell command unquoted: an extension or domain stored
        // with a quote or ; in it ran as a shell command here. Check them and
        // pass the whole fs_cli command as one shell argument.
        if (rest_is_extension($ext) && rest_is_domain_name($domain)) {
            exec("fs_cli -x " . escapeshellarg("sofia profile internal flush_inbound_reg " . $ext . "@" . $domain . " reboot") . " 2>/dev/null");
        }
    }

    // Parse the updated toll_allow for response
    $permissionsList = array_map('trim', explode(',', $toll_allow));

    return array(
        "success" => true,
        "message" => "Call permissions updated successfully",
        "extensionUuid" => $extension_uuid,
        "tollAllow" => $toll_allow,
        "permissions" => array(
            'local' => in_array('local', $permissionsList),
            'domestic' => in_array('domestic', $permissionsList),
            'international' => in_array('international', $permissionsList),
            'emergency' => in_array('emergency', $permissionsList),
        )
    );
}
