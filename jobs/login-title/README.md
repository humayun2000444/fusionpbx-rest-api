# Login page tab title from the theme title setting

## What and why (CCL, 2026-12-07)

Every FusionPBX page puts the **theme / title** default setting in the browser
tab ("Extensions - CCL PBX"), except the login page: its tab title is the fixed
word "Login" (`$text['button-login']`), set in code, with no setting for it.

CCL wanted the login tab to read **CCL PBX** as well. `database.php` here is
the live login plugin
(`core/authentication/resources/classes/plugins/database.php`, md5
`92c3e26d7b1091d77cc5baeddab92fa5`, identical on CCL .109 and .105) with one
marked change (`[login-title]`): the tab title is the theme title setting, and
still "Login" when that setting is missing or empty. So the title is kept in
one place, Default Settings > theme > title.

Only the `database` login method is changed; it is the only one enabled on CCL
(`authentication > methods`). The email, totp and ldap plugins still title
their pages "Username" / "Verify" / "Login". Nothing on the page itself
changes, only the `<title>`.

## Install / check / undo (on each PBX, as root)

```
cd /tmp/rest_api-src/jobs/login-title   # git archive origin/master, extracted
bash install.sh --check     # shows the live md5 and the diff; changes nothing
bash install.sh             # backs up the live file, installs ours
bash rollback.sh            # puts the newest backup back
```

The installer installs only over the known version. A FusionPBX upgrade
replaces this file without warning, and the tab goes back to "Login": run
`install.sh` again afterwards (it stops and shows the diff if the new file
differs from the one this patch was made from).
