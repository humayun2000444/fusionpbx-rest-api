-- Speed dial: a phone dials *0 to *999, and the call goes on to the number that is stored for that code.
-- The row "Speed Dial" of a domain runs it (actions/speed-dial-dialplan.php):
--
--     lua speed-dial-lookup.lua <digits> others-follow
--
-- "others-follow" = this row lets the rows after it count too. Then a code without a speed dial can be one of FusionPBX's own, like
-- *97 for the voicemail, and the script leaves the call to them. A row without that word is the last one, so the script says that
-- there is no such code.
-- Installed by install.sh of this folder to the scripts folder of FreeSWITCH. See README.md.
--
-- What a caller or a customer can choose (the caller's number, the stored number) is used in two ways only:
--   in a query      as a parameter, never as a part of its text
--   in a command    after a check: a stored number with a space in it would give "transfer" a dialplan of its own

local Database = require "resources.functions.database"

local function log(level, text) freeswitch.consoleLog(level, "[speed-dial] " .. text .. "\n") end

-- The same rule as rest_is_dial_number() of the API: no space, no quote, nothing that FreeSWITCH would expand
local function is_number(v)
    return v ~= nil and #v <= 64 and v:match("^[%w*#+][%w_.*#+-]*$") ~= nil
end

-- Somebody's number, or "" when it cannot be one. No extension has the number "", so "" finds nobody
local function somebody(variable)
    local v = session:getVariable(variable)
    return is_number(v) and v or ""
end

local digits = (argv[1] or ""):match("^%d%d?%d?$")
local domain_name = session:getVariable("domain_name") or ""
local domain_uuid = session:getVariable("domain_uuid") or ""

if not digits or domain_name == "" then
    session:execute("playback", "misc/error.wav")
    return
end

local code = "*" .. digits
local others_follow = argv[2] == "others-follow"

-- Who calls? After a blind transfer the caller's number is still that of the first caller, so the others are asked too
local caller = {
    domain_uuid = domain_uuid,
    code        = code,
    number      = somebody("caller_id_number"),
    sip_from    = somebody("sip_from_user"),
    dialed      = somebody("dialed_extension"),
    referred_by = somebody("referred_by_user"),
}

log("NOTICE", "Looking up " .. code .. " for ext " .. caller.number .. " referred_by=" .. caller.referred_by
    .. " sip_from=" .. caller.sip_from .. " dialed_ext=" .. caller.dialed .. " in domain " .. domain_name)

local dbh = Database.new("system")
if not dbh then
    log("ERR", "Database connection failed")
    session:execute("playback", "misc/error.wav")
    return
end

-- The caller's own speed dial comes first, then the one of the whole domain
local found = dbh:first_row([[
    select sd.speed_dial_number, sd.speed_dial_label
    from v_speed_dials sd join v_extensions e on sd.extension_uuid = e.extension_uuid
    where sd.domain_uuid = :domain_uuid and sd.speed_dial_code = :code
    and sd.speed_dial_type = 'personal' and sd.enabled = 'true'
    and e.extension in (:number, :sip_from, :dialed)
    limit 1]], caller)
    or dbh:first_row([[
    select speed_dial_number, speed_dial_label
    from v_speed_dials
    where domain_uuid = :domain_uuid and speed_dial_code = :code
    and speed_dial_type = 'domain' and enabled = 'true' and extension_uuid is null
    limit 1]], caller)

local destination = found and found.speed_dial_number
if not found and others_follow then
    dbh:release()
    log("NOTICE", code .. " is no speed dial here, the other codes follow")
    return
end
if destination and not is_number(destination) then
    log("ERR", code .. " of domain " .. domain_name .. " leads to something that is not a number. It is not called")
    destination = nil
end

-- A secretary reaches the boss directly. Through the dialplan the call would come back to the secretary
local to_own_boss = false
if destination then
    caller.destination = destination
    to_own_boss = dbh:first_row([[
        select boss_extension from v_boss_secretary
        where domain_uuid = :domain_uuid and boss_extension = :destination and enabled = 'true'
        and secretary_extension in (:number, :referred_by, :sip_from, :dialed)
        limit 1]], caller) ~= nil
end

dbh:release()

if not destination then
    log("WARNING", "No speed dial found for " .. code)
    session:execute("playback", "ivr/ivr-that_was_an_invalid_entry.wav")
    session:execute("sleep", "1000")
    session:hangup("UNALLOCATED_NUMBER")
    return
end

log("NOTICE", code .. " -> " .. destination)

if to_own_boss then
    log("NOTICE", "Secretary " .. caller.number .. " -> Boss " .. destination .. " (direct bridge)")
    session:setVariable("hangup_after_bridge", "true")
    session:setVariable("call_timeout", "30")
    session:execute("bridge", "user/" .. destination .. "@" .. domain_name)
    if session:ready() then session:hangup() end        -- it is over, also when other rows follow
else
    session:execute("transfer", destination .. " XML " .. domain_name)
end
