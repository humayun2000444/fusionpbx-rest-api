-- order-confirm-hangup.lua
-- Runs as an api_hangup_hook (set in oc_originate) the instant the outbound
-- customer leg hangs up -- answered or not. API mode: there is NO session; the
-- call uuid and the ACTUAL hangup cause arrive as argv (FreeSWITCH expands
-- ${oc_call_uuid} / ${hangup_cause} at hangup time).
--
-- Purpose: record the real hangup_cause immediately so reconciliation is exact,
-- and move a call that never reached a human (still 'calling'/'ringing') to its
-- terminal status right away -- instead of waiting ~60-90s for the worker's CDR
-- backstop. Calls the IVR already finished keep their status; only their
-- hangup_cause is filled in.

local call_uuid = (argv and argv[1]) or ""
local cause     = (argv and argv[2]) or ""
if call_uuid == "" then return end
if cause == "" then cause = "UNSPECIFIED" end

-- Classify an unanswered call's cause -> terminal status. Mirrors
-- classify_cause() in order-confirm-worker.php so hook and worker agree.
local function classify(c)
    c = string.upper(c)
    if string.find(c, "USER_BUSY", 1, true) then return "busy" end
    if string.find(c, "NO_ANSWER", 1, true) or string.find(c, "NO_USER_RESPONSE", 1, true)
       or string.find(c, "ORIGINATOR_CANCEL", 1, true) or string.find(c, "ALLOTTED_TIMEOUT", 1, true) then
        return "no_answer"
    end
    return "failed"
end

local Database = require "resources.functions.database"
local dbh = Database.new('system')
if not dbh then return end

local esc  = (cause:gsub("'", "''"))
local term = classify(cause)

-- Unanswered leg (still calling/ringing): set terminal status + real cause. The
-- status guard means an answered/responded/transferred/voicemail row is safe.
dbh:query("UPDATE v_order_confirm_calls "
       .. "SET status = '" .. term .. "', hangup_cause = '" .. esc .. "', "
       .. "disposition = COALESCE(disposition, '" .. term .. "'), complete_date = NOW() "
       .. "WHERE call_uuid = '" .. call_uuid .. "' AND status IN ('calling','ringing')")

-- Any already-finished row: just stamp the real cause (still NULL there).
dbh:query("UPDATE v_order_confirm_calls "
       .. "SET hangup_cause = '" .. esc .. "' "
       .. "WHERE call_uuid = '" .. call_uuid .. "' AND hangup_cause IS NULL")

dbh:release()
freeswitch.consoleLog("NOTICE", "[order-confirm-hangup] call " .. call_uuid
    .. " cause=" .. cause .. " -> " .. term .. " (terminal only if was calling/ringing)\n")
