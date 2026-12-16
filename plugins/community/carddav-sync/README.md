# CardDAV Contacts Sync (`carddav-sync`)

Synchronizes contacts from any RFC 6352 CardDAV address book (Nextcloud, OwnCloud, Baikal, Radicale, Synology Contacts, SOGo, DavMail, iCloud) into the AiPBX shared phonebook (`phonebook_contacts`, source `carddav-sync`).

Once synced, incoming calls automatically display caller names via Asterisk reverse number lookup (`[sub-phonebook-name]`), CDR reports can be searched by caller name, and desk phones see the contacts via the built-in AiPBX LDAP phonebook server.

## Configuration

1. Install and enable **CardDAV contacts** under **Plugins**.
2. Enter your **CardDAV address book URL** (e.g. `https://cloud.example.com/remote.php/dav/addressbooks/users/alice/contacts/`).
3. Enter your **Username** and **Password** (or app password).
4. Click **Test the connection**, **Preview changes**, and **Sync now**.
5. Enable **scheduled CardDAV contact sync** to keep contacts updated automatically.

## Security

- Runs outbound CardDAV `REPORT addressbook-query` calls inside an isolated systemd plugin service (`service/runner.php`).
- XML responses are parsed with `LIBXML_NONET` and external entity expansion disabled.
- Mass deletions or source URL changes require explicit preview approval before modifying `phonebook_contacts`.
- Contacts from other sources (`manual`, `ldap-sync`, `outlook-sync`, `exchange-ews-sync`) are never touched.
