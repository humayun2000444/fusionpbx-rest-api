# routesphere-first: a domain's calls ask RouteSphere before every step

One FreeSWITCH serves both FusionPBX and RouteSphere. This job puts one row into the dialplan of one domain. With it, every step
of a call in that domain (the number that was dialled, then what an IVR option, a ring group, a forward or a transfer leads to)
first asks RouteSphere: "who does this?" Calls to the domain's incoming numbers can ask too; that needs one more row, see "Incoming
numbers".

- **RouteSphere says "FusionPBX does it":** the call runs on through the domain's other rows. Nothing in the call was changed.
- **RouteSphere does it itself:** it gives the leg its own list of steps. It does so only for what the row allows, see "Features" and
  "When RouteSphere does it".
- **No answer:** after 2 seconds the call runs on by itself. It does not ask again, so a call waits for nobody only once, however many
  steps it has.
- **RouteSphere is not there:** the row does not ask at all, so nobody waits.

## The row

`RouteSphere-first`, order 11, right after `user_exists` (10) and before all other steps. A domain can have one more of them, see "Before all other rows".

    <condition field="${expr(equal(0${rs_left},${profile_created_time}))}" expression="^0$">
        <anti-action application="execute_extension" data="eval inline"/>
    </condition>
    <condition field="${expr(below(${strepoch()}-${hash(select/routesphere/alive)},15))}" expression="^1$"/>
    <condition field="${rs_silent}" expression="^0?$"/>
    <condition field="destination_number" expression="^[0-9*#+]{1,40}$">
        <action application="event" data="Event-Name=CUSTOM,Event-Subclass=routesphere::start" inline="true"/>
        <action application="multiset" data="^^~rs_ask=${create_uuid()}~rs_since=${strmicroepoch()}~rs_then=eval"/>
        <action application="event" data="Event-Name=CUSTOM,Event-Subclass=routesphere::call,RouteSphere-Does=outside extension"/>
        <action application="sleep" data="2000"/>
        <action application="unset" data="rs_ask"/>
        <action application="execute_extension" data="${rs_then} inline"/>
        <action application="multiset" data="^^~rs_then=~rs_silent=${expr(above(${strmicroepoch()}-${rs_since},1900000))}"/>
    </condition>

- **The first condition only counts when the domain has the other row too,** see there. Otherwise it always holds.
- **The second condition is the heartbeat.** RouteSphere writes FreeSWITCH's own time into `hash routesphere/alive` every 5 seconds.
  Older than 15 seconds, or not there: the row does not match.
- **Two events.** FreeSWITCH first goes through all rows and collects what is to run; steps with `inline="true"` run while it does so.
  Then it runs the list. The first event is such an inline step: it shows the call as the rows after this one find it. The second
  comes when the list runs, and it is the question. From the first, RouteSphere works out what the other rows put on the list; with
  the second it checks that it found the same as FreeSWITCH.
- **`RouteSphere-Does`** names the features that RouteSphere may do itself in this domain. Without a feature it is not there.
- **`rs_ask` is the mark of this one wait.** RouteSphere ends the wait with a `uuid_break` that works only while the leg still has
  this mark, so an answer that comes too late cannot cut what the call does next:

      expand uuid:<leg> uuid_break ${cond('${variable_rs_ask}' == '<mark>' ? <leg> : none)}

- **`rs_then` is what the call does when its wait is over.** `eval` does nothing, and the call goes on. While RouteSphere hands a call its own
  steps, it writes a second wait there, see "When RouteSphere does it".
- **A call without `rs_ask` and `rs_then` has no open question.** RouteSphere must know that when a row after this one parks the call for it.
- **`rs_silent` is 1 when nobody answered.** Every answer ends the wait, so a wait of more than 1.9 seconds had none. Then the condition
  on it no longer holds, and this call asks no more. That counts in the 15 seconds after a crash, and when RouteSphere hangs but its
  heartbeat goes on: an incoming call that goes through a time condition and an IVR to an extension would wait 8 seconds otherwise. The
  variable stays on the leg and so in its call record: a 1 there shows a call that RouteSphere did not answer.
