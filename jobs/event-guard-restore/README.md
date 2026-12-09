# Keep Event Guard's blocks across a reboot

## Why (BTCL, 2026-12-09)

Event Guard blocks an address with `iptables -I sip-auth-ip|sip-auth-fail -s <ip> -j DROP`
and records the block in `v_event_guard_logs`. It never re-applies those records
when it starts. The rules exist only in the running kernel, and
`netfilter-persistent` loads whatever `rules.v4` someone last saved by hand.
A reboot that day silently dropped 18 blocks that the database still showed as
"blocked": scanners, and phones guessing passwords.

Restoring every "blocked" row would be wrong. BTCL had **409** such rows with no
rule, lost in earlier rebuilds. 352 of them were over 90 days old, and most of
the `sip-auth-fail` ones were Bangladeshi dynamic addresses that may belong to
another customer by now. So this job puts back **what the firewall held**:

- `--save` writes the current Event Guard DROP rules to
  `/var/lib/event-guard-restore/blocks`. It runs at shutdown (the unit's
  `ExecStop`) and every 15 minutes from cron, in case of a crash or power cut.
  It refuses to save until this boot's restore has run, so it can never
  overwrite the snapshot with the reduced post-boot set.
- At boot, `event-guard-restore.service` runs after PostgreSQL and Event Guard.
  It re-adds the snapshot, plus anything the database blocked in the last
  **7 days** (`RESTORE_DAYS`), which covers blocks newer than the last snapshot.

An address is skipped when any of these holds:
- its newest row for that chain on this host is no longer `blocked` (it was unblocked);
- an access-control `allow` node covers it (Event Guard never blocks those);
- it is not a plain IPv4 address (Event Guard only drives iptables).

## Use

```
sudo bash install.sh                                     # install + enable + first snapshot, shows what a restore would add
sudo /usr/local/sbin/event-guard-restore.sh --check      # what a restore would add now
sudo /usr/local/sbin/event-guard-restore.sh              # restore now (snapshot + last 7 days)
sudo /usr/local/sbin/event-guard-restore.sh --days 90    # also older database blocks, one-off
sudo bash rollback.sh                                    # remove; rules already added stay
```

Log: `/var/log/event-guard-restore.log`, plus syslog tag `event-guard-restore`.
To unblock an address for good, use Event Guard's Unblock (portal or GUI). That
marks it `unblocked` in the database, and from then on it is not restored.
