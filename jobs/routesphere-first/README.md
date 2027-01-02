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

    <condition field="${expr(below(${strepoch()}-${hash(select/routesphere/alive)},15))}" expression="^1$"/>
    <condition field="${rs_silent}" expression="^0?$"/>
    <condition field="${expr(equal(0${rs_left},${profile_created_time}))}" expression="^0$"/>
    <condition field="destination_number" expression="^[0-9*#+]{1,40}$">
        <action application="event" data="Event-Name=CUSTOM,Event-Subclass=routesphere::start" inline="true"/>
        <action application="multiset" data="^^~rs_ask=${create_uuid()}~rs_since=${strmicroepoch()}~rs_then=eval"/>
        <action application="event" data="Event-Name=CUSTOM,Event-Subclass=routesphere::call,RouteSphere-Does=outside extension"/>
        <action application="sleep" data="2000"/>
        <action application="unset" data="rs_ask"/>
        <action application="execute_extension" data="${rs_then} inline"/>
        <action application="multiset" data="^^~rs_then=~rs_silent=${expr(above(${strmicroepoch()}-${rs_since},1900000))}"/>
    </condition>

- **The first condition is the heartbeat.** RouteSphere writes FreeSWITCH's own time into `hash routesphere/alive` every 5 seconds.
  Older than 15 seconds, or not there: the row does not match.
- **The third condition only counts when the domain has the other row too,** see there. Otherwise it always holds.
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

## Watching a domain

A new row has no feature, so RouteSphere may do nothing: FusionPBX runs every call of the domain, and RouteSphere writes into its log what it would have
done. It is the last look before RouteSphere runs the first call of a customer. After a day, compare the two:

    dialplan.php on <domain>                          on the PBX; a step takes some milliseconds longer from now on
    shadow.py legs <log> <domain> > ids               where RouteSphere's log is (the program belongs to the testbed's tools)
    flows.sh < ids > lists                            on the PBX, as root: FreeSWITCH's own list for each of these legs
    shadow.py live lists <log>                        where the log is

The last one says how many lists are the same, names each difference, and says what RouteSphere would have left to FusionPBX and why. `flows.sh` only reads, by the
call's id. Its answer holds the customer's numbers: keep it in a file that nobody else can read (`umask 077`), and delete it afterwards.

## Before all other rows: the word `first`

    php dialplan.php does <domain> first outside extension incoming time ivr group codes queue conference broadcast

FreeSWITCH spends most of the time of a step on going through the rows. It asks for a setting of the dialled phone about 20 times there, and each time it runs a script and
reads a file. RouteSphere has all these settings in its memory. So with this word the domain gets a second row, at order 5, before all others, and that one asks while FreeSWITCH
goes through the rows. When RouteSphere does the step, FreeSWITCH looks at no other row: RouteSphere has gone through them itself, and gives the leg the complete list with the
values filled in. When it leaves the step to FusionPBX, FreeSWITCH goes on to the next row, as if this one was not there.

    <condition field="${expr(below(${strepoch()}-${hash(select/routesphere/alive)},15))}" expression="^1$"/>
    <condition field="${rs_silent}" expression="^0?$"/>
    <condition field="${direction}${original_destination_number}" expression="^inbound$"/>
    <condition field="destination_number" expression="^[0-9*#+]{1,40}$">
        <action application="multiset" data="^^~rs_ask=${create_uuid()}~rs_then=~rs_left=${profile_created_time}" inline="true"/>
        <action application="event" data="Event-Name=CUSTOM,Event-Subclass=routesphere::call,RouteSphere-Does=first outside extension" inline="true"/>
        <action application="lua" data="~local api, leg = freeswitch.API(), session; ... " inline="true"/>
    </condition>
    <condition field="${rs_then}" expression="^park$|^lua:">
        <action application="execute_extension" data="${rs_then} inline"/>
        <action application="multiset" data="^^~rs_ask=~rs_then=~rs_silent=1"/>
        <action application="execute_extension" data="${destination_number} XML ${context}"/>
    </condition>

- **The wait is a line of Lua,** because the application `sleep` cannot run while FreeSWITCH goes through the rows. It looks every millisecond whether an answer has come. It also ends
  when the caller hangs up, and after 2 seconds. Then it takes the mark `rs_ask` away, so a word that comes later does nothing. If there was no answer, it sets `rs_silent=1`.
- **The answer is in `rs_then`.** `eval` means "FusionPBX does it": the last condition does not hold, and FreeSWITCH's search goes on. With any other word FreeSWITCH stops here
  (`continue="false"`), and the leg waits in this way for its steps, see "When RouteSphere does it".
- **The last two steps** only run when these steps never come, because RouteSphere was killed between its two commands. Then FusionPBX's rows take the call, and it asks no more.
- **`rs_left` keeps the call from asking twice.** It holds the time at which this step of the call began. The row at order 11 finds the same time and does not match. A transfer begins a
  new step with a time of its own, and that one asks.
- **The row at order 11 stays, for the legs that this one leaves out.** FreeSWITCH changes the caller for the called party on a leg that it has called itself: the far
  end of an outside call that a phone transfers, or click to call. It does the same on a leg that was joined with another one later on (`uuid_bridge`, for example by an
  attended transfer). It does so once, after its search through the rows and before the first step that it found there. FusionPBX's rows look at these names during
  the search. So for such a leg the search has to come first, and the question after it. Otherwise a parked call, for example, would show the customer's own number
  in the place of the other one's. These legs take the time that FusionPBX takes, all others save it. The third condition tells them apart: `direction` says who began
  the call, and `uuid_bridge` writes `original_destination_number`.
