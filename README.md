# FusionPBX REST API
An HTTP API for [FusionPBX](http://www.fusionpbx.com/).

# Install
To install it, clone into fusionpbx's `app/` folder. Make sure this repo clones into a folder called `rest_api`.
Then log into the FusionPBX web interface, select Advanced -> Upgrade, check Schema and Menu Defaults, press Execute.

# Use

To use the API you must have an API token. superadmins can generate these by opening the REST API app from the FusionPBX application menu. All requests must include a token in the HTTP Authorization header.

Note that when generating a token, the token is shown once and cannot be shown again (you can always generate another one and delete the missed one)

The API endpoint is displayed on the API token page, and is generally in the format `https://<your fusionpbx>/app/rest_api/rest.php`. All requests to it are HTTP POST requests with a JSON
body that must include an `action` parameter with a value of the action you wish to use (see below). For example, the `domain-details` action with parameter `domain_name=fusionpbx.example.net`:

```
$ curl -s --user "5bc14e83-fc4e-4578-99b8-c7151eb2ec54:jM2GQuYgQTkIGE6nJ2SP" -d '{"action": "domain-details", "domain_name": "fusionpbx.example.net"}' https://fusionpbx.example.net/app/rest_api/rest.php | jq
{
  "domain_uuid": "3a644e67-de8f-4798-b07e-6f22c33a656e",
  "domain_parent_uuid": null,
  "domain_name": "fusionpbx.example.net",
  "domain_enabled": true,
  "domain_description": "",
  "insert_date": null,
  "insert_user": null,
  "update_date": null,
  "update_user": null
}
```

# Security

## Restricting which addresses may call the API

`rest.php` can be limited to a list of caller IP addresses. Create the file
`/etc/fusionpbx/rest_api_allowed_ips` on the FusionPBX server, one address per
line:

```
# /etc/fusionpbx/rest_api_allowed_ips
# provisioning backend
192.0.2.10
198.51.100.7         # trailing comments are fine
2001:db8::10         # IPv6 works too
```

- When the file exists, only the listed addresses may call `rest.php`. Any other
  caller gets HTTP 403 with `{"error": "forbidden"}`, and a line is written to the
  PHP error log (`rest_api: rejecting request from <address>: not listed in ...`).
- When the file does not exist, there is no restriction (the behaviour of earlier
  versions), so installations that do not need the list are unaffected.
- A file that exists but lists no address, or cannot be read by the PHP-FPM user,
  blocks every caller (fail closed). Make it readable by `www-data`, e.g.
  `chown root:www-data` and `chmod 640`.
- Exact addresses only (no CIDR ranges). `#` starts a comment; blank lines are
  ignored. An IPv4-mapped IPv6 address (`::ffff:192.0.2.1`) matches its IPv4 form.
- The address checked is `REMOTE_ADDR` as PHP sees it. `X-Forwarded-For` is
  ignored, because any client can send it. If a reverse proxy sits in front of
  FusionPBX, list the proxy's address (or make the web server set `REMOTE_ADDR`
  to the real client address).
- The file is read on every request, so edits take effect immediately; no reload
  is needed.

## Input validation

Values that reach a shell command, a FreeSWITCH event-socket command or dialplan
XML are checked before use (`lib/input_validation.php`): extensions, domain
names, contexts, SIP profile names, caller ID numbers (digits and `+`) and names
(no quotes, braces or commas), phone numbers, ringback values, and the
application and data of dialplan actions (applications that run code such as
`system`, inline or path-based `lua`, `${api(...)}` expansions and variables such
as `api_on_answer` are refused). A value that fails is answered with HTTP 400 and
`{"error": "invalid <field>: <reason>"}` instead of being used. `action` and `app`
must be plain names (lowercase letters, digits, `-` / `_`).

`recording-create` stores audio only: `recording_filename` must be a `.wav`, `.mp3`
or `.ogg` name made of letters, digits, `.`, `_` and `-` (after the existing
clean-up of other characters to `_`), and the decoded `recording_base64` must start
with the header of that format (`RIFF....WAVE`, an `ID3` tag or MPEG frame sync, or
`OggS`). Anything else is answered with HTTP 400 and nothing is written.

# Actions
All actions are defined in the `actions/` directory of this repo. What follows is a best effort attempt to document them.

## `destination-create`

| Parameter     | Required | Description |
|---------------|----------|-------------|
| `domain_uuid` | yes      | Domain to add the destination to |
| `number`      | yes      | Phone number to add | 
| `extension`   | yes      | Extension to transfer calls for this number to |

Creates a new destination in FusionPBX.

## `destination-details`
| Parameter     | Required | Description |
|---------------|----------|-------------|
| `number`      | yes      | Inbound number to look up |

looks up details for a particular destination

## `domain-details`

| Parameter     | Required | Description |
|---------------|----------|-------------|
| `domain_uuid` | no       | UUID of the domain to look up. Required if `domain_name` is not specified. |
| `domain_name` | no       | Name of the domain to look up. Required if `domain_uuid` is not specified. |

looks up details of a domain. Mostly useful for converting between domain uuid and domain name.

## `extension-create`

| Parameter     | Required | Description |
|---------------|----------|-------------|
| `domain_uuid` | yes      | Domain to add extension to |
| `extension`   | yes      | Extension (number) to create |
| `caller_id_name` | no    | Caller ID name to set for outbound calls from the extension |
| `caller_id_number` | no  | Caller ID number to set for outbound calls from the extension |

create an extension

## `extension-details`

| Parameter          | Required | Description |
|--------------------|----------|-------------|
| `domain_uuid`      | yes      | Domain look up extension on |
| `extension_uuid`   | yes      | Extension (by UUID) to look up  |

get all details of an extension

## `extension-list`
| Parameter     | Required | Description |
|---------------|----------|-------------|
| `domain_uuid` | yes      | Domain to list extensions on |

List number, UUID and a few other details of all extensions on a given domain.


## `ringgroup-create`
| Parameter      | Required | Description |
|----------------|----------|-------------|
| `domain_uuid`  | yes      | domain to create the ring group on |
| `name`         | yes      | name for the ring group |
| `extension`    | yes      | Extension to route TO the ring group |
| `destinations` | yes      | JSON array of extensions to send calls from the ring group. Example: `[{"number": "100"}, {"number": "101"}, {"number": "102"}]` |
| `strategy`     | yes      | one of: `simultaneous`, `sequence`, `enterprise`, `rollover` or `random` |

Create a ring group

## `originate`
| Parameter          | Required | Description |
|--------------------|----------|-------------|
| `domain_uuid`      | yes      | domain to originate the call from |
| `caller_id_number` | yes      | caller ID number to display for both legs of the call |
| `caller_id_name`   | no       | an optional caller ID name to request. typically will be delivered for internal calls and stripped by the upstream provider for external calls |
| `destination_a`    | yes      | the number to call first  |
| `destination_b`    | yes      | the number to call second |

Call one number (destination_a) and connect the call to another number (destination_b) when it's picked up. The selected domain's internal dialplan is used, so internal extensions may be dialed.

Note that the call is ended when destination_a ends the call, so if one leg isn't expected to hang up, make it destination_b.

Use `destination_b=*9664` to indefinitely play hold music to destination_a.

## `cdr-list`
| Parameter          | Required | Description |
|--------------------|----------|-------------|
| `domain_uuid`      | yes      | domain to list call detail records from |

returns the the last 100 call detail records.
