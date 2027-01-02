-- Refresh toll_allow from database on every outbound call
-- This overrides the stale registration-cached value
-- 2026-12-04: uses FusionPBX's Database class, which reads /etc/fusionpbx/config.conf,
-- instead of a hard-coded DSN with the database password; the query is parameterised.
local caller = session:getVariable("caller_id_number")
local domain = session:getVariable("domain_name")

if caller and domain then
    local Database = require "resources.functions.database"
    local dbh = Database.new('system')
    if dbh and dbh:connected() then
        local sql = "SELECT e.toll_allow FROM v_extensions e JOIN v_domains d ON e.domain_uuid = d.domain_uuid WHERE e.extension = :extension AND d.domain_name = :domain_name AND e.enabled = 'true' LIMIT 1"
        dbh:query(sql, {extension = caller, domain_name = domain}, function(row)
            if row.toll_allow and row.toll_allow ~= "" then
                session:setVariable("toll_allow", row.toll_allow)
                freeswitch.consoleLog("NOTICE", "[set_toll_allow] Refreshed toll_allow=" .. row.toll_allow .. " for " .. caller .. "@" .. domain .. "\n")
            end
        end)
        dbh:release()
    else
        freeswitch.consoleLog("ERR", "[set_toll_allow] Failed to connect to database\n")
    end
end
