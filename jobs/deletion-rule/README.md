# What customers read about the deletion of old recordings

Until 2026-12-23 the portal and the monthly e-mail said on both platforms: "Recordings
from before 28 September are scheduled for deletion on 1 January." In fact both deleted
every night whatever was older than 90 days. Now each says what it does:

    CCL    monthly   on the 1st, what is more than 95 days old then
                     the cleanup was changed: jobs/recordings-sync
    BTCL   daily     every night, 90 days after the call
                     the text was changed; the cleanup stays as it is

BTCL keeps its cleanup because it has about 28 million call records a month: deleting
those at once on the 1st, and keeping them until then, is too much for that server.

`lib/retention_rule.php` has both rules. The default setting `recordings / deletion_rule`
picks one (Advanced > Default Settings); without it, it is `monthly`. The nightly counts,
the portal and the e-mail follow it. If the cleanup of a server is changed, change this
as well.

## Install, on BTCL only

After `deploy/sync-rest-api.sh ... --apply`:

    sudo bash jobs/deletion-rule/install.sh --check
    sudo bash jobs/deletion-rule/install.sh

It refuses on any other server than BTCL's, and when the cleanup does not delete every
night after 90 days. The portal needs its new version too
(btcl-hosted-pbx, RetentionBanner.jsx); until then it still names a date.

## The e-mails of BTCL

They have not gone out since 20 September 2026. The setting `rtc_base_url` sends them
through https://vbs.alaapcloud.gov.bd:4000. As of 2026-12-23 that port shows the
certificate of another site (since 3 December), and the nginx there answers 403 to this
path on port 443 as well. The portal reaches the same service through the PBX's own
address, https://ippbx.alaapcloud.gov.bd/FREESWITCHREST, and it accepts the PBX's key.

    sudo bash jobs/deletion-rule/install.sh --emails-on

changes the address to that one, after trying it without sending anything. From then on the
e-mails go out again, 14 and 3 days before the 1st of each month at 09:30: the first to
every customer with 10 or more recordings, the second only to those who have not
downloaded everything. To see them before:

    sudo -u www-data php /var/www/fusionpbx/app/rest_api/jobs/recording-retention-notify.php --dry-run --send-now --show-body

With the daily rule the e-mail covers the next 31 days, that is until the next one, and
does not offer to hold recordings: nothing on that server could.

## Undo

    sudo bash jobs/deletion-rule/install.sh --undo /var/backups/fusionpbx-patches/<time>-deletion-rule

## Test

`bash test.sh`, not as root; needs PHP with pdo_pgsql and curl and the PostgreSQL server
programs. It makes its own database and a make-believe e-mail service in /tmp.
