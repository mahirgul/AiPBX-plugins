# AiPBX Plugins Catalog

Catalog of plugins for [AiPBX](https://github.com/mahirgul/AiPBX) — the open-source, AI-powered enterprise IP PBX —
and the home of **community plugins**.

- **Bundled plugins ship with AiPBX itself** (the [`plugins/`](https://github.com/mahirgul/AiPBX/tree/main/plugins)
  folder of the main repository). They are released and tested together
  with the PBX, so they are not copied here. Report their bugs and send their fixes to the main repository.
- **Community plugins live here**, under [`plugins/community/<slug>/`](plugins/community/).

---

## 🏛️ Bundled plugins (in every AiPBX installation)

Enable them on **Integrations → Plugins** in the portal.

| Plugin | Slug | Category | Type | Description |
| :--- | :--- | :--- | :--- | :--- |
| **Call Analysis** | [`ai-call-analysis`](https://github.com/mahirgul/AiPBX/tree/main/plugins/ai-call-analysis) | `ai` | Official | Call recording transcription, AI summaries, and automatic quality review (Auto-QA). |
| **Knowledge Base** | [`ai-knowledge`](https://github.com/mahirgul/AiPBX/tree/main/plugins/ai-knowledge) | `ai` | Official | Upload TXT documents, index chunks via AI Gateway embeddings, and ground Assistant & Voice Apps answers with role-based access control. |
| **AI TTS Studio** | [`ai-tts`](https://github.com/mahirgul/AiPBX/tree/main/plugins/ai-tts) | `ai` | Official | Synthesize natural IVR and queue announcements from text using Cloud TTS or lightweight local TTS engines and save directly to Asterisk sounds. |
| **Voicemail AI** | [`ai-voicemail`](https://github.com/mahirgul/AiPBX/tree/main/plugins/ai-voicemail) | `ai` | Official | Automatic speech-to-text transcription and one-sentence summaries for voicemail messages. |
| **Cloud AI** | [`aicloud`](https://github.com/mahirgul/AiPBX/tree/main/plugins/aicloud) | `ai` | Official | Cloud AI provider accounts, models, usage limits, and cloud inference testing. |
| **Local AI** | [`ailocal`](https://github.com/mahirgul/AiPBX/tree/main/plugins/ailocal) | `ai` | Official | On-premise TTS voices (EMA Lightning, TinyVoca, Piper, Kokoro), TinyASR 75-language local speech-to-text, and call detectors (Silero VAD, Smart Turn) that run on this server. |
| **Google Sign-In** | [`google-auth`](https://github.com/mahirgul/AiPBX/tree/main/plugins/google-auth) | `integration` | Official | Allow portal and mobile users to sign in with their corporate Google Workspace or Gmail accounts via OAuth 2.0. |
| **Microsoft Sign-In** | [`microsoft-auth`](https://github.com/mahirgul/AiPBX/tree/main/plugins/microsoft-auth) | `integration` | Official | Allow portal users to sign in with their Microsoft 365, Entra ID (Azure AD), or personal Microsoft accounts via OAuth 2.0. |
| **Microsoft Teams** | [`ms-teams`](https://github.com/mahirgul/AiPBX/tree/main/plugins/ms-teams) | `integration` | Official | Connect AiPBX as a Session Border Controller (SBC) for Microsoft Teams Direct Routing and send real-time call/fax/voicemail Adaptive Cards to Teams channels. |
| **OIDC SSO** | [`oidc-auth`](https://github.com/mahirgul/AiPBX/tree/main/plugins/oidc-auth) | `integration` | Official | Enterprise Single Sign-On (SSO) via OpenID Connect (OIDC) with auto-provisioning for Keycloak, Microsoft Entra ID, Authentik, Okta, and Google Workspace. |
| **PBX MCP Server** | [`pbx-mcp`](https://github.com/mahirgul/AiPBX/tree/main/plugins/pbx-mcp) | `integration` | Official | Allows authorized MCP clients to query the PBX and request permitted changes. |
| **SAML 2.0 SSO** | [`saml-auth`](https://github.com/mahirgul/AiPBX/tree/main/plugins/saml-auth) | `integration` | Official | Enterprise Single Sign-On (SSO) via SAML 2.0 with JIT auto-provisioning for Microsoft Entra ID (Azure AD), Okta, Keycloak, Authentik, and ADFS. |
| **Web Widgets** | [`web-widgets`](https://github.com/mahirgul/AiPBX/tree/main/plugins/web-widgets) | `integration` | Official | Embed click-to-call WebRTC audio buttons and callback forms on any website or WordPress site with origin allowlists and daily rate limits. |

## 🌐 Community plugins (this repository)

| Plugin | Slug | Category | Author | Description |
| :--- | :--- | :--- | :--- | :--- |
| **Auto Dialer & AMD Campaigns** | [`auto-dialer`](plugins/community/auto-dialer/) | `integration` | AiPBX Official Team | Outbound campaigns, AMD and queue pacing. AiPBX 1.82.29+. |
| **Caller Name (CNAM)** | [`cnam`](plugins/community/cnam/) | `integration` | AiPBX Official Team | Inbound caller-name lookup with local contacts, provider lookup and caching. AiPBX 1.72.12+. |
| **ClientFence SIP Orders** | [`clientfence-orders`](plugins/community/clientfence-orders/) | `integration` | AiPBX Official Team | Settings for the ClientFence SIP order adapter. AiPBX 1.82.12+. |
| **HubSpot Call Log** | [`hubspot`](plugins/community/hubspot/) | `integration` | AiPBX Official Team | Pilot for logging completed external calls on matching HubSpot contacts. AiPBX 1.82.12+. |
| **Zendesk Missed Calls** | [`zendesk`](plugins/community/zendesk/) | `integration` | AiPBX Official Team | Pilot for opening callback tickets on missed inbound calls from matching Zendesk users. AiPBX 1.82.12+. |
| **Zammad CTI** | [`zammad`](plugins/community/zammad/) | `integration` | soymgomez | Inbound and outbound calls in the Zammad caller log (Generic CTI): caller notification, and the caller's profile or a new ticket for the agent who answers. AiPBX 1.85.0+. |
| **LDAP / Active Directory contacts** | [`ldap-sync`](plugins/community/ldap-sync/) | `integration` | AiPBX Official Team | People of your company directory in the PBX phonebook, for desk phones. AiPBX 1.82.39+. |
| **Outlook / Microsoft 365 contacts** | [`outlook-sync`](plugins/community/outlook-sync/) | `integration` | AiPBX Official Team | Synchronizes Microsoft 365 / Outlook mailbox contacts into the AiPBX phonebook via isolated Microsoft Graph OAuth2 sync. AiPBX 1.82.39+. |
| **CardDAV contacts** | [`carddav-sync`](plugins/community/carddav-sync/) | `integration` | AiPBX Official Team | Synchronizes contacts from any CardDAV server (Nextcloud, Baikal, Radicale, Synology, SOGo, DavMail, iCloud) into the AiPBX shared phonebook. AiPBX 1.82.39+. |
| **Exchange On-Premises (EWS) contacts** | [`exchange-ews-sync`](plugins/community/exchange-ews-sync/) | `integration` | AiPBX Official Team | Synchronizes Exchange On-Premises Contacts into the AiPBX shared phonebook via isolated EWS SOAP sync. AiPBX 1.82.39+. |
| **Google Workspace** | [`google-workspace`](plugins/community/google-workspace/) | `integration` | AiPBX Official Team | Synchronizes Google Workspace Directory & Contacts into the AiPBX shared phonebook and automatically toggles Do Not Disturb during busy Google Calendar meetings via isolated OAuth2/JWT sync. AiPBX 1.85.0+. |
| **SIP Provider Templates** | [`provider-templates`](plugins/community/provider-templates/) | `integration` | AiPBX Official Team | Create a SIP trunk from a provider template. Adding a provider takes one small file, no code. |
| **Unify SIP Provisioning** | [`unify-provisioning`](plugins/community/unify-provisioning/) | `integration` | AiPBX Official Team | WPI provisioning pilot for OpenStage and OpenScape Desk Phone IP SIP phones on a trusted LAN. AiPBX 1.82.12+. |
| **VoIP Billing** | [`voip-billing`](plugins/community/voip-billing/) | `integration` | AiPBX Official Team | Draft invoices from answered outbound calls through a billing provider (ClientFence first): customer mapping, prefix tariffs, CDR preview and sending. AiPBX 1.71+. |
| **SMS / MMS** | [`sms`](plugins/community/sms/) | `integration` | AiPBX Official Team | Text messages on your numbers through Twilio, Vonage, Plivo, Telnyx, Bandwidth, Sinch, VoIP.ms, BulkVS or Openapi.com; the users a number is given to answer them. AiPBX 1.87.0+. |
| **Telegram Inbox** | [`telegram`](plugins/community/telegram/) | `integration` | AiPBX Official Team | Shared inbox for private Telegram support-bot conversations with agent queues, claim/transfer/resolve and attachments. AiPBX 1.87.0+. |
| **WhatsApp Business** | [`whatsapp`](plugins/community/whatsapp/) | `integration` | AiPBX Official Team | Shared Meta WhatsApp Cloud API inbox with agent queues, claim/transfer/resolve, attachments and approved templates. AiPBX 1.87.0+. |
| **Facebook Messenger** | [`messenger`](plugins/community/messenger/) | `integration` | AiPBX Official Team | Shared Meta Facebook Messenger Page inbox with agent queues, claim/transfer/resolve, attachments, receipts and 24-hour window tracking. AiPBX 1.87.0+. |
| **WSS Voice Bridge** | [`wss-voice-bridge`](plugins/community/wss-voice-bridge/) | `integration` | AiPBX Official Team | Universal thin-client WebSocket-over-TLS (`wss://` on port 443) to local Asterisk SIP/RTP voice gateway for ESP32, Raspberry Pi, IoT intercoms, PA speakers, and custom bots (`public_ws: true`, `network: loopback`). AiPBX 1.85.0+. |
| **Operator Panel** | [`operator-panel`](plugins/community/operator-panel/) | `integration` | soymgomez | Operator overview in the tradition of FOP2: every extension as a live tile, with queues, parked calls, conferences and trunks. Hang up, transfer (also by drag and drop) and listen, whisper or barge in. Under Call Center. AiPBX 1.87.0+. |
| **AI VoIP Engineer** | [`ai-engineer`](plugins/community/ai-engineer/) | `ai` | shido6 | Two AI engineers (Aster on duty, Sage on relief) watch PBX health checks, record deduplicated notices, confer via council review, and assist administrators on `/apps/ai-engineer`. AiPBX 1.84.0+. |
| **AI API (aiapi.network)** | [`aiapi-network`](plugins/community/aiapi-network/) | `ai` | AI API | Zero-code Cloud AI language model provider plugin for AI API (`api.aiapi.network`) with model discovery and prepaid USD balance test. AiPBX 1.87.0+. |
| **Cohere** | [`cohere`](plugins/community/cohere/) | `ai` | AiPBX Official Team | Zero-code Cloud AI language model provider plugin for Cohere (`api.cohere.com`). AiPBX 1.87.0+. |
| **MartLLM** | [`martllm`](plugins/community/martllm/) | `ai` | AL Global | Zero-code Cloud AI language model provider plugin for MartLLM (`api.martllm.com`) with public model discovery and prepaid USD balance test. AiPBX 1.87.0+. |
| **Mistral AI** | [`mistral`](plugins/community/mistral/) | `ai` | AiPBX Official Team | Zero-code Cloud AI language model provider plugin for Mistral AI (`api.mistral.ai`). AiPBX 1.87.0+. |
| **NVIDIA NIM** | [`nvidia`](plugins/community/nvidia/) | `ai` | AiPBX Official Team | Zero-code Cloud AI language model provider plugin for NVIDIA NIM (`build.nvidia.com`). AiPBX 1.87.0+. |
| **OpenRouter** | [`openrouter`](plugins/community/openrouter/) | `ai` | AiPBX Official Team | Zero-code Cloud AI language model provider plugin for OpenRouter (`openrouter.ai`) with public model discovery and key limit test. AiPBX 1.87.0+. |
| **TrustedRouter** | [`trustedrouter`](plugins/community/trustedrouter/) | `ai` | Joseph Perla | Zero-code Cloud AI language model provider plugin for TrustedRouter (`api.trustedrouter.com`) with public model discovery and key limit test. AiPBX 1.87.0+. |
| **Helpdesk Bridge** | [`helpdesk-bridge`](plugins/community/helpdesk-bridge/) | `integration` | hackywacky2 | Users open and follow tickets from the PBX (Apps → Helpdesk) on GLPI, Zammad, osTicket or Redmine, on an in-house helpdesk described with HTTP templates, or by e-mail to a helpdesk mailbox; a pre-filled link lets chat and call actions open one ticket per reference. AiPBX 1.87.0+. |
| **Call Mail Notification** | [`call-mail-notification`](plugins/community/call-mail-notification/) | `integration` | phb911 | Real-time ticker-tape email notifications at call start and end with talk duration, pre-answer wait time, direction/missed filters, and delivery log via isolated local Postfix SMTP. AiPBX 1.82.0+. |
| **Visual IVR Designer** | [`visual-ivr`](plugins/community/visual-ivr/) | `integration` | AiPBX Official Team | Drag-and-drop Visual IVR designer with 20 node types, HTTP API & DB lookups with SecretBox-encrypted secrets, Turkish/English speech filters, live step-by-step call simulation, draft/published versioning with rollback, optional internal dial numbers, and native Asterisk dialplan compilation. Under PBX. AiPBX 1.87.0+. |

**Packaged CRM n8n workflows:** Ready-to-import workflows for **Zoho CRM**, **Pipedrive**, **Bitrix24**, and **Salesforce** with `X-AiPBX-Signature-256` HMAC verification, click-to-call (`/api/v1/calls/originate`), and contact sync (`/api/v1/contacts`) live under [`templates/crm/`](templates/crm/).

**Installing:** on AiPBX 1.72+, tick **Show community plugins from the catalog** on **Integrations → Plugins**
and install or update them there; the CI of this repository publishes them on the release
[`catalog`](https://github.com/mahirgul/aipbx-plugins/releases/tag/catalog). Older versions: upload the
plugin's folder as a `.zip`.

**Signed catalog:** CI signs `catalog.json` with an Ed25519 key that is in no repository (the
Actions secret `CATALOG_SIGNING_KEY`) and publishes the signature as `catalog.json.sig`. AiPBX 1.74+
uses no catalog without a valid signature, and none older than the one it already has.
AiPBX 1.82.12+ reads `catalog.signed.json`, where the signature and catalog bytes are
published in one asset. The catalog points to immutable ZIP names that include the full SHA-256.
CI uploads those ZIPs before updating the signed catalog and retains earlier ZIPs for cached clients. The public key
is `zHUKaO/y9dxwJhPqfYOXA+S0Apw4Fu4oUPN5Jpyd6Bc=`. To check by hand:

```bash
php -r '$d = "https://github.com/mahirgul/aipbx-plugins/releases/download/catalog/";
var_dump(sodium_crypto_sign_verify_detached(base64_decode(trim(file_get_contents($d . "catalog.json.sig"))),
    file_get_contents($d . "catalog.json"), base64_decode("zHUKaO/y9dxwJhPqfYOXA+S0Apw4Fu4oUPN5Jpyd6Bc=")));'
```

The signature says the list came from this repository's maintainer. It is not a review of what a
plugin does.

**Starting a plugin?** [`examples/sample-plugin`](examples/sample-plugin/) uses every hook in a few lines and
does not touch calls: copy it, change the slug and delete what you do not need.

---

## 🚀 Installing a community plugin

1. Download the plugin folder as a `.zip` (with `plugin.json` at the root of the archive).
2. In the AiPBX portal open **Integrations → Plugins → Upload Custom Plugin (`.zip`)**, upload it and click **Enable**.
   Uploading needs AiPBX **1.50.3** or newer; older versions fail with *"Failed to move extracted plugin"*.

Uploaded plugins are stored in `/var/lib/aipbx/plugins/` and survive core updates. Respect the `requires_aipbx` in each plugin manifest; the upload feature's minimum version
is not the minimum supported core version of every plugin.
**Keep plugin installations out of `/opt/aipbx`:** it is the managed PBX checkout. Use the catalog or
ZIP installer so plugin code stays in `/var/lib/aipbx/plugins` and core updates can manage their own files.

AiPBX shows a plugin as **Official** only when it ships with AiPBX; every uploaded plugin is shown as
**Community**, whatever its `plugin.json` says.

---

## 🛠️ Writing a plugin

The plugin format (`plugin.json`, hooks, `plg_*` database tables, settings, public endpoints, permissions) is
documented in the main repository: **[docs/plugin-development.md](https://github.com/mahirgul/AiPBX/blob/main/docs/plugin-development.md)**.

Before submitting a new plugin or update, follow the **[development requirements and release checklist](https://github.com/mahirgul/AiPBX/blob/main/docs/plugin-development.md#6-development-requirements-and-release-checklist)**.
Include the applicable test evidence in the plugin README or pull request, and distinguish mocked tests
from provider sandbox/live tests.

Start from **[examples/sample-plugin](examples/sample-plugin/)**: a plugin that uses every hook in a few lines
and does not touch calls. Copy it, change the slug and delete what you do not need.

---

## 🤝 Contributing a community plugin

Ask questions or share plugin ideas on [r/AiPBX](https://www.reddit.com/r/AiPBX/).

- Add it as `plugins/community/<slug>/` (the folder name is the slug: lowercase letters, digits and `-`).
- **One plugin per pull request**, and one topic per pull request: a new plugin, or one fix/feature of an
  existing one. Unrelated changes in the same PR will be asked to be split.
- Include a `README.md` in the plugin folder: what it does, its settings, and how you tested it on AiPBX.
- No secrets, API keys or personal data in the code. Do not commit build output (`__pycache__/`, `*.pyc`,
  `node_modules/`, `vendor/`).
- Changes to the bundled plugins above go to the [main repository](https://github.com/mahirgul/AiPBX).

Contributors are listed in [CONTRIBUTORS.md](CONTRIBUTORS.md).

---

## 📄 License

MIT License. See [LICENSE](LICENSE) for details.

---

## ☁️ Cloud Infrastructure Partner

[![UpCloud](https://img.shields.io/badge/UpCloud-$250_Free_Credit-7b1fa2?style=flat&logo=cloud&logoColor=white)](https://signup.upcloud.com/?promo=affiliate-aipbx250&amp;utm_source=aipbx&amp;utm_medium=affiliate&amp;utm_campaign=affiliate-aipbx250)

Deploy and test your AiPBX plugins on high-performance [UpCloud](https://signup.upcloud.com/?promo=affiliate-aipbx250&amp;utm_source=aipbx&amp;utm_medium=affiliate&amp;utm_campaign=affiliate-aipbx250) cloud instances with MaxIOPS storage. Get **$250 in free cloud credits** with promo code `affiliate-aipbx250`.


Delivery state names shared by CRM and inbox integrations:
queued work awaits dispatch, sent means the upstream service accepted the request,
failed indicates a definite rejection, unconfirmed means a write may already have
been accepted, and review requires an operator to verify the remote record.
An unconfirmed write must retain its original request identity. Retrying or
reconciling that identity must not blindly create a second remote record.
