# Voicemail passwords that nobody can type

The password of a voicemail box is typed on a phone: for the messages (`*97`, `*98`), and for the codes that ask for it. FusionPBX's
scripts take only digits there. Until 2027-01-01 `extension-create` gave a new box a password with letters, so nobody could open such a box
from a phone.

- New boxes get a password of digits since 2027-01-01.
- `extension-create` and `voicemail-update` refuse a password that cannot be typed (`lib/voicemail_password.php`: 3 to 20 digits). The
  portal sends an unchanged password along with every save, and that one is not refused.
- This job gives the older boxes a new one: as many digits as the setting `voicemail / password_length` says.

Nobody loses anything by it: with the old password nobody could get in. Greetings and messages stay as they are.

## Run

    sudo php jobs/voicemail-passwords/passwords.php plan       # how many boxes of each domain; changes nothing
    sudo php jobs/voicemail-passwords/passwords.php apply      # do it; names the way back

It prints no password. Nothing has to be restarted, and calls that are up are not touched. On a second server whose database is a copy of
the first one's there is nothing to do.

The old passwords are kept in a folder that only root can read. Delete it when it is no longer needed.

## Tell the customers

Their administrator sees the new password in the portal, in the settings of the voicemail box, and can set another one there. Whoever is in
the box by phone can change it in the menu.

## Undo

    sudo php jobs/voicemail-passwords/passwords.php rollback <folder>

A box whose password somebody has changed since keeps it.
