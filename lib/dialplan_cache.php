<?php

/**
 * FreeSWITCH gets the dialplan of a domain as a text from FusionPBX's cache, and that text never
 * expires. Whoever changes a row of v_dialplans has to clear it, or calls go on as before.
 */

/**
 * Clear it with FusionPBX's own class, as its pages do. The class also sends an event (fusion::file
 * or fusion::memcache). Where RouteSphere runs the calls, it hears of the change by that event, so
 * it is not enough to delete the file.
 */
function dialplan_cache_clear($domain_name) {
    // the name comes from the database and becomes part of a file path: only a plain domain name
    if (!rest_is_domain_name($domain_name)) { return; }
    $cache = new cache;
    $cache->delete("dialplan:" . $domain_name);
    // the class leaves the file where it is when FreeSWITCH does not answer
    $cache_file = '/var/cache/fusionpbx/dialplan.' . $domain_name;
    if (file_exists($cache_file)) { @unlink($cache_file); }
}
