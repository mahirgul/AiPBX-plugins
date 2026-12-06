# Telegram Inbox

A standalone AiPBX Community plugin for one Telegram support bot. Agents share a
queue, claim a conversation, transfer it with an internal note, release it or
resolve it. A new customer message reopens a resolved conversation. Every
assignment change appears in the timeline.

AiPBX provides this integration independently. The [Telegram logo](https://telegram.org/tour/screenshots)
identifies the connected messaging service.

## Setup

1. Create a Telegram bot through [BotFather](https://core.telegram.org/bots/tutorial#obtain-your-bot-token).
2. In **Plugins → Telegram Inbox → Connection**, save the BotFather token and a randomly
   generated webhook secret. Use 16–256 letters, digits, underscores or hyphens.
   The core plugin secret store encrypts both values.
3. Open **Agents** and select the people who will answer chats, including any
   administrators who need inbox access. Use the search field or **Show selected only**
   to review the list, then select **Save agents**.
4. Return to **Connection** and use **Test bot token** to confirm the bot identity and **Register webhook** to
   point Telegram at the public HTTPS portal with a valid certificate.
5. Send customers the bot's `https://t.me/<bot_username>` link. Ask them to start
   the bot or send a private message, then open **Apps → Telegram**.

The plugin processes private user messages for the registered bot. Installing
this on another PBX with the same bot and registering a webhook replaces that
bot's previous Telegram webhook. Changing the saved token or secret requires
registration again. Each bot's conversation history is kept separately.

## Message flow

![Telegram message flow from a private chat through the verified webhook and AiPBX queue to the agent reply](docs/img/telegram-inbox.svg)

[Editable Mermaid diagram](docs/diagrams/telegram-inbox.mmd)

## Working in the inbox

- **Queue** shows unassigned conversations, **Mine** shows your assignments, and
  **All** includes resolved conversations. Only the current owner can reply,
  transfer or resolve.
- Send text up to 4,096 characters or a supported attachment up to 10 MB, subject
  to PHP upload settings. Captions allow up to 1,024 characters. Supported files
  include JPEG, PNG, WebP, PDF, Ogg audio, MP3, MP4 and M4A. Images, audio and
  video play inline in the timeline; other files show a name and size card. Media
  loads when the message scrolls into view and can be saved from the same row.
  Attachments are shared as documents when sent, and are served only through the
  authenticated inbox. Validated attachments are stored in the plugin database.
- Telegram acceptance is shown as **Sent to Telegram**. The plugin does not
  present a customer read or delivery receipt.
- Optional email alerts notify eligible agents about queue arrivals and handoffs
  at most once per agent and conversation every 10 minutes. The email contains a
  portal link and excludes the customer name and message.

## Implementation plan

1. Register the Bot API webhook with its secret header. Persist and deduplicate
   private messages in plugin-owned tables.
2. Use transactional assignment and three-second delta polling through the core's
   authenticated, CSRF-protected `/apps/telegram` action. Keep the bot integration
   in this plugin and exclude provider credentials from agent responses.
3. Add bounded attachment transfers, email alerts and package validation. Test
   assignment races, retry behavior, bot isolation and attachment access before
   catalog signing. A live BotFather account is needed for the provider pilot.

The endpoint is `/api/plugins/telegram/webhook`. See the [Telegram Bot API](https://core.telegram.org/bots/api)
for provider behavior and webhook settings.

## Tests

Use an empty disposable MySQL or MariaDB database. The shared Community catalog
workflow runs the test and packages the plugin for Ed25519 catalog signing.

```bash
TG_TEST_DSN='mysql:host=127.0.0.1;dbname=telegram_test;charset=utf8mb4' \
TG_TEST_USER=test TG_TEST_PASSWORD=test php plugins/community/telegram/tests/database.php
```
