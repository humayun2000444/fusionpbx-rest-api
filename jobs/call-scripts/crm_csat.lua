--[[
  CSAT by telephone — play the company's question, take one keypress, report it.

  Started by the PBX rest_api action crm-csat-call, which the CRM calls when a
  survey is due:

    originate {crm_csat_token=…,crm_csat_scale=5,crm_csat_question='/…/q.wav',
               crm_csat_thanks='/…/t.wav',crm_csat_url=https://…/portal/csat/voice,
               ignore_early_media=true,…}sofia/gateway/<gw>/<number> &lua(crm_csat.lua)

  It runs only once the customer has really answered (ignore_early_media), so
  the recording does not play into the ringback.

  NOTHING IS SYNTHESISED. The question and the thank-you are the company's own
  recordings; there is no text-to-speech anywhere. Separate from Smart IVR: it
  reads no Smart IVR setting and needs Smart IVR switched on for nothing.

  The question plays up to three times until a key from 1 to the scale is
  pressed. The key is reported to the CRM's /portal/csat/voice?token=&digit=
  (tried three times: a lost report is a lost score), then the thank-you plays
  and the call ends. No key, no report — the survey stays unanswered.

  INSTALL: copy to /usr/share/freeswitch/scripts/crm_csat.lua (www-data or
  root, readable by FreeSWITCH). Nothing to configure here.
]]

local TRIES = 3            -- times the question is played
local WAIT_MS = 6000       -- silence after it before trying again

if not session or not session:ready() then return end

local function var(name) return session:getVariable(name) or "" end
local token = var("crm_csat_token")
local scale = tonumber(var("crm_csat_scale")) or 5
local question = var("crm_csat_question")
local thanks = var("crm_csat_thanks")
local url = var("crm_csat_url")

local function exists(path)
  local f = path ~= "" and io.open(path, "rb")
  if f then f:close() return true end
  return false
end

-- Everything here came from the CRM through the rest_api action; still, the
-- token and URL go into a shell command, so anything unexpected is refused.
if not token:match("^[%w_%-]+$") or (scale ~= 3 and scale ~= 5)
    or not url:match("^https?://[%w%.%-:%[%]]+[%w%._~%-/]*$") or not exists(question) then
  freeswitch.consoleLog("WARNING", "[crm_csat] refusing a survey call with bad parameters\n")
  session:hangup()
  return
end

session:answer()
session:sleep(600)         -- let the line settle before the first word

local digit = session:playAndGetDigits(1, 1, TRIES, WAIT_MS, "", question, "",
                                       "^[1-" .. scale .. "]$", "crm_csat_digit", 3000)

if digit and digit ~= "" then
  local report = string.format("%s?token=%s&digit=%s", url, token, digit)
  local reported = false
  for _ = 1, 3 do
    local pipe = io.popen(string.format("curl -s -m 5 -o /dev/null -w '%%{http_code}' '%s'", report))
    local code = pipe and pipe:read("*a") or ""
    if pipe then pipe:close() end
    if code:match("^2") then reported = true break end
  end
  freeswitch.consoleLog(reported and "INFO" or "WARNING", string.format(
    "[crm_csat] %s pressed %s — %s\n", token, digit, reported and "reported" or "NOT reported"))
  if exists(thanks) and session:ready() then
    session:streamFile(thanks)
  end
else
  freeswitch.consoleLog("INFO", string.format("[crm_csat] %s: no key pressed\n", token))
end

if session:ready() then session:hangup() end
