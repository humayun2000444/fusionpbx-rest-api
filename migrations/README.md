# migrations/

SQL applied by hand, in file-name order, on each PBX that needs it.

## Table owner: always fusionpbx

Since 2026-12-09 the `fusionpbx` database role is **not a superuser**: the CCL and
BTCL incidents used superuser rights to run system commands (`COPY ... TO
PROGRAM`). rest_api connects as `fusionpbx` and can only use tables it owns or
was granted.

Migrations are usually run as `postgres`, and every table they create is then
owned by `postgres`, which makes it invisible to the API. On CCL that was 22
tables (order confirm, smart IVR, callback, branch groups) when the right was
removed. So after applying a migration:

```
sudo -u postgres psql -d fusionpbx -f migrations/<file>.sql
sudo bash deploy/fix-table-owner.sh --apply      # hands new tables to fusionpbx
```

Or run the migration as fusionpbx in the first place. `deploy/sync-rest-api.sh`
warns about any table in `public` not owned by `fusionpbx`.
