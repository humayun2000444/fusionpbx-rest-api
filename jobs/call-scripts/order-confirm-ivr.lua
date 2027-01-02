-- order-confirm-ivr.lua
-- Runtime IVR for the Order Confirmation Call feature.
-- Runs on the answered customer channel. Plays the order message, reads one
-- digit (1=confirm, 2=cancel, 0=support), records the result in the database
-- and either transfers to support (0) or plays an acknowledgement and hangs up.
--
-- Channel variables (set by oc_originate in order-confirm-helper.php):
--   oc_call_uuid, oc_domain_name, oc_support, oc_amd,
--   oc_msg_b64, oc_confirm_b64, oc_cancel_b64   (playback specs, base64)
-- A playback spec is "file:/abs/path.wav", "file_string://a.wav!b.wav!..."
-- (chained multi-segment prompt), or "flite:English text".

-- ---------- tiny base64 decoder (no external deps) ----------
local b = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/'
local function b64dec(data)
    if not data or data == '' then return '' end
    data = string.gsub(data, '[^' .. b .. '=]', '')
    return (data:gsub('.', function(x)
        if x == '=' then return '' end
        local r, f = '', (b:find(x) - 1)
        for i = 6, 1, -1 do r = r .. (f % 2 ^ i - f % 2 ^ (i - 1) > 0 and '1' or '0') end
        return r
    end):gsub('%d%d%d?%d?%d?%d?%d?%d?', function(x)
        if #x ~= 8 then return '' end
        local c = 0
        for i = 1, 8 do c = c + (x:sub(i, i) == '1' and 2 ^ (8 - i) or 0) end
        return string.char(c)
    end))
end

local function log(msg) freeswitch.consoleLog("NOTICE", "[order-confirm] " .. msg .. "\n") end

-- ---------- read channel variables ----------
local call_uuid   = session:getVariable("oc_call_uuid") or ""
local domain_name = session:getVariable("oc_domain_name") or "default"
local support     = session:getVariable("oc_support") or ""
local amd_enabled = (session:getVariable("oc_amd") == "true")

