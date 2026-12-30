--	busy_announcement/index.lua
--
--	A caller to an extension that is already on a call hears a message
--	("the person you are calling is on another call, please try again later")
--	instead of a busy tone or a second ringing call, then goes to the
--	extension's voicemail when it has one, or is hung up with USER_BUSY.
--	The message plays before answer (early media), so the call is answered
--	only by the voicemail; outside callers per the Default Setting
--	busy_announcement / outside_callers (early, or answer = the default).
--
--	Runs from the global dialplan "busy_announcement" (order 885, just before
--	local_extension), which calls it only for extensions whose Extension
--	Setting "busy_announcement" (type variable) is set. Every other extension
--	is untouched. The setting's value is:
--	    default      the default message (sounds/custom/busy-announcement.wav,
--	                 or FreeSWITCH's stock ivr-user_busy if that is missing)
--	    /path/file   one of the domain's recordings, as an absolute path
--
--	"On a call" = an answered or held channel with this user's presence_id:
--	calls to the extension from anywhere (DID, ring group, queue, another
--	extension) and calls it made itself, inside or outside. Ringing calls do
--	not count.
--
--	Installed to scripts/app/busy_announcement/index.lua; dialplan runs it as
--	"lua app.lua busy_announcement". See README.md in jobs/busy-announcement.

	require "resources.functions.config";
	local Database = require "resources.functions.database";

	local function log(level, message)
		freeswitch.consoleLog(level, "[busy_announcement] " .. message .. "\n");
	end

	local function var(name)
		local value = session:getVariable(name);
		if (value == nil) then return ""; end
		return value;
	end

	local function file_exists(path)
		local f = io.open(path, "r");
		if (f) then f:close(); return true; end
		return false;
	end

	if (not session or not session:ready()) then return; end

--never on the far side of a loopback: ring groups, follow me and the
--dialers reach an extension through loopback/, and answering that leg would
--stop the ring group or follow me for every other destination
	if (var("loopback_leg") == "B") then return; end

	local setting = var("busy_announcement");
	if (setting == "" or setting == "false") then return; end

	local api = freeswitch.API();
	local destination = var("destination_number");
	local domain_name = var("domain_name");
	local context = var("context");
	if (destination == "" or domain_name == "") then return; end

--the directory id of the user: its legs carry presence_id <id>@<domain>
	local user_id = api:execute("user_data", destination .. "@" .. domain_name .. " attr id") or "";
	user_id = user_id:gsub("%s+$", "");
	if (user_id == "") then user_id = destination; end

--both go into the query as literals: allow only what ids and domain names use
	if (not user_id:match("^[%w%._%-]+$") or not domain_name:match("^[%w%._%-]+$")) then
		log("WARNING", "unexpected id or domain, leaving the call alone: " .. user_id .. "@" .. domain_name);
		return;
	end

--is the user on a call? FreeSWITCH's own channel table, answered or held only
	local own_uuid = session:get_uuid();
	local candidates = {};
--The table lives wherever switch.conf puts it: core-db-dsn, else core-db-name
--(BTCL: /dev/shm/core.db), else <db_dir>/core.db. Plain "sqlite://core" on
--BTCL opened a file nothing had written since 2026-12-04, so nobody was ever
--busy there (found by the ring group rollover live test, 2026-12-14).
	local function core_dsn()
		local dsn = "sqlite://core";
		local f = io.open((freeswitch.getGlobalVariable("conf_dir") or "") .. "/autoload_configs/switch.conf.xml", "r");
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
	local dsn = core_dsn();
	local dbh = freeswitch.Dbh(dsn);
	if (not dbh:connected()) then
		log("WARNING", "core db " .. dsn .. " not reachable, the call goes through as usual");
		return;
	end
	local sql = "SELECT uuid FROM channels WHERE presence_id = '" .. user_id .. "@" .. domain_name .. "' "
		.. "AND callstate IN ('ACTIVE', 'HELD') AND uuid <> '" .. own_uuid .. "'";
--a busy box holds the table's write lock for a moment at a time; try again briefly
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
		log("WARNING", "core db busy, the call goes through as usual");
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

--forward on busy is the user's own choice for busy calls: it wins, as in
--failure_handler. Each extension is forwarded from at most once per call,
--so two extensions forwarding to each other cannot loop.
	local forward_busy_enabled = var("forward_busy_enabled");
	local forward_busy_destination = var("forward_busy_destination");
	if (forward_busy_enabled == "true" and forward_busy_destination ~= "") then
		local seen = var("busy_announcement_forwarded");
		if (not ("," .. seen .. ","):find("," .. destination .. ",", 1, true)) then
			session:setVariable("busy_announcement_forwarded", (seen == "") and destination or (seen .. "," .. destination));
			log("NOTICE", destination .. "@" .. domain_name .. " is on a call; forward on busy to " .. forward_busy_destination);
			session:transfer(forward_busy_destination, "XML", context);
			return;
		end
	end

--the message
	local file = setting;
	if (setting == "default" or setting == "true") then
		file = (sounds_dir or var("sounds_dir")) .. "/custom/busy-announcement.wav";
	end
	if (file:sub(1, 1) == "/" and not file_exists(file)) then
		log("WARNING", "announcement " .. file .. " not found, playing the stock prompt");
		file = "ivr/ivr-user_busy.wav";
	end

--Before answer (early media) by default: the caller is not billed for the
--message, and an extension without voicemail rejects the call with USER_BUSY,
--so it is never answered. With voicemail, the call is answered only when the
--voicemail picks up. (Until 2026-12-15 every call was answered first: the CCL
--client saw callers billed for the message even with voicemail off.)
--
--Callers from outside (call_direction inbound) depend on the SBC in front of
--the PBX passing early media through. Default Setting (or Domain Setting)
--busy_announcement / outside_callers:
--    early    before answer, as above. CCL: the carriers reach the PBX directly.
--    answer   (default when not set) answered first, then the message. BTCL:
--             sbc1 drops the PBX's early media (ignore_early_media in its PBX
--             context since 2026-10-27) and plays its own ringback instead, so
--             a message before answer would never reach the caller.
	local outside = (var("call_direction") == "inbound");
	local db = Database.new('system');
	local outside_mode = "answer";
	if (outside and not session:answered()) then
		local value = db:first_value("SELECT value FROM ("
			.. "SELECT s.domain_setting_value AS value, 1 AS pri FROM v_domain_settings s "
			.. "JOIN v_domains d ON d.domain_uuid = s.domain_uuid "
			.. "WHERE d.domain_name = :domain_name AND s.domain_setting_category = 'busy_announcement' "
			.. "AND s.domain_setting_subcategory = 'outside_callers' AND s.domain_setting_enabled = 'true' "
			.. "UNION ALL "
			.. "SELECT default_setting_value AS value, 2 AS pri FROM v_default_settings "
			.. "WHERE default_setting_category = 'busy_announcement' AND default_setting_subcategory = 'outside_callers' "
			.. "AND default_setting_enabled = 'true') x ORDER BY pri LIMIT 1",
			{domain_name = domain_name});
		if (value ~= nil and value:lower():match("^%s*early%s*$")) then
			outside_mode = "early";
		end
	end

