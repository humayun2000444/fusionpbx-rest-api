--[[
  Caller priority — give VIP callers a head start in the queue.

  Run from ONE dialplan entry per company domain ("crm-caller-priority",
  order 85, continue=true), which the CRM creates and removes itself through
  the PBX's rest_api action crm-caller-priority when an administrator switches
  Settings > Caller priority on or off. The entry passes the CRM's signed
  lookup URL as the only argument:

    <action application="lua" data="crm_caller_priority.lua http://…/pbx/caller-priority?tenant=…&t=…"/>

  This asks the CRM how important the caller is and sets cc_base_score, which
  mod_callcenter adds to the seconds a caller has waited when it chooses who to
  answer next. It never answers, plays, transfers or hangs up: whatever the CRM
  says, or fails to say, the call carries on to its menu or queue exactly as
  before. A slow or absent CRM costs at most the curl timeout below, while the
  caller still hears ringing.

  INSTALL: copy to /usr/share/freeswitch/scripts/crm_caller_priority.lua
  (www-data or root, readable by FreeSWITCH). Nothing to configure here.
]]

local TIMEOUT = "1.5"   -- seconds, for the whole lookup

if not session or not session:ready() then return end
-- Once per call: a caller transferred from the menu into a queue is not
-- looked up again (the dialplan condition checks this variable too).
if session:getVariable("crm_priority_checked") == "true" then return end
session:setVariable("crm_priority_checked", "true")

local url = argv and argv[1] or ""
-- The URL came from the CRM through the dialplan; still, it goes into a shell
-- command, so anything but a plain http(s) URL is refused.
if not url:match("^https?://[%w%.%-:%[%]]+[%w%._~%-/]*%?[%w%._~%-=&%%]+$") then
  freeswitch.consoleLog("WARNING", "[crm_caller_priority] refusing malformed lookup URL\n")
  return
end

local number = (session:getVariable("caller_id_number") or ""):gsub("[^%d%+]", "")
if number == "" then return end           -- withheld: nobody to recognise
number = number:gsub("%+", "%%2B")

local cmd = string.format("curl -s -m %s '%s&caller=%s'", TIMEOUT, url, number)
local pipe = io.popen(cmd)
local body = pipe and pipe:read("*a") or ""
if pipe then pipe:close() end

local score = tonumber(body:match('"score"%s*:%s*(%d+)') or "0") or 0
local tier = body:match('"tier"%s*:%s*"(%a+)"') or "normal"
session:setVariable("crm_priority", tier)
if score > 0 then
  session:setVariable("cc_base_score", tostring(score))
  freeswitch.consoleLog("INFO", string.format(
    "[crm_caller_priority] %s caller, queue head start %ds\n", tier, score))
end
