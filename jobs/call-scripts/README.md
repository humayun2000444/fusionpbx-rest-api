# Our own call scripts

Nine Lua scripts of ours run on calls and are no part of FusionPBX. Until 2027-01-02 they stood only on the live servers (three of them in the
CRM's repository, too), so a new server could not get them from anywhere. An action that needs one says "not installed on this PBX", or the call
goes on without what the script does.

| Script | What it does | Who runs it | What else it needs |
|---|---|---|---|
| `crm_agent_gateway.lua` | sends an agent's outside call through the gateway that the CRM chose for the agent, and through the route's own one when that fails | a step before the bridge of the company's outbound routes, written by `crm-agent-gateway` | the table `v_crm_agent_gateways`; the action makes it |
| `crm_caller_priority.lua` | asks the CRM how important a caller is and gives a head start in the queue | the row `crm-caller-priority`, written by the action of the same name | `curl` |
| `crm_csat.lua` | plays the survey's question, takes one key, tells the CRM | `crm-csat-call` | `curl` |
| `order-confirm-ivr.lua` | the order confirmation on the customer's phone: plays the message, takes one key, writes down what was pressed, sends `0` on to support | `order-confirm-call`, and the worker for another try | the tables of `order-confirm-install`, `/usr/bin/php`, FusionPBX in `/var/www/fusionpbx` |
| `order-confirm-ring.lua` | writes "ringing" into the call's row | the same call | the same tables |
| `order-confirm-hangup.lua` | writes down why an unanswered call ended | the same call, but see below | the same tables |
| `set_toll_allow.lua` | reads which outside calls the extension may make, newly for each call; what the phone got when it registered can be old | the row `toll_allow_refresh` (order 21), written by `outbound-route-create` when a route has a kind of calls that must be allowed | |
| `smart_ivr_inbound.lua` | a menu for students: asks for the student number and reads out payments, attendance and results | a row with the number `9999`, made by hand | two settings, see below |
| `smart_ivr_outbound.lua` | calls a student and plays a message | nothing in this repository | two settings, see below |

## Install

    sudo bash jobs/call-scripts/install.sh --check              # what it would do
    sudo bash jobs/call-scripts/install.sh                      # all nine; names the way back
    sudo bash jobs/call-scripts/install.sh order-confirm-ivr    # only this one

They count from the next call on. Nothing has to be reloaded, and calls that are up are not touched.

When the server has another text of a script, the installer shows the differences and changes nothing. Lines with an address, a key or a password
are not shown. Look at the rest, and then name the scripts that you want, or replace them too with `--force`.

**The live servers have all of these already**, so there is nothing to install there. `--check` shows whether they have the same text.

## Two settings for the smart IVR

Older copies of these two scripts have the address of the REST API and its key in their text. Here they read both from FusionPBX: Advanced ->
Default Settings, type `text`, enabled.

| Category | Subcategory | Value |
|---|---|---|
| `smart_ivr` | `api_base_url` | the address of `rest.php` on this server, `https://.../app/rest_api/rest.php` |
| `smart_ivr` | `api_key` | the id of the key that the script uses |

Without them the script writes an error to FreeSWITCH's log and hangs up. Make the settings first when you put these texts in the place of older
ones.

## What is known to be wrong, and is not changed here

These texts do what the live ones do, faults included.

- **The smart IVR cannot work, on no server.** Both scripts use an object `JSON` that nobody defines, so they end with an error before the first
  word. The five actions that they call load files that do not exist here, and the scripts send the key without its secret, which `rest.php`
  refuses.
- `order-confirm-hangup.lua` never runs: FreeSWITCH does not take a hang-up hook with `${...}` in it (`docs/ops/smart-ivr-gaps.md`, 1). The worker
  finds the reason in the call record a minute later.
- `order-confirm-ivr.lua` sends the customer's call to support without saying whose call it is (`domain_name`, `domain_uuid`). FusionPBX looks
  for an extension in the domain that the call names, so it does not find one as support.

## Where the texts come from

From one of the live servers, 2027-01-02, with addresses and keys taken out before they came here. Three things can therefore be different there:

- `order-confirm-ivr.lua` plays 500 ms of silence before the message, so that the first word is not cut off. That number is from our notes. The
  difference would show with `--check`.
- a comment in `set_toll_allow.lua`.
- the address and the key of the smart IVR, as said above.

A `set_toll_allow.lua` from before 2026-12-04 has the database password in its text. Replace such a one with `--force`.
The action `outbound-route-create` writes this file too when it is missing, with the same text: change both together.

## Undo

    sudo bash jobs/call-scripts/rollback.sh <folder>      # the folder that install.sh named; without one, the newest

It puts back what was replaced and takes away what was not there before.