- The wait is `sleep`: the phone hears nothing of it, and the call is not answered by it.
- FreeSWITCH clears an old break when an application starts. A word that arrives between `event` and `sleep` is therefore lost.
  RouteSphere says it a second time after 0.1 seconds.
- The number pattern has no brackets on purpose. With them FreeSWITCH would set the variable `DP_MATCH` on the call.
- Names that are no number (`dx`, `cf`, `is_transfer` and so on) do not match. They stay with FusionPBX.
- `multiset` sets several values in one step, with the sign after `^^` between them. Each step of a call costs FreeSWITCH more than a millisecond of its
  processor, whatever it does, because it tells every listener that the step begins and that it is over.

## Before all other rows: the word `first`

    php dialplan.php does <domain> first outside extension incoming time ivr group codes queue conference

FreeSWITCH spends most of the time of a step on going through the rows. It asks for a setting of the dialled phone about 20 times there, and each time it runs a script and
reads a file. RouteSphere has all these settings in its memory. So with this word the domain gets a second row, at order 5, before all others, and FreeSWITCH
stops at it (`continue="false"`). RouteSphere goes through the rows itself and gives the leg the complete list, with the values filled in.

    <condition field="${expr(below(${strepoch()}-${hash(select/routesphere/alive)},15))}" expression="^1$"/>
    <condition field="${rs_silent}" expression="^0?$"/>
    <condition field="${bypass_media}${bypass_media_after_bridge}${exec_after_bridge_app}" expression="^$"/>
    <condition field="${expr(equal(0${rs_left},${profile_created_time}))}" expression="^0$"/>
    <condition field="${direction}${original_destination_number}" expression="^inbound$"/>
    <condition field="destination_number" expression="^[0-9*#+]{1,40}$">
        <action application="multiset" data="^^~rs_ask=${create_uuid()}~rs_since=${strmicroepoch()}~rs_then=eval"/>
        <action application="event" data="Event-Name=CUSTOM,Event-Subclass=routesphere::call,RouteSphere-Does=first outside extension"/>
        <action application="sleep" data="2000"/>
        <action application="unset" data="rs_ask"/>
        <action application="execute_extension" data="${rs_then} inline"/>
        <action application="multiset" data="^^~rs_then=~rs_silent=${expr(above(${strmicroepoch()}-${rs_since},1900000))}~rs_left=${profile_created_time}"/>
        <action application="execute_extension" data="${destination_number} XML ${context}"/>
    </condition>

- **FusionPBX's way is still there.** When RouteSphere leaves the step to FusionPBX, or does not answer, the last step sends the call through all rows, as without this row.
- **`rs_left` keeps the call from asking twice.** It holds the time at which this step of the call began. In the second search both rows find the same time and do not
  match. A transfer begins a new step with a time of its own, and that one asks.
- **In that second search the row at order 11 puts one step at the beginning: `execute_extension eval inline`.** FusionPBX's list runs inside the last step of our row then. For
  such an inner list FreeSWITCH works with a copy of the caller's data, and what is changed in the copy is lost at the end. So when a colleague picked the call up with
  `**<extension>`, the record of that phone named the wrong caller, and a `set_profile_var` in a route did nothing for the steps after it. When an inner list ends, FreeSWITCH takes the
  copy away. This step is the smallest list there is, so from then on everything works with the call's own data, as without our rows.
- **The row at order 11 stays, for the legs that this one leaves out.** FreeSWITCH changes the caller for the called party on a leg that it has called itself: the far
  end of an outside call that a phone transfers, or click to call. It does the same on a leg that was joined with another one later on (`uuid_bridge`, for example by an
  attended transfer). It does so once, after its search through the rows and before the first step that it found there. FusionPBX's rows look at these names during
  the search. So for such a leg the search has to come first, and the question after it. Otherwise a parked call, for example, would show the customer's own number
  in the place of the other one's. These legs take the time that FusionPBX takes, all others save it. The last condition tells them apart: `direction` says who began
  the call, and `uuid_bridge` writes `original_destination_number`.
