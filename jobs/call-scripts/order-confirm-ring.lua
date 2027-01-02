-- order-confirm-ring.lua
-- Fired via execute_on_ring / execute_on_media on the outbound customer channel
-- the moment the far end starts ringing (180) or sends early media (183), i.e.
-- BEFORE the real 200 OK answer. It flips the call row from 'calling' to
-- 'ringing' so the dashboard shows an accurate state during the ring window.
--
-- The main IVR (order-confirm-ivr.lua) does not run until true answer (we set
-- ignore_early_media=true on the originate), so this hook is the only thing that
-- can report the ringing state. The update is guarded to status='calling' so it
-- can never clobber a later state ('answered', 'responded', ...) if events race
-- or if it happens to fire twice (ring + media).

local call_uuid = session:getVariable("oc_call_uuid") or ""
if call_uuid == "" then return end

local Database = require "resources.functions.database"
local dbh = Database.new('system')
if not dbh then return end
dbh:query("UPDATE v_order_confirm_calls SET status = 'ringing' "
       .. "WHERE call_uuid = '" .. call_uuid .. "' AND status = 'calling'")
dbh:release()
