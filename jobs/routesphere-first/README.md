# routesphere-first: a domain's calls ask RouteSphere before every step

One FreeSWITCH serves both FusionPBX and RouteSphere. This job puts one row into the dialplan of one domain. With it, every step
of a call in that domain (the number that was dialled, then what an IVR option, a ring group, a forward or a transfer leads to)
first asks RouteSphere: "who does this?"

- **RouteSphere says "FusionPBX does it":** the call runs on through the domain's other rows. Nothing in the call was changed.
- **RouteSphere takes the call:** it sends the leg where it wants to have it.
- **No answer:** after 2 seconds the call runs on by itself.
- **RouteSphere is not there:** the row does not ask at all, so nobody waits.

## The row

`RouteSphere-first`, order 11, right after `user_exists` (10) and before all other steps:

    <condition field="${expr(below(${strepoch()}-${hash(select/routesphere/alive)},15))}" expression="^1$"/>
    <condition field="destination_number" expression="^[0-9*#+]{1,40}$">
        <action application="set" data="rs_ask=${create_uuid()}"/>
        <action application="event" data="Event-Name=CUSTOM,Event-Subclass=routesphere::call"/>
        <action application="sleep" data="2000"/>
        <action application="unset" data="rs_ask"/>
    </condition>

- **The first condition is the heartbeat.** RouteSphere writes FreeSWITCH's own time into `hash routesphere/alive` every 5 seconds.
  Older than 15 seconds, or not there: the row does not match.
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
    php dialplan.php remove <domain>    # take the row out

`on` and `off` count for the next step of every call, without a restart. Calls that are up are not touched. The row is an ordinary
dialplan of the domain, so it can also be switched in Dialplan Manager.

`sync-rest-api.sh` does not deploy the folders under `jobs/`. Copy this folder to the server and run it there.

RouteSphere needs `routesphere.pbx.enabled=true` (routesphere, module `callflow-pbx`), an event socket connection to this
FreeSWITCH, and `mod_hash`, which FusionPBX loads by default.

## What it costs

Two more conditions and an event for each step, and the time of one round trip to RouteSphere. With RouteSphere on the same
server that is a few milliseconds.