- **A call whose sound goes past FreeSWITCH does not match either** (the setting "SIP Bypass Media" of the extension that calls). FreeSWITCH drops an inner list as soon as
  such a call is connected, and then no forward on busy and no voicemail would come after the ringing. The row at order 11 asks for these calls.
- **Three kinds of rows do not fit with `first`:** a row that sets `bypass_media`, a row that sets `exec_after_bridge_app`, and a row that connects the call and goes on with
  something after the conversation (without `hangup_after_bridge=true`). `on` and `does` refuse the word then and name the rows, and `show` names them when one came later.
  FusionPBX's own rows are not among them. On the two live systems there was none on 2027-01-02.
- **When the heartbeat is old, the row does not match,** and FreeSWITCH goes on to the other rows at once.
- **When RouteSphere is not sure what the rows come to, it leaves the step to FusionPBX:** a setting that it may not read, a function that it does not know, two rows
  with the same order number of which the order matters.
- **No other row may stand before this one** (below order 5). It would run a second time when a step is left to FusionPBX. FusionPBX itself has none.
- This row is for a domain. In `public` there is only the one at order 11: there the number's own row comes first.
- `does` without `first` takes it out again. `on`, `off` and `remove` are for both rows.

## Incoming numbers: the row in `public`

A call to an incoming number starts in the context `public`. All domains share it, so the row stands there once, for the whole server:

    php dialplan.php on public

It is the same row with one other condition (in the place of `rs_left`), so that only some numbers ask:

    <condition field="${hash(select/routesphere/numbers)}" expression=",\Q${destination_number}\E,"/>

- RouteSphere writes these numbers into FreeSWITCH's memory, together with its heartbeat. They are the numbers of the domains whose own
  row is on and allows `incoming`, each between two commas.
- Every other number runs as without this row. When no domain allows `incoming`, the list is empty and nobody asks.
- What RouteSphere may do stands in the row of the number's domain. So the question here carries no `RouteSphere-Does`.
- FusionPBX begins every row of this context with `export call_direction=inbound`, also this one. A call gets the same value once more,
  which changes nothing.
- FreeSWITCH writes each condition and its value into its log when the log level is `debug`. Here that is the whole list, for each
  incoming call. Keep that in mind on a server with many numbers.

## Use

Run it as root on the FusionPBX server, from any folder:

    php dialplan.php show               # which domains have the row, how old the heartbeat is, and the numbers that ask
    php dialplan.php plan  <domain>     # what "on" would write; changes nothing
    php dialplan.php on    <domain>     # make the row if needed, and switch it on
    php dialplan.php off   <domain>     # FusionPBX runs the domain's calls alone again
    php dialplan.php does  <domain> first outside extension incoming time ivr group codes queue conference   # what RouteSphere may do itself; without a feature: nothing
    php dialplan.php remove <domain>    # take the row out

For the incoming numbers, write `public` in the place of the domain (`on`, `off`, `plan`, `remove`).

`on`, `off` and `does` count for the next step of every call, without a restart. Calls that are up are not touched. The row is an
ordinary dialplan of the domain, so it can also be switched in Dialplan Manager. A new row allows nothing: RouteSphere only writes into
its log what takes each call, and whether it could do it itself. `on` keeps the words that the row has. A row that somebody has changed, or that
another version of this job wrote, is never written over: `show` says "DIFFERS", and then `remove`, `on` and `does` make it new.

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

- **`incoming`:** somebody calls one of the domain's incoming numbers. RouteSphere gives the leg the steps that FusionPBX has for the number
  (record the call, the tone while it rings, where it goes). This also needs the row in `public`.

- **`time`:** the call comes to a time condition. RouteSphere looks at FreeSWITCH's clock and gives the leg the steps of the group that
  counts now. It knows the day and the time in all forms that FusionPBX's page writes. When a row gives the call a time zone (the variable
  `timezone`), the time there counts, as it does for FreeSWITCH. A condition that FreeSWITCH itself cannot read stays with FusionPBX.

