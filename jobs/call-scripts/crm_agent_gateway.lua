--[[
  Agent gateways — send an agent's outbound call by the gateway an
  administrator chose for them, and by the route's own gateway when that one
  is down or refuses the call.

  Run from every outbound route of a company that uses this, as the action
  right before the route's bridge. The CRM adds and removes those rows itself
  through the PBX's rest_api action crm-agent-gateway (Settings > Users >
  Outgoing gateway); the only argument is the route's own dialplan uuid:

    <action application="lua" data="crm_agent_gateway.lua <dialplan_uuid>"/>
    <action application="bridge" data="sofia/gateway/<route gateway>/88$1"/>

  An agent with no assignment, and every call that is not an agent's own
  (broadcasts, dialers, forwarded calls), returns at once and the route
  bridges exactly as before. For an assigned agent this bridges to their
  gateway with the digits the route would have sent — the route's pattern and
  digit form are read here at call time, so they never drift apart. Then:

    answered, busy, no answer, caller hung up  → done; the route's bridge never runs
    gateway down, unreachable, refused, 4xx/5xx → returns; the route's bridge
                                                  (the company default) runs next

  "Refused" is the route's own continue_on_fail list — the causes on which a
  route with a second gateway would try it — plus the gateway-level ones that
  list leaves out (down, unknown, timed out), because for the agent's gateway
  those are exactly when to fall back.

  INSTALL: copy to /usr/share/freeswitch/scripts/crm_agent_gateway.lua
  (www-data or root, readable by FreeSWITCH). Nothing to configure here.
]]

local UUID = "^%x%x%x%x%x%x%x%x%-%x%x%x%x%-%x%x%x%x%-%x%x%x%x%-%x%x%x%x%x%x%x%x%x%x%x%x$"
local GATEWAY_CAUSES = "GATEWAY_DOWN,INVALID_GATEWAY,RECOVERY_ON_TIMER_EXPIRE,SERVICE_UNAVAILABLE,"
  .. "SERVICE_NOT_IMPLEMENTED,FACILITY_REJECTED,CHAN_NOT_IMPLEMENTED,NETWORK_OUT_OF_ORDER,"
  .. "NORMAL_TEMPORARY_FAILURE,CALL_REJECTED"

if not session or not session:ready() then return end

local dialplan_uuid = (argv and argv[1] or ""):lower()
local extension_uuid = (session:getVariable("extension_uuid") or ""):lower()
local domain_uuid = (session:getVariable("domain_uuid") or ""):lower()
-- Set by the directory when one of the company's own extensions places the
-- call; anything else is not an agent's call.
if not (dialplan_uuid:match(UUID) and extension_uuid:match(UUID) and domain_uuid:match(UUID)) then return end

local Database = require "resources.functions.database"
local dbh = Database.new('system')
if not dbh or not dbh:connected() then return end

local gateway = dbh:first_value([[
  SELECT a.gateway_uuid FROM v_crm_agent_gateways a
    JOIN v_gateways g ON g.gateway_uuid = a.gateway_uuid
   WHERE a.extension_uuid = :ext AND a.domain_uuid = :dom
     AND g.domain_uuid = :dom AND g.enabled = 'true']], { ext = extension_uuid, dom = domain_uuid })
local route
if gateway then
  route = dbh:first_row([[
    SELECT (SELECT dialplan_detail_data FROM v_dialplan_details
             WHERE dialplan_uuid = :dp AND dialplan_detail_tag = 'action' AND dialplan_detail_type = 'bridge'
             ORDER BY dialplan_detail_order LIMIT 1) AS bridge,
           (SELECT dialplan_detail_data FROM v_dialplan_details
             WHERE dialplan_uuid = :dp AND dialplan_detail_tag = 'condition' AND dialplan_detail_type = 'destination_number'
             ORDER BY dialplan_detail_order LIMIT 1) AS pattern]], { dp = dialplan_uuid })
end
dbh:release()
if not gateway or not route or not route.bridge or not route.pattern then return end

gateway = tostring(gateway):lower()
local route_gateway, form = tostring(route.bridge):match("^sofia/gateway/([%x%-]+)/(.+)$")
if not route_gateway or route_gateway:lower() == gateway then return end   -- already that gateway

-- The digits exactly as the route would send them: its pattern applied to the
-- dialled number, substituted into its digit form (88$1, $1$2, ...).
local dest = session:getVariable("destination_number") or ""
local pattern = tostring(route.pattern)
if dest:find("~", 1, true) or pattern:find("~", 1, true) or form:find("~", 1, true) then return end
local api = freeswitch.API()
if api:execute("regex", "m:~" .. dest .. "~" .. pattern) ~= "true" then return end
local digits = api:execute("regex", "m:~" .. dest .. "~" .. pattern .. "~" .. form)
if not digits or digits == "" or digits:find("[^%w%+%*#]") then return end

local route_cof = session:getVariable("continue_on_fail") or ""
local cof = route_cof
if route_cof:lower() ~= "true" then
  cof = (route_cof ~= "" and route_cof .. "," or "") .. GATEWAY_CAUSES
end
session:setVariable("crm_agent_gateway", gateway)
session:setVariable("continue_on_fail", cof)
session:setVariable("hangup_after_bridge", "true")
freeswitch.consoleLog("INFO", string.format("[crm_agent_gateway] extension %s calls out by its own gateway %s\n",
  extension_uuid, gateway))

session:execute("bridge", "sofia/gateway/" .. gateway .. "/" .. digits)

-- Answered (hangup_after_bridge ended it), or a final cause such as busy or no
-- answer (the bridge hung up the call itself): nothing left to do.
if not session:ready() then return end

local cause = session:getVariable("originate_disposition") or "unknown"
session:setVariable("continue_on_fail", route_cof)
session:setVariable("crm_agent_gateway_fallback", cause)
freeswitch.consoleLog("NOTICE", string.format(
  "[crm_agent_gateway] gateway %s failed (%s); trying the route's own gateway %s\n", gateway, cause, route_gateway))