-- Playback bundle. NOT passed as channel vars anymore: to keep unanswered /
-- ringing / voicemail calls at ZERO TTS credits, the audio (main message, ack,
-- and the DTMF option map with each reply's audio) is generated on demand by
-- order-confirm-tts-cli.php and pulled by fetch_playback() only AFTER a human
-- answers. These start empty and are filled in there. valid/options are upvalues
-- of play_and_read()/play() below, so reassigning them in fetch_playback updates
-- what those functions see.
local msg_spec, ack_spec = "", ""
local valid   = "120"
local options = {}

-- ---------- voice-SMS character sizing ----------
-- Sizes arrive with the fetched bundle. We tally only the segments that actually
-- play, then bill in 250-char slabs: 0 -> 0, 1..250 -> 1, 251..500 -> 2,
-- 501..750 -> 3, ... = ceil(n/250). Unanswered/voicemail never reach the tally,
-- so they stay 0 = no charge.
local msg_chars, ack_chars = 0, 0
local spoken_chars = 0
local function voice_units(n) n = n or 0; if n <= 0 then return 0 end; return math.floor((n + 249) / 250) end
local function bill() return ", char_count=" .. spoken_chars .. ", voice_units=" .. voice_units(spoken_chars) end

-- ---------- database helper ----------
local Database = require "resources.functions.database"
local function db_update(sets)
    local dbh = Database.new('system')
    if not dbh then log("DB connection failed"); return end
    local sql = "UPDATE v_order_confirm_calls SET " .. sets ..
                " WHERE call_uuid = '" .. call_uuid .. "'"
    dbh:query(sql)
    dbh:release()
end

-- ---------- playback + single digit capture ----------
-- Placeholder prompt used when no real TTS audio is available (no Google TTS
-- key / no flite). Lets the customer still hear something and press a digit so
-- the confirm/cancel/support flow is fully testable. Replace by configuring
-- Google TTS for the real spoken message.
local FALLBACK_PROMPT = "ivr/ivr-welcome_to_freeswitch.wav"

local function tts_file(spec)
    -- returns a playable path/URI, or nil if the spec is not real audio
    if spec:sub(1, 14) == "file_string://" then return spec end  -- chained prompt, pass through as-is
    local kind = spec:match("^(%a+):")
    if kind == "file" then return (spec:gsub("^%a+:", "")) end
    -- "flite:" specs need a TTS engine; if flite is loaded use it, else fallback
    return nil
end

local function play_and_read(spec)
    if session:ready() ~= true then return "" end
    -- Warm the RTP/media path so the first words aren't clipped on the callee side.
    session:execute("playback", "silence_stream://500")
    local regex = "[" .. valid .. "]"
    local f = tts_file(spec)
    if f then
        return session:playAndGetDigits(1, 1, 3, 7000, "#", f, "", regex)
    end
    -- no real audio -> fall back to a built-in prompt so DTMF still works
    for _ = 1, 3 do
        if session:ready() ~= true then break end
        session:flushDigits()
        local d = session:playAndGetDigits(1, 1, 1, 6000, "#", FALLBACK_PROMPT, "", regex)
        if options[d] then return d end
    end
    return ""
end

local function play(spec)
    if session:ready() ~= true or spec == "" then return end
    local f = tts_file(spec)
    if f then session:streamFile(f); return end
    local text = spec:gsub("^%a+:", "")
    local ok = pcall(function() session:set_tts_params("flite", "kal"); session:speak(text) end)
    if not ok then session:streamFile("ivr/ivr-thank_you.wav") end  -- generic ack fallback
end

-- ---------- on-demand TTS fetch (deferred synthesis) ----------
-- Runs order-confirm-tts-cli.php for THIS call and fills in msg_spec / ack_spec /
-- valid / options / msg_chars / ack_chars. Called only after a human answers, so
-- ElevenLabs is billed only for answered calls. `timeout` bounds a hung provider.
-- Returns true if we have something to play.
local function fetch_playback()
    if not call_uuid:match("^[0-9a-fA-F%-]+$") then return false end   -- shell-injection guard
    if type(io.popen) ~= "function" then log("io.popen unavailable"); return false end
    -- absolute php path: FreeSWITCH's io.popen shell may not have php on PATH
    local cmd = "timeout 45 /usr/bin/php /var/www/fusionpbx/app/rest_api/actions/order-confirm-tts-cli.php "
                .. call_uuid .. " 2>/dev/null"
    -- pcall so any io error degrades to a clean hangup instead of aborting the script
    local ok, out = pcall(function()
        local h = io.popen(cmd)
        if not h then return nil end
        local o = h:read("*a")
        h:close()
        return o
    end)
    if not ok or not out or out == "" then log("tts-cli popen failed"); return false end

    local kv = {}
    for line in out:gmatch("[^\n]+") do
        local k, v = line:match("^([%w_]+)=(.*)$")
        if k then kv[k] = v end
    end
    if kv.ok ~= "1" then log("tts-cli failed: " .. (kv.error or "no/garbled output")); return false end

    valid     = (kv.valid and kv.valid ~= "") and kv.valid or "120"
    msg_spec  = b64dec(kv.msg_b64 or "")
    ack_spec  = b64dec(kv.ack_b64 or "")
    msg_chars = tonumber(kv.msg_chars or "0") or 0
    ack_chars = tonumber(kv.ack_chars or "0") or 0

    options = {}
    for oline in b64dec(kv.opts_b64 or ""):gmatch("[^\n]+") do
        local d, a, v, l, sc, say = oline:match("^(%d)~([^~]*)~([^~]*)~([^~]*)~([^~]*)~(.*)$")
        if d then options[d] = { action = a, value = v, label = l,
                                 saychars = tonumber(sc) or 0, say = b64dec(say or "") } end
    end
    return (msg_spec ~= "") or (next(options) ~= nil)
end

-- ============================================================
if session:ready() ~= true then return end
session:answer()
-- Brief settle before AMD/speaking (avoids clipping; lets AMD hear stable audio).
-- Configurable via oc_answer_delay (ms). NOTE: the deferred TTS generation below
-- adds its own natural post-answer pause, so this can be set low in Settings.
local answer_delay = tonumber(session:getVariable("oc_answer_delay") or "1000") or 1000
if answer_delay > 0 then session:sleep(answer_delay) end
db_update("status = 'answered', answered_date = NOW()")

-- ---------- answering-machine detection FIRST ----------
-- Run AMD before generating ANY audio: a machine/voicemail must cost zero TTS
-- credits, so we bail out here before ever hitting the generator.
if amd_enabled then
    -- Human: short greeting then silence. Machine: long continuous greeting.
    session:execute("wait_for_silence", "200 25 3 1500")
    if session:ready() ~= true then
        db_update("status = 'voicemail', disposition = 'voicemail', complete_date = NOW()")
        return   -- machine: never invoke the TTS generator
    end
end

-- ---------- human answered -> generate the audio NOW ----------
-- The ONLY place ElevenLabs is hit. Generation time doubles as the post-answer
-- settle. If it fails, end cleanly instead of leaving the caller in silence.
if not fetch_playback() then
    db_update("status = 'answered', disposition = 'tts_error', complete_date = NOW()")
    session:hangup()
    return
end

-- escape a value for inline SQL
local function esc(s) return (tostring(s or ""):gsub("'", "''")) end

-- ---------- main prompt ----------
local digit = play_and_read(msg_spec)
spoken_chars = spoken_chars + msg_chars  -- the main message was played to the callee
local opt = options[digit]
log("call " .. call_uuid .. " digit=" .. (digit or "") .. " action=" .. (opt and opt.action or "none"))

-- chars for the reply that actually plays: the key's own say text, else the ack
local function reply_chars(o) return (o.say ~= nil and o.say ~= "") and (o.saychars or 0) or ack_chars end

if opt then
    if opt.action == "transfer" then
        local dest = (opt.value ~= "" and opt.value) or support
        if dest ~= "" then
            -- transfer plays the say text only if present (no ack fallback here)
            if opt.say ~= nil and opt.say ~= "" then spoken_chars = spoken_chars + (opt.saychars or 0) end
            db_update("status='transferred', dtmf_pressed='" .. esc(digit) .. "', disposition='" .. esc(opt.label) .. "', complete_date=NOW()" .. bill())
            if opt.say ~= nil and opt.say ~= "" then play(opt.say) end  -- e.g. "connecting you now"
            log("transferring to " .. dest)
            session:execute("transfer", dest .. " XML " .. domain_name)
        else
            db_update("status='answered', dtmf_pressed='" .. esc(digit) .. "', disposition='no_transfer_target', complete_date=NOW()" .. bill())
            session:hangup()
        end

    elseif opt.action == "api" or opt.action == "callback" then
        -- record the keypress; the worker resolves this digit's API config
        -- (method/url/auth/payload) from config and calls it.
        spoken_chars = spoken_chars + reply_chars(opt)
        db_update("status='responded', dtmf_pressed='" .. esc(digit) .. "', disposition='" .. esc(opt.label)
            .. "', callback_pending=TRUE, complete_date=NOW()" .. bill())
        play((opt.say ~= nil and opt.say ~= "") and opt.say or ack_spec)  -- this key's own response
        session:hangup()

    else  -- "hangup" or unknown: acknowledge and end (no callback)
        spoken_chars = spoken_chars + reply_chars(opt)
        db_update("status='responded', dtmf_pressed='" .. esc(digit) .. "', disposition='" .. esc(opt.label) .. "', complete_date=NOW()" .. bill())
        play((opt.say ~= nil and opt.say ~= "") and opt.say or ack_spec)
        session:hangup()
    end
else
    -- answered but no valid input (only the main message played)
    db_update("status='answered', disposition='no_input', complete_date=NOW()" .. bill())
    session:hangup()
end