- **`ivr`:** the call comes to an IVR menu. RouteSphere gives the leg the steps of the menu's row: the wait of a second, the language, the
  hold music, the menu, and what comes after it when the caller presses nothing. FreeSWITCH's own engine plays the menu and listens for the
  keys, with the settings that FusionPBX's script gives it, as before. A number that a key leads to is the next step of the call, and it
  asks RouteSphere again. What a key does without leaving the menu (an announcement, a menu below this one, a request to a web server) goes
  on without RouteSphere.

- **`group`:** the call comes to a ring group. RouteSphere works out from the group's settings who is rung, how long, and what comes when
  nobody takes the call, and the leg gets plain steps of FreeSWITCH for that. FusionPBX's script `ring_groups` does not run. The caller, the
  phones and the list of calls notice no difference. A group with something that RouteSphere does not do itself (a strategy `random`, call
  screening, follow me or forwards of the group, a prefix, a distinctive ring, a mail about a missed call, a value in an unusual form) is
  rung by the script as before, as one of the leg's steps. RouteSphere's log says why. This needs the column `ring_group_missed_call_app`
  in the login's rights (jobs/routesphere-settings); without it every group is left to the script.

- **`codes`:** a phone dials one of FusionPBX's codes, or a menu, a forward or a transfer leads there. RouteSphere gives the leg the steps that
  the code's row has. FusionPBX's scripts do the work as before, as one of these steps: they play the messages, find the call that is picked
  up, and store a forward. These codes are meant:
  - voicemail: `*97`, `*98`, `*99<extension>`, `*4000`, and an extension that calls itself
  - pick up a call: `*8`, `**<extension>`, `*97<extension>`
  - park a call and take it back: `*5900` to `*5999`. When a phone sends a call to a parking place, FreeSWITCH has already looked whether the place
    is free, and RouteSphere reads that off the call
  - settings of the phone: `*72` to `*74` (forward), `*77` to `*79` (do not disturb), `*21` (follow me)
  - `*67<number>`, `*69`, `*0<code>`, `*411`, `*925`, the clock `*9170` to `*9172`, echo `*9195` and `*9196`, hold music `*9664`
  - the agents of a queue: `*22`, `*23`, `*24`
  - our own speed dial, `*<one to three digits>` (jobs/speed-dial). Its row stands before all others. When nobody has set that code, the next row
    with the same code counts

  With FusionPBX stay the codes whose row holds a PIN (`*8<extension>`, `*33<extension>`, `*732`, `*75`), because the PIN does not leave
  FusionPBX's database, the test tones `*9197` and `*9198`, and the redial `*870`: the row of `*8<extension>` counts for it too.

- **`queue`:** the call comes to a queue of the call center. RouteSphere gives the leg the steps that the queue's row has: the greeting, the
  name with its prefix, the queue, and what comes when nobody took the call. FreeSWITCH's own engine (`mod_callcenter`) runs the queue as before: the
  music, the order of the agents, their status and the recording. RouteSphere knows from this step on that the caller waits. Whoever waits holds
  no channel of the customer's limit until somebody talks with them, and a call for a queue comes in even when all channels are taken. Without this
  word every caller in a queue counts.

- **`conference`:** the call comes to a conference room. RouteSphere gives the leg the steps that the room's row has, and FreeSWITCH's own engine
  (`mod_conference`) brings the callers together as before: the music for the first one, the sounds when somebody comes or goes, the profile
  and the flags of the room. A room with a PIN stays with FusionPBX, because the PIN does not leave FusionPBX's database.

## When RouteSphere does it

It gives the leg its steps in one message:

    sendmsg <leg>
    call-command: xferext
    application: multiset ^^~rs_ask=~<more values that are known>
    application: <every other step>

Values that are fixed are set together, and never past a step that looks at one of them. It is no transfer. FusionPBX makes a line of each transfer in the call's details, and one of them would be a missed call.

A message that comes too late would cut what the call does by then. So RouteSphere first keeps the leg from going on by itself. The command for
that does nothing when the leg no longer waits with this mark, and then no message is sent.