- **When the heartbeat is old, the row does not match,** and FreeSWITCH goes on to the other rows at once.
- **When RouteSphere is not sure what the rows come to, it leaves the step to FusionPBX:** a setting that it may not read, a function that it does not know, two rows
  with the same order number of which the order matters.
- **No other row may stand before this one** (below order 5). It would run a second time when RouteSphere does the step. FusionPBX itself has none.
- This row is for a domain. In `public` there is only the one at order 11: there the number's own row comes first.
- `does` without `first` takes it out again. `on`, `off` and `remove` are for both rows.

An earlier version sent the call through all rows a second time when a step was left to FusionPBX (`execute_extension <number> XML <context>`). That is not the same as FusionPBX alone.
FreeSWITCH works with a copy of the caller's data for such an inner list, and drops the list when the sound of the call goes past FreeSWITCH. And when a colleague gives a call away
while the other phone still rings, the caller gets only the rest of the outer list: without an answer the call was cut off, in the place of the voicemail.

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
    php dialplan.php does  <domain> first outside extension incoming time ivr group codes queue conference broadcast   # what RouteSphere may do itself; without a feature: nothing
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

  Two features of our own API belong to it. A boss with a secretary (jobs/boss-secretary): RouteSphere does what the script
  `boss-secretary-busy-check.lua` does, and the script does not run. Whoever changes one of the two changes the other. And an extension of
  another branch, `<prefix><extension>` (`actions/branch-dialplan-generate.php`): the leg rings the phone in the other domain directly, as the
  row says. The rows of that domain do not count for such a call, and that domain need not have moved.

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

- **`broadcast`:** the domain's campaigns (voice broadcast). This is no step of a call, so no call asks for it: the API looks the word up when it
  would hand a campaign's numbers to FreeSWITCH's clock (`lib/routesphere.php`, `lib/campaign_calls.php`). With the word RouteSphere paces the campaign and
  places the calls, one channel for each where FusionPBX's way needs up to five. The pages, the actions and the tables stay as they are, and
  the API stays the only one that writes the tables. RouteSphere also has to reach the API (`actions/campaign-calls.php`), which takes a key for it. It asks at least
  once a minute and the API keeps the time of that in `hash routesphere/campaigns`. When it has not asked for 150 seconds, or gives no sign of life for 15, the next campaign
  runs without it, and the numbers that it left waiting are called without it too, a few minutes later. Calls that are up go on in any case.

## When RouteSphere does it

It gives the leg its steps in one message:

    sendmsg <leg>
    call-command: xferext
    application: multiset ^^~rs_then=~rs_ask=~<more values that are known>
    application: <every other step>

The first step puts an end to the question, so it shows that the leg has taken its steps. Values that are fixed are set together, and never past a step that looks at one of them. It is
no transfer. FusionPBX makes a line of each transfer in the call's details, and one of them would be a missed call.

A message that comes too late would cut what the call does by then. So RouteSphere first keeps the leg from going on by itself. The command for that does nothing when the leg no longer
waits with this mark, and then no message is sent. How the leg waits for its steps depends on whether the caller hears something already (the call is answered, or has early sound):

- **A phone that only rings** has no keys to lose, and while it sleeps it looks for no messages. So it is parked for a moment. If RouteSphere dies just then, FreeSWITCH ends the call after
  3 seconds (`park_timeout`).
- **A caller who hears something already** can press keys. A parked leg would throw them away, and `sleep` would end with the first one. So such a leg gets a wait that looks for messages and
  leaves the keys where they are: `lua:~session:sleep(3000)--<mark>`. Who knows the menus and types ahead reaches the same place as with FusionPBX alone. The mark behind it is a remark for
  Lua. It shows to which question this wait belongs. If RouteSphere dies just then, the call goes on through FusionPBX's rows.

**At the row before all others** one command is enough, because the leg looks for the answer itself:

    expand uuid:<leg> uuid_setvar_multi ${cond('${variable_rs_ask}' == '<mark>' ? <leg> : none)} park_timeout=3:NORMAL_TEMPORARY_FAILURE;rs_then=park
    expand uuid:<leg> uuid_setvar_multi ${cond('${variable_rs_ask}' == '<mark>' ? <leg> : none)} rs_then=lua:~session:sleep(3000)--<mark>

And this is its word for "FusionPBX does it":

    expand uuid:<leg> uuid_setvar ${cond('${variable_rs_ask}' == '<mark>' ? <leg> : none)} rs_then eval

**At the other row** the leg sleeps in the middle of its list. One that only rings is parked there:

    expand uuid:<leg> uuid_setvar ${cond('${variable_rs_ask}' == '<mark>' ? <leg> : none)} park_timeout 3:NORMAL_TEMPORARY_FAILURE
    expand uuid:<leg> uuid_park   ${cond('${variable_rs_ask}' == '<mark>' ? <leg> : none)}

One with sound takes its steps while it sleeps. In case a key ends that, it gets the other wait behind it:

    expand uuid:<leg> uuid_setvar ${cond('${variable_rs_ask} ${variable_rs_then}' == '<mark> eval' ? <leg> : none)} rs_then lua:~session:sleep(3000)--<mark>

**With sound RouteSphere looks after the leg 0.1 seconds later,** at both rows. A leg whose sound does not run through FreeSWITCH (the setting "SIP Bypass Media" of an extension) looks for no
messages while it waits. The steps would stay with it and cut the call later on. So it is parked for them, like a phone that only rings. This happens when the phone that was called sends
sound already and then refuses the call.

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
server that is a few milliseconds. With the word `first` a step that RouteSphere does costs less than with FusionPBX alone, because FreeSWITCH does not go through the rows.