--the extension's voicemail, if it has one (looked up now, so no database
--handle is held while the message plays)
	local vm_id = db:first_value("SELECT v.voicemail_id FROM v_voicemails v "
		.. "JOIN v_extensions e ON e.domain_uuid = v.domain_uuid "
		.. "AND v.voicemail_id = COALESCE(NULLIF(e.number_alias, ''), e.extension) "
		.. "JOIN v_domains d ON d.domain_uuid = e.domain_uuid "
		.. "WHERE d.domain_name = :domain_name "
		.. "AND (e.extension = :destination OR e.number_alias = :destination) "
		.. "AND v.voicemail_enabled = 'true' LIMIT 1",
		{domain_name = domain_name, destination = destination});
	db:release();

	local how;
	if (session:answered()) then
		how = "call already answered";
	elseif (outside and outside_mode ~= "early") then
		session:answer();
		how = "outside caller, answered (outside_callers=answer)";
	else
		session:preAnswer();
		how = "before answer";
	end
	log("NOTICE", destination .. "@" .. domain_name .. " is on a call; playing " .. file .. " (" .. how .. ")");
	session:setVariable("busy_announcement_played", "true");

	session:sleep(500);
	if (session:ready()) then
		session:streamFile(file);
	end
	if (not session:ready()) then return; end

	if (vm_id ~= nil and vm_id ~= "") then
		log("NOTICE", "to voicemail " .. vm_id .. "@" .. domain_name);
		session:transfer("*99" .. vm_id, "XML", context);
		return;
	end

	session:hangup("USER_BUSY");
