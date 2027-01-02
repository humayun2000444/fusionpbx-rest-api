# routesphere-settings: a login that can read the PBX settings and nothing else

One FreeSWITCH serves both FusionPBX and RouteSphere, and RouteSphere has to know what a dialled number is: an extension, a ring
group, an IVR, an outside number. That stands in FusionPBX's database. This job makes a login there for config-manager, which
reads the settings and gives them to RouteSphere. A gateway's address and settings are among them, its login name and password are not.

## Use

Run it as root on the server that has FusionPBX's database, from any folder:

    bash login.sh show                     # what the login may read; changes nothing
    bash login.sh create <password file>   # make the login, or bring its rights in line with the list in the script
    bash login.sh remove                   # take the login away

- `create` makes up the password and writes it into the file you name (readable for root only). It is shown nowhere. When the
  login and the file are there already, the password stays.
- Is there more than one database server on the machine, set `PGPORT`. The script refuses a database that is not FusionPBX's.
- `sync-rest-api.sh` does not deploy the folders under `jobs/`. Copy this folder to the server and run it there.

## What it changes

- **In the database:** one more login, `routesphere_reader`, with the right to read the columns listed in the script. FusionPBX's
  tables, rows and own login stay as they are. FusionPBX does not notice it.
- **On the server:** nothing. The database keeps listening where it listens today. If that is only 127.0.0.1, config-manager needs
  a way to it, for example an SSH tunnel.

## What the login can do

- Read the columns in the list. No password of a phone, no voicemail password, no PIN and no mail address is among them, and the
  script asks the database for that each time.
- Of the settings on an extension's page "Extension Settings" read only the names, not the values: anybody can write anything there. RouteSphere needs to know
  that there is one, and asks FreeSWITCH for the value when a call needs it.
- See which transaction wrote a row (PostgreSQL's own column `xmin`), nothing about the transaction itself. By this config-manager knows which domain has changed, so
  RouteSphere reads that one again and not all of them.
- Not write: it has no right to, and its connections are read-only.
- Not get in the way: 5 connections at most, a query ends after 10 seconds, it waits 2 seconds for a lock.
- Its queries are not compiled (`jit = off`). With many domains PostgreSQL takes some of them for long ones and compiles them first, which takes longer than the
  query itself: with 282 domains the incoming numbers took 380 ms, and 85 ms without it. This counts for this login only.
- **`dialplan_xml` is the exception to know about.** It is the text FreeSWITCH runs, and some of FusionPBX's own rows have a PIN
  in it (recordings, eavesdrop, wake-up call). config-manager reads that text and passes on only the conditions, the names of the
  applications, and where a call is sent. Keep the password file as safe as the other passwords.

## All of it at once, without the login: `dump.sh`

Before a server gets a config-manager we want to know what RouteSphere would do with the calls of its domains. `dump.sh` writes out what the login could read, of all domains, one line of JSON for each
row. It takes the list of columns from `login.sh`, so that has to lie beside it. config-manager's `tools/pbx-settings/from-dump.sh` makes of it what config-manager itself would give out, and
RouteSphere's `callflow-pbx/survey` says what it would do with each call.

    ssh <server> "sudo bash <this folder>/dump.sh" | <config-manager>/tools/pbx-settings/from-dump.sh <empty folder>

- It changes nothing and makes no login. The connection is read-only, a query ends after 10 seconds, and it waits 2 seconds for a lock. It takes a few seconds and reads no call records. On a server
  with a live copy of its database it can run there too.
- **There are PINs in what comes out**, and keys that somebody wrote into the dialplan: it has `dialplan_xml` as it is stored, see above. from-dump.sh keeps them back as config-manager does. So send
  it there through a pipe, as above, and it is never in a file. It does not write to a terminal, but through ssh it cannot see yours: without the pipe the PINs would stand on your screen.
- The rest are the customers' settings, with names and phone numbers. Do not pass them on.
- When something goes wrong on the way, the last line is missing, and from-dump.sh takes nothing.

## Another table or column

Add it to the list in `login.sh` and run `create` again. config-manager passes on what the login may read, so it needs no change.
A column that a FusionPBX does not have is left out, and `show` names it. (Two versions of FusionPBX differ in a few.)

Why no database views, which could hide the columns too: PostgreSQL does not let anybody change a column that a view uses, so
FusionPBX's own updates would fail.
