# routesphere-first: a domain's calls ask RouteSphere before every step

One FreeSWITCH serves both FusionPBX and RouteSphere. This job puts one row into the dialplan of one domain. With it, every step
of a call in that domain (the number that was dialled, then what an IVR option, a ring group, a forward or a transfer leads to)
first asks RouteSphere: "who does this?"

- **RouteSphere says "FusionPBX does it":** the call runs on through the domain's other rows. Nothing in the call was changed.
- **RouteSphere does it itself:** it gives the leg its own list of steps. It does so only for what the row allows, see "Features" and
  "When RouteSphere does it".
- **No answer:** after 2 seconds the call runs on by itself.
- **RouteSphere is not there:** the row does not ask at all, so nobody waits.

## The row

`RouteSphere-first`, order 11, right after `user_exists` (10) and before all other steps:

    <condition field="${expr(below(${strepoch()}-${hash(select/routesphere/alive)},15))}" expression="^1$"/>
    <condition field="destination_number" expression="^[0-9*#+]{1,40}$">
        <action application="event" data="Event-Name=CUSTOM,Event-Subclass=routesphere::start" inline="true"/>
        <action application="set" data="rs_ask=${create_uuid()}"/>
        <action application="event" data="Event-Name=CUSTOM,Event-Subclass=routesphere::call,RouteSphere-Does=outside extension"/>
        <action application="sleep" data="2000"/>
        <action application="unset" data="rs_ask"/>
    </condition>

- **The first condition is the heartbeat.** RouteSphere writes FreeSWITCH's own time into `hash routesphere/alive` every 5 seconds.
  Older than 15 seconds, or not there: the row does not match.
- **Two events.** FreeSWITCH first goes through all rows and collects what is to run; steps with `inline="true"` run while it does so.
  Then it runs the list. The first event is such an inline step: it shows the call as the rows after this one find it. The second
  comes when the list runs, and it is the question. From the first, RouteSphere works out what the other rows put on the list; with
  the second it checks that it found the same as FreeSWITCH.
- **`RouteSphere-Does`** names the features that RouteSphere may do itself in this domain. Without a feature it is not there.
- **`rs_ask` is the mark of this one wait.** RouteSphere ends the wait with a `uuid_break` that works only while the leg still has
  this mark, so an answer that comes too late cannot cut what the call does next:

      expand uuid:<leg> uuid_break ${cond('${variable_rs_ask}' == '<mark>' ? <leg> : none)}

- The wait is `sleep`: the phone hears nothing of it, and the call is not answered by it.
- FreeSWITCH clears an old break when an application starts. A word that arrives between `event` and `sleep` is therefore lost.
  RouteSphere says it a second time after 0.1 seconds.
- The number pattern has no brackets on purpose. With them FreeSWITCH would set the variable `DP_MATCH` on the call.
- Names that are no number (`dx`, `cf`, `is_transfer` and so on) do not match. They stay with FusionPBX.

## Use

Run it as root on the FusionPBX server, from any folder:

    php dialplan.php show               # which domains have the row, and how old the heartbeat is
    php dialplan.php plan  <domain>     # what "on" would write; changes nothing
    php dialplan.php on    <domain>     # make the row if needed, and switch it on
    php dialplan.php off   <domain>     # FusionPBX runs the domain's calls alone again
    php dialplan.php does  <domain> outside extension   # what RouteSphere may do itself; without a feature: nothing
    php dialplan.php remove <domain>    # take the row out

`on`, `off` and `does` count for the next step of every call, without a restart. Calls that are up are not touched. The row is an
ordinary dialplan of the domain, so it can also be switched in Dialplan Manager. A new row allows nothing: RouteSphere only writes into
its log what takes each call, and whether it could do it itself. `on` keeps the features that the row has, and it renews a row that an
older version of this job wrote.

## Features

- **`outside`:** a phone calls an outside number, and the domain's route sends the call through a gateway to RouteSphere. Without the
  feature that makes a second call in the same FreeSWITCH. With it the phone's own leg goes to RouteSphere: it runs the same steps of the
  domain's rows, except the gateway. Everything else stays with FusionPBX, also an outside number that takes another way (another
  gateway, a script, a step that RouteSphere does not know). RouteSphere's log says why.

- **`extension`:** somebody calls an extension of the domain: a phone, a caller from outside, an IVR option, a transfer. That is the
  forward because no phone is registered, the forward of all calls, follow me, or the ringing. RouteSphere gives the leg the steps that
  the domain's rows have for this call, so every setting on FusionPBX's pages counts as before. What is new comes after the ringing, see
  below. The scripts for follow me and the voicemail are FusionPBX's, as before. With FusionPBX stays a leg that FreeSWITCH made inside
  itself (`loopback`, for example for a ring group's member that is an outside number).

## When RouteSphere does it

It answers with three commands, and all of them do nothing when the leg no longer waits with this mark:

    expand uuid:<leg> uuid_setvar ${cond('${variable_rs_ask}' == '<mark>' ? <leg> : none)} park_timeout 3:NORMAL_TEMPORARY_FAILURE
    expand uuid:<leg> uuid_park   ${cond('${variable_rs_ask}' == '<mark>' ? <leg> : none)}
    sendmsg <leg>
    call-command: xferext
    application: unset rs_ask
    application: <every other step>

- The leg stands still for a moment (`uuid_park`), and then it gets its steps. If RouteSphere died just between the two, FreeSWITCH would
  end the call after 3 seconds.
- It is no transfer. FusionPBX makes a line of each transfer in the call's details, and one of them would be a missed call.

**After the ringing** FusionPBX has a script, `failure_handler`, that looks for a forward on busy or without an answer. Before this script
the leg asks RouteSphere a second question:

    <action application="set" data="rs_ask=${create_uuid()}"/>
    <action application="event" data="Event-Name=CUSTOM,Event-Subclass=routesphere::rang"/>
    <action application="sleep" data="${cond('${expr(below(${strepoch()}-${hash(select/routesphere/alive)},15))}' == '1' ? 2000 : 0)}"/>
    <action application="unset" data="rs_ask"/>

These steps come from RouteSphere, not from the row. RouteSphere forwards the call, or it lets the leg go on: then FusionPBX's script and the
voicemail run. They also run when RouteSphere is gone by then, without a wait.

`sync-rest-api.sh` does not deploy the folders under `jobs/`. Copy this folder to the server and run it there.

RouteSphere needs `routesphere.pbx.enabled=true` (routesphere, module `callflow-pbx`), an event socket connection to this
FreeSWITCH, and `mod_hash`, which FusionPBX loads by default.

## What it costs

Two more conditions and an event for each step, and the time of one round trip to RouteSphere. With RouteSphere on the same
server that is a few milliseconds.
