# Outlook / Microsoft 365 contacts

Synchronizes contacts from a Microsoft 365 / Outlook mailbox into the AiPBX shared
phonebook (`phonebook_contacts`, source `outlook-sync`) so desk phones and caller ID
matching find them automatically. Nothing is written back to Microsoft 365.

Requires AiPBX 1.82.39 or newer.

## Microsoft Entra ID app setup

1. In the Microsoft Entra admin center, register an application and create a **Client secret**.
2. Grant the Microsoft Graph **Application** permission `Contacts.Read` and grant admin consent.
   *(Recommended: scope access to the target mailbox using an Exchange Online ApplicationAccessPolicy.)*
3. In **Integrations → Plugins → Outlook / Microsoft 365 contacts**, enter:
   - **Entra ID Tenant ID or domain**
   - **Application (client) ID**
   - **Client secret** (stored encrypted in the core secret store)
   - **Target mailbox** (UPN or Object ID)
4. Click **Test the connection**, **Preview changes**, or **Sync now**.

## Isolation & Security

- OAuth2 `client_credentials` token exchange and paginated Microsoft Graph reads execute inside `aipbx-plugin-outlook-sync.service` (`DynamicUser=yes`, `network: "outbound_public"`) over the `graphFetch` Unix-socket hook.
- Only strict HTTPS URLs on `login.microsoftonline.com` and `graph.microsoft.com/v1.0/users/<upn>/contacts` are accepted (`CURLOPT_FOLLOWLOCATION => false`, no proxies).
- Bulk deletions (>= 50 contacts, >= 20% of synced contacts, or source changes) require explicit administrator preview approval before modifying `phonebook_contacts`.

## Tests

```bash
php plugins/community/outlook-sync/tests/outlook_sync_test.php
```
