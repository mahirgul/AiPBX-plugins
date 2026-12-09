# Facebook Messenger

A Community plugin for AiPBX 1.82.39 or later. Give each Meta Facebook Page its own
team inbox. Agents can claim a conversation, hand it off with a private note, release
it to the queue, or resolve it. A new customer message reopens a resolved conversation.
Only agents assigned to a Page can see its conversations or download its attachments.

## Settings

Open **Connection** to enter Meta credentials (`app_secret`, `verify_token`,
`page_access_token`) and copy the webhook URL (`https://pbx.example.com/api/plugins/messenger/webhook`).
Open **Pages & agents** to add or edit a Facebook Page and assign its team.

| Setting | Purpose |
| --- | --- |
| **Meta app secret** | Verifies `X-Hub-Signature-256` on every webhook delivery inside the isolated runner. |
| **Webhook verify token** | Answers Meta's `GET` subscription challenge inside the isolated runner. |
| **Page access token** | Sends replies, fetches customer profiles, and tests Page connectivity via `graph.facebook.com`. |
| **Graph API version** | Pinned Graph version; defaults to `v26.0`. |
| **Release inactive conversations** | Returns an idle assigned conversation to the queue after the given hours; `0` disables it. |
| **Email agents** | Sends the worker notification for queue items and transfers; at most once per conversation every 10 minutes. |

## Isolation & Security

- Outbound Graph API & Meta CDN downloads run inside `aipbx-plugin-messenger.service` (`DynamicUser=yes`, `network: "outbound_public"`) over the `httpRequest` Unix-socket hook.
- Inbound webhook signature verification (`X-Hub-Signature-256`), `GET` challenge checks, `<= 2 MiB` bounds, and JSON decoding (`depth <= 64`) execute inside the isolated runner via the `parseWebhook` Unix-socket hook before MariaDB persistence.

## Tests

```bash
php plugins/community/messenger/tests/webhook_test.php
MSG_TEST_DSN='mysql:host=127.0.0.1;dbname=messenger_test;charset=utf8mb4' \
MSG_TEST_USER=test MSG_TEST_PASSWORD=test php plugins/community/messenger/tests/database.php
```