**A caller who hears something already** (the call is answered, or has early sound) can press keys, and a key ends the wait. So the leg gets a
second wait behind the first one:

    expand uuid:<leg> uuid_setvar ${cond('${variable_rs_ask} ${variable_rs_then}' == '<mark> eval' ? <leg> : none)} rs_then lua:~session:sleep(3000)--<mark>

- The leg takes its steps while it waits. It needs the second wait only when a key was pressed between the two commands.
- This second wait does not look at keys. They stay in FreeSWITCH's memory until a step asks for them: who knows the menus and types ahead
  reaches the same place as with FusionPBX alone.
- The mark behind it is a remark for Lua. It shows to which question this wait belongs.
- The message has one step more then, `unset rs_then`, and it comes first. So it shows when the leg has taken its steps.
- RouteSphere looks after that 0.1 seconds later. A leg whose sound does not run through FreeSWITCH (the setting "SIP Bypass Media" of an
  extension) looks for no messages while it waits. The steps would stay with it and cut the call later on. So it is parked for them, like a
  phone that only rings. This happens when the phone that was called sends sound already and then refuses the call.
- If RouteSphere died just between the two commands, the call goes on through FusionPBX's rows after the second wait.
- A row that an older version of this job wrote has no `rs_then`. Then the command does nothing, and FusionPBX runs the call.

**A phone that only rings** has no keys to lose, and such a leg looks for no messages while it waits. So it is parked for a moment:

    expand uuid:<leg> uuid_setvar ${cond('${variable_rs_ask}' == '<mark>' ? <leg> : none)} park_timeout 3:NORMAL_TEMPORARY_FAILURE
    expand uuid:<leg> uuid_park   ${cond('${variable_rs_ask}' == '<mark>' ? <leg> : none)}

- If RouteSphere died just between `uuid_park` and the message, FreeSWITCH would end the call after 3 seconds.
- A leg with sound must not be parked this way: FreeSWITCH throws the keys away that are pressed until the steps come.

**After the ringing** FusionPBX has a script, `failure_handler`, that looks for a forward on busy or without an answer. Before this script
the leg asks RouteSphere a second question:

    <action application="multiset" data="^^~rs_ask=${create_uuid()}~rs_since=${strmicroepoch()}~rs_then=eval"/>
    <action application="event" data="Event-Name=CUSTOM,Event-Subclass=routesphere::rang"/>
    <action application="sleep" data="${cond('${expr(below(${strepoch()}-${hash(select/routesphere/alive)},15)*(1-0${rs_silent}))}' == '1' ? 2000 : 0)}"/>
    <action application="unset" data="rs_ask"/>
    <action application="execute_extension" data="${rs_then} inline"/>
    <action application="multiset" data="^^~rs_then=~rs_silent=${expr(max(0${rs_silent},above(${strmicroepoch()}-${rs_since},1900000)))}"/>

These steps come from RouteSphere, not from the row. RouteSphere forwards the call, or it lets the leg go on: then FusionPBX's script and the
voicemail run. They also run when RouteSphere is gone by then: without a wait, or after 2 seconds when it crashed in the last 15. Where the
script forwards the call, the next step does not ask again.

**In the middle of a ring group** the leg asks with the same steps and the event `routesphere::group`, where the script would look at
something:

- After the greeting, because a phone may have come or gone meanwhile.
- Before the next member of a group that rings one after the other (strategy Rollover), because a member who is on a call is left out. The
  event then names who has not rung yet, for example `RouteSphere-To-Come=102 103`.

The leg's list is complete without an answer, up to what comes when nobody takes the call. So a group rings on when RouteSphere is gone.

`sync-rest-api.sh` does not deploy the folders under `jobs/`. Copy this folder to the server and run it there.

RouteSphere needs `routesphere.pbx.enabled=true` (routesphere, module `callflow-pbx`), an event socket connection to this
FreeSWITCH, and `mod_hash` and `mod_lua`, which FusionPBX loads by default.

## What it costs

A few more conditions and two events for each step, and the time of one round trip to RouteSphere. With RouteSphere on the same
server that is a few milliseconds. With the word `first` a step costs less than with FusionPBX alone, because FreeSWITCH does not go through the rows.
