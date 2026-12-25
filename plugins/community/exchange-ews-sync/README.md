# Exchange On-Premises (EWS) Contacts Sync (`exchange-ews-sync`)

Synchronizes contacts from an on-premises Microsoft Exchange Server (2010, 2013, 2016, 2019, SE) via Exchange Web Services (`EWS` SOAP `FindItem` + `GetItem` with NTLM/Basic authentication) into the AiPBX shared phonebook (`phonebook_contacts`, source `exchange-ews-sync`).

Once synced:
- Incoming calls show the caller's name automatically via Asterisk reverse number lookup (`[sub-phonebook-name]`).
- CDR reports and call history can be searched by caller name.
- Desk IP phones can search all synced contacts through the built-in AiPBX LDAP phonebook server.

For Microsoft 365 / Exchange Online, use the `outlook-sync` plugin (Microsoft Graph OAuth2) instead.

## Configuration

1. Install and enable **Exchange On-Premises (EWS) contacts** under **Plugins**.
2. Enter your Exchange EWS URL (e.g. `https://mail.example.local/EWS/Exchange.asmx`).
3. Enter a read-only service account (`DOMAIN\pbxsync` or `pbxsync@example.local`) and password.
4. Select **NTLM** (recommended for on-premises Exchange) or **Basic**.
5. Optionally enter a **Shared / target mailbox SMTP address** if the service account accesses another user's or shared mailbox Contacts folder. Leave **Mailbox access** on **Auto** (tries delegate folder access first and automatically falls back to EWS `ApplicationImpersonation`), or pick **Delegate / Shared mailbox** / **EWS Impersonation** explicitly.
6. Click **Test the connection**, **Preview changes**, and **Sync now**.

## Security

- Zero third-party Composer dependencies; uses PHP `curl` + `DOMDocument` (`LIBXML_NONET`, external entities disabled).
- Runs outbound EWS SOAP calls inside an isolated systemd plugin service (`service/runner.php`).
- Requires HTTPS (`https://`) and refuses embedded credentials in URLs.
- Mass deletions or mailbox/server changes require explicit preview approval before modifying `phonebook_contacts`.
