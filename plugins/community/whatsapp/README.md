# WhatsApp Business

A Community plugin for AiPBX 1.71 or later. Give each Meta WhatsApp number its own team
inbox. Agents can claim a conversation, hand it off with a private note, release it
to the queue, or resolve it. A new customer message reopens a resolved conversation.
Only agents assigned to the number can see its conversations or download its
attachments. Administrators assign themselves to a number to use its inbox.

## Settings

Open **Connection** to enter Meta credentials and copy the webhook URL. Open
**Inboxes & agents** to add or edit a number and assign its team. Search by
agent name or switch to **Show selected only** to review the current team.
Select **Save inbox** to store your changes.

| Setting | Purpose |
| --- | --- |
| **Meta app secret** | Verifies `X-Hub-Signature-256` on every webhook delivery. |
| **Webhook verify token** | Answers Meta's `GET` subscription challenge. |
| **System user access token** | Sends messages, reads media and imports approved templates. |
| **Graph API version** | Pinned Graph version; defaults to v26.0. |
| **Release inactive conversations** | Returns an idle assigned conversation to the queue after the given hours; `0` disables it. |
| **Email agents** | Sends the worker notification for queue items and transfers; at most once per conversation every 10 minutes. |
| **Phonebook match** | Looks up the customer number in the shared AiPBX phonebook and links recent calls when the agent may see call reports. |

## Connect a Meta number

1. Set up a Meta Developer app with WhatsApp and add a WhatsApp Business Account and
   phone number. Save the **phone number ID** and **WhatsApp Business Account ID**.
2. In Meta Business Settings, grant a system user access to the WhatsApp assets.
   Generate a system user access token with `whatsapp_business_messaging` and
   `whatsapp_business_management`. Copy the app secret from the app settings.
3. In **Plugins → WhatsApp Business**, enter the access token, app secret and a
   random webhook verify token. These settings are kept in the core plugin secret
   store. The default Graph API version is **v26.0**.
4. Under **Inboxes & agents**, save the number with its agents and select
   **Test Meta token**.
5. In the WhatsApp configuration in Meta, enter the callback URL shown by AiPBX,
   typically `https://pbx.example.com/api/plugins/whatsapp/webhook`. Use the same
   verify token, subscribe the app to the account, and subscribe to the
   `messages` webhook field. The endpoint must be publicly reachable over HTTPS
   with a valid certificate.
6. Send a message from a customer phone and verify it appears in the queue. Use
   **Refresh approved templates** after changing templates in WhatsApp Manager.

See [Meta Cloud API documentation](https://developers.facebook.com/docs/whatsapp/cloud-api/)
and [Graph API version lifetimes](https://developers.facebook.com/docs/graph-api/changelog/versions/).

## Message flow

![WhatsApp message flow from the Meta webhook to the number inbox, followed by the agent reply and Meta's reply window](docs/img/whatsapp-inbox.svg)

[Editable Mermaid diagram](docs/diagrams/whatsapp-inbox.mmd)

## Use the inbox

- Open **Apps → WhatsApp**. **Queue** shows unassigned threads, **Mine** shows your
  assignments, and **All** includes open and resolved conversations for your numbers.
- Claim an unassigned thread before replying. Text and attachments are available for
  24 hours after the last customer message. After that, use an approved template.
  For a new outbound conversation, confirm that the customer opted in.
- Supported template layouts have positional text parameters in the header or body,
  with optional static buttons. Templates with media headers, named parameters or
  dynamic buttons are outside the current composer.
- Attachments can be downloaded only from the signed-in inbox. A validated attachment
  is cached in the plugin database after the first download and is included in
  database backups. Supported formats include JPEG, PNG, PDF, Ogg, MP3, MP4/M4A
  and received WebP stickers. Limits are 5 MB for images and 10 MB for other files,
  subject to PHP upload settings and Meta's limits.
- If enabled, a worker emails an agent about queue items or transfers at most once
  per conversation every 10 minutes. Email includes a portal link and the inbox
  name. It excludes the message and customer number.
- Optional caller matching uses the shared AiPBX phonebook, including contacts
  synchronized into it from external systems. The call report link respects
  AiPBX's own access control. The plugin does not fetch contacts directly from
  Odoo, ERPNext or HubSpot.
- The inbox polls for deltas every three seconds while visible. This plugin uses
  the core's authenticated `POST /apps/whatsapp` action hook with CSRF protection.
  The public route handles the Meta webhook and serves the static inbox script.

## Packaging and tests

The repository's Community catalog workflow validates the plugin, runs its MySQL
integration tests, generates the ZIP and signs the catalog with the repository's
Ed25519 key. For a local test, build a ZIP with
`php scripts/build-catalog.php /tmp/aipbx-catalog` from the plugin repository.

```bash
php plugins/community/whatsapp/tests/webhook_test.php
WA_TEST_DSN='mysql:host=127.0.0.1;dbname=whatsapp_test;charset=utf8mb4' \
WA_TEST_USER=test WA_TEST_PASSWORD=test php plugins/community/whatsapp/tests/database.php
```

The database test requires an empty disposable database. It covers webhook
deduplication and reopening, assignment conflicts, transfer access, send
idempotency, out-of-order receipts and the reply window.

### Test evidence

- `tests/webhook_test.php` passes on PHP 8.5: signature and challenge checks,
  media-host allowlist, MIME validation, template payloads and the Graph send
  request.
- `tests/database.php` passes against a real disposable MariaDB/MySQL schema:
  duplicate webhook retries store once, a closed conversation reopens, two
  concurrent claims produce one winner and one conflict, transfers outside the
  queue are refused, the 24-hour window rejects free-form text, receipts stay
  monotonic, duplicate send requests call Meta once, approved templates are
  cached and media downloads are validated and cached.
- The packaged plugin ran on an isolated AiPBX 1.82.12 LXD installation. The
  admin and agent pages rendered, the settings saved, a correctly signed
  webhook was accepted, and poll, claim and transfer completed over the
  authenticated agent action endpoint. An unsigned webhook was rejected with
  `403` and a duplicate message ID did not create a second row.
- The live Meta Cloud API was not contacted; no Meta credentials were used.
  Provider request/response tests use fixtures, so run **Test Meta token** and a
  real inbound message after connecting a number.

The attachment cache uses the plugin database instead of a filesystem directory,
so a normal AiPBX database backup also carries the downloaded files.
