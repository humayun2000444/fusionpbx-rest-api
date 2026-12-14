--	call_waiting_tone/index.lua
--
--	A caller to an extension that is already on a call (incoming or outgoing)
--	hears a call-waiting tone -- optionally a short message first ("the person
--	you are calling is on another call, please hold") -- while the extension's
--	phone keeps ringing as a waiting call. That is what the mobile networks do.
--	The busy user can switch to the new call; if they don't, the call ends
--	the way any unanswered call to that extension does (voicemail, forward on
--	no answer, ...).
--
--	Runs from the global dialplan "call_waiting_tone" (order 886: after
--	busy_announcement at 885, just before local_extension at 890) for every call
--	to a local extension. It only sets the ringback for this call; the call
--	itself still goes through local_extension unchanged.
--
--	On for every extension. Settings:
--	  Extension Setting call_waiting_tone (type variable), per extension:
--	      false         off for this extension (the dialplan does not even run)
--	      true/default  on, the default tone (and message, when one is installed)
--	      /path/file    on, that recording first, then the tone
--	  Global variables (Advanced -> Variables), for the whole PBX:
--	      call_waiting_tone=false       off unless an extension says true
--	      call_waiting_tone_outside     callers from outside (call_direction
--	                                    inbound, i.e. through the SBC):
--	          ring    (default) do nothing: they keep hearing ringback. On BTCL
--	                  sbc1 ignores early media from the PBX (ignore_early_media=
--	                  true in its PBX context since 2026-10-27) and plays its own
--	                  rbt_main.wav, so a tone before answer would never reach them.
--	          early   same as for internal callers (tone before answer, not billed);
--	                  only useful where the SBC passes the PBX's early media through
--	          answer  answer the call, then play the tone while the extension rings
--	                  (the caller is billed from that moment)
--	      call_waiting_tone_message     full path of a default message, played once
--	                                    before the tone (else sounds/custom/
--	                                    call-waiting-message.wav when installed)
--
--	"On a call" = an answered or held channel with this user's presence_id, the
--	same check as the busy announcement and the ring group rollover busy-skip.
--	Skipped: ring group / follow me legs (loopback B leg), extensions that have
--	the busy announcement (it handles busy callers itself), and extensions whose
--	limit_max is 1 (local_extension rejects their second call as USER_BUSY, so
--	there is nothing to wait for).
--
--	Installed to scripts/app/call_waiting_tone/index.lua; the dialplan runs it as
--	"lua app.lua call_waiting_tone". See README.md in jobs/call-waiting-tone.

	local function log(level, message)
		freeswitch.consoleLog(level, "[call_waiting_tone] " .. message .. "\n");
	end

	local function var(name)
		local value = session:getVariable(name);
		if (value == nil) then return ""; end
		return value;
	end

	local function gvar(name)
		local value = freeswitch.getGlobalVariable(name);
		if (value == nil) then return ""; end
		return value;
	end

	local function file_exists(path)
		local f = io.open(path, "r");
		if (f) then f:close(); return true; end
		return false;
	end

	if (not session or not session:ready()) then return; end

--never on the far side of a loopback (ring groups, follow me and the dialers
--reach an extension through loopback/)
	if (var("loopback_leg") == "B") then return; end

--the busy announcement answers busy callers itself
	if (var("busy_announcement") ~= "") then return; end

	local setting = var("call_waiting_tone");
	if (setting == "false") then return; end
	if (setting == "" and gvar("call_waiting_tone") == "false") then return; end

	local api = freeswitch.API();
	local destination = var("destination_number");
	local domain_name = var("domain_name");
	if (destination == "" or domain_name == "") then return; end

--outside callers: see the header
	local outside = (var("call_direction") == "inbound");
	local outside_mode = gvar("call_waiting_tone_outside");
	if (outside_mode ~= "early" and outside_mode ~= "answer") then outside_mode = "ring"; end
	if (outside and outside_mode == "ring" and not session:answered()) then return; end

--the directory id of the user: its legs carry presence_id <id>@<domain>
	local user_id = api:execute("user_data", destination .. "@" .. domain_name .. " attr id") or "";
	user_id = user_id:gsub("%s+$", "");
	if (user_id == "") then user_id = destination; end
	if (not user_id:match("^[%w%._%-]+$") or not domain_name:match("^[%w%._%-]+$")) then
		return;
	end

--a second call to an extension limited to one call is rejected by local_extension
	local limit_max = (api:execute("user_data", destination .. "@" .. domain_name .. " var limit_max") or ""):gsub("%s+$", "");
	if (limit_max == "1") then return; end

--The channel table lives wherever switch.conf puts it: core-db-dsn, else
--core-db-name (BTCL: /dev/shm/core.db), else <db_dir>/core.db.
	local function core_dsn()
		local dsn = "sqlite://core";
		local f = io.open(gvar("conf_dir") .. "/autoload_configs/switch.conf.xml", "r");
		if (f == nil) then return dsn; end
		local xml = (f:read("*a") or ""):gsub("<!%-%-.-%-%->", "");
		f:close();
		local function param(name)
			local v = xml:match('name="' .. name .. '"%s+value="([^"]*)"');
			if (v == nil) then return nil; end
			v = v:gsub("%$%${([%w_]+)}", function(g) return freeswitch.getGlobalVariable(g) or ""; end);
			if (v == "") then return nil; end
			return v;
		end
		local core_dsn_value = param("core%-db%-dsn");
		local core_name = param("core%-db%-name");
		if (core_dsn_value ~= nil) then return core_dsn_value; end
		if (core_name ~= nil) then return "sqlite://" .. core_name; end
		return dsn;
	end

--is the user on a call? answered or held only, not this call itself
	local own_uuid = session:get_uuid();
	local candidates = {};
	local dbh = freeswitch.Dbh(core_dsn());
	if (not dbh:connected()) then
		log("WARNING", "core db not reachable, the call rings as usual");
		return;
	end
	local sql = "SELECT uuid FROM channels WHERE presence_id = '" .. user_id .. "@" .. domain_name .. "' "
		.. "AND callstate IN ('ACTIVE', 'HELD') AND uuid <> '" .. own_uuid .. "'";
	local ok = false;
	for attempt = 1, 5 do
		ok = dbh:query(sql, function(row)
			table.insert(candidates, row.uuid);
		end);
		if (ok) then break; end
		candidates = {};
		freeswitch.msleep(20);
	end
	dbh:release();
	if (not ok) then
		log("WARNING", "core db busy, the call rings as usual");
		return;
	end

--a row can outlive its channel; only a live channel makes the user busy
	local busy = false;
	for _, uuid in ipairs(candidates) do
		if (api:execute("uuid_exists", uuid) == "true") then
			busy = true;
			break;
		end
	end
	if (not busy) then return; end

--what the caller hears: the message once (if any), then the tone, looped
	local sounds_dir = gvar("sounds_dir");
	local tone = gvar("call_waiting_tone_file");
	if (tone == "") then tone = sounds_dir .. "/custom/call-waiting-tone.wav"; end
	if (not file_exists(tone)) then
		--no file installed: FreeSWITCH's tone generator, the same 440 Hz double beep
		tone = "%(300,300,440);%(300,2700,440)";
	end

	local message = "";
	if (setting:sub(1, 1) == "/") then
		message = setting;
	elseif (gvar("call_waiting_tone_message") ~= "") then
		message = gvar("call_waiting_tone_message");
	elseif (file_exists(sounds_dir .. "/custom/call-waiting-message.wav")) then
		message = sounds_dir .. "/custom/call-waiting-message.wav";
	end
	if (message ~= "" and not file_exists(message)) then
		log("WARNING", "message " .. message .. " not found, tone only");
		message = "";
	end

	local audio = tone;
	if (message ~= "" and tone:sub(1, 1) == "/") then
		audio = "file_string://" .. message .. "!" .. tone;
	elseif (message ~= "") then
		--a generated tone cannot follow a file inside file_string; the message alone, looped
		audio = message;
	end

	local how;
	if (session:answered()) then
		how = "already answered";
	elseif (outside and outside_mode == "answer") then
		session:answer();
		how = "outside caller, answered";
	else
		how = outside and "outside caller, early media" or "early media";
	end

--ringback before answer, transfer_ringback after; instant_ringback starts it at
--once instead of waiting for the phone's 180; ignore_early_media so the busy
--phone's own 183 (if it sends one) does not replace it
	session:setVariable("ringback", audio);
	session:setVariable("transfer_ringback", audio);
	session:setVariable("instant_ringback", "true");
	session:setVariable("ignore_early_media", "true");
	session:setVariable("call_waiting_tone_played", "true");
	log("NOTICE", destination .. "@" .. domain_name .. " is on a call; caller hears the call-waiting tone (" .. how .. ")");
