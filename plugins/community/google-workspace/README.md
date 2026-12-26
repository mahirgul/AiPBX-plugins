# Google Workspace

Integrates AiPBX with Google Workspace (or a standalone Google account) via an isolated outbound-only PHP service:

1. **Google Contacts & Directory → Shared Phonebook** (`phonebook_contacts`, source `google-workspace`)
   - Imports contacts from Google Workspace Directory (`people:listDirectoryPeople`), My Contacts (`people/me/connections`), or both.
   - Imported contacts automatically power reverse Caller ID lookup, header quick-dial search, and desk phone LDAP directories.
   - Read-only: nothing is written back to Google, and other phonebook sources are never modified.
   - Bulk deletions (>= 50 contacts, >= 20% of synced contacts, or credential/scope changes) require explicit administrator preview approval.

2. **Google Calendar → Automatic Do Not Disturb (DND)**
   - Polls Google Calendar FreeBusy API for active AiPBX users (matched by email address) in batches of 50.
   - Enables DND (`sys_users.dnd_enabled` + Asterisk dialplan & BLF lamps) when a user is in a busy meeting, and clears DND once the meeting ends.
   - **Manual DND is never overwritten:** the plugin tracks only the DND states it enabled itself, and releases them automatically if Calendar Auto-DND is turned off.
   - Optionally ignores all-day events (>= 23 hours) and supports limiting monitoring to a list of emails.

Requires AiPBX 1.85.0 or newer.

## Setup Option A: Google Workspace Service Account (Recommended)

1. In [Google Cloud Console](https://console.cloud.google.com/), create or select a project and enable **Google People API** and **Google Calendar API**.
2. Create a **Service Account**, generate a **JSON key**, and copy its Client ID (numeric unique ID).
3. In **Google Admin Console → Security → Access and data control → API controls → Domain-wide Delegation**, add the Service Account Client ID with the read-only scopes you need:
   - `https://www.googleapis.com/auth/directory.readonly` (Workspace Directory contacts)
   - `https://www.googleapis.com/auth/contacts.readonly` (My Contacts)
   - `https://www.googleapis.com/auth/calendar.readonly` (Calendar FreeBusy Auto-DND)
4. In AiPBX (**Integrations → Plugins → Google Workspace → Settings**):
   - Select **Service Account (Google Workspace Domain-Wide Delegation)**.
   - Paste the Service Account JSON key (stored encrypted in the core secret store).
   - Enter a delegated Workspace user email (e.g. `pbxsync@example.com`).
   - Enable Contacts sync and/or Calendar Auto-DND, then click **Test** and **Sync**.

## Setup Option B: OAuth2 Refresh Token (Single Google Account)

1. Create an OAuth2 Client ID & Secret in Google Cloud Console and obtain a refresh token with `contacts.readonly` (and optionally `directory.readonly` and `calendar.readonly`).
2. Select **OAuth2 Refresh Token** in Settings and enter the Client ID, Client Secret, and Refresh Token.

## Isolation & Security

- All Google OAuth2, People API, and Calendar FreeBusy calls execute inside `aipbx-plugin-google-workspace.service` (`DynamicUser=yes`, `network: "outbound_public"`) over the `googleFetchContacts` and `googleCheckBusy` Unix-socket hooks.
- Only strict HTTPS URLs on `oauth2.googleapis.com/token`, `people.googleapis.com/v1/people/...`, and `www.googleapis.com/calendar/v3/freeBusy` are allowed (`CURLOPT_FOLLOWLOCATION => false`, no proxies, TLS verification enforced, 4 MB response cap).
- Service Account JWT assertions are signed with RS256 using PHP's built-in OpenSSL extension (zero third-party dependencies).

## Tests

```bash
php plugins/community/google-workspace/tests/google_workspace_test.php
```
