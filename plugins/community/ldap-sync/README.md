# LDAP / Active Directory contacts

Reads the people of your company directory (Active Directory, OpenLDAP) into the AiPBX
phonebook (**Phonebook** page). Desk phones that use the AiPBX LDAP phonebook then find them by name
and show who is calling. Nothing is ever written to your directory.

Requires AiPBX 1.77.1 or newer (the shared phonebook, its LDAP server and `php-ldap`).

## Setup

1. **Integrations → Plugins**: install **LDAP / Active Directory contacts** and open it.
2. Fill in the server, the connection (LDAPS recommended), a read-only user, the search base and
   the filter. For Active Directory the user can be written as `reader@example.local`.
3. **Test the connection**: shows how many people with a number were found, without changing anything.
4. **Read now**, or wait for the interval (default 60 minutes).

## Two directories

A company with two Active Directory domains, for example two domains in trust, can read both into one
phonebook. Turn on **Read a second directory** and fill in its server, connection, read-only user and search
base.
- The filter of the second directory may stay empty: it then uses the first one's.
- The attribute mapping is shared.
- **Test the connection** tries both directories and says how many people each has.

How the two lists are joined:
- **Same person in both:** someone with the same e-mail address in both directories is listed once, as the first directory has them.
- **Inside one directory:** nothing is merged.
- **One directory cannot be read:** the whole read stops and the phonebook is left as it is. Otherwise the people of a directory that is only unreachable would be removed. The error names the server.
- **Approval:** adding or changing the second directory requires a preview and an approval, like a change to the first. With one directory, updating the plugin asks for nothing new.

## How it works

- Each read takes every matching entry (in pages of 500, so large directories work), maps the
  attributes in the settings and keeps those with a name and at least one number.
- New people are added, changed ones updated, people who left the directory removed, all under the
  source `ldap-sync`. Contacts added by hand on the Phonebook page are never touched.
- When the directory answers with nobody (a wrong base or filter), the phonebook is left as it is.
- The certificate of the directory is checked unless you turn that off for a test server.

## Preview and approval

Use **Preview changes** to see how many contacts the next read would add, update,
or remove. A changed directory source or contact mapping requires approval when
contacts are already present. A read also requires approval if it would remove
at least 50 contacts, or at least two contacts and 20% of the synchronized list.
On the first read after installing this safeguard, existing deletions require
approval until a successful read establishes a baseline. An empty directory
result keeps the phonebook as it is. Approval expires after 15 minutes and
applies only if the next read produces the same plan.

## Tests

```bash
php plugins/community/ldap-sync/tests/ldap_sync_test.php
```

## Changes

### 1.0.0

- First version.

### 1.0.1

- Active Directory `objectGUID` values are always read as binary, so a contact keeps the same ID.
- Only one sync runs at a time.
- Certificate checking is set on the directory connection itself, for LDAPS and STARTTLS.

### 1.2.0

- An optional second directory (for example a second Active Directory domain), read into the same phonebook.
- The plugin page and its messages are translated, and every text is in the 24 languages of the portal.
