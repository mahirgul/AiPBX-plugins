# AiPBX community plugins roadmap

Maintain the community catalog, its signed packages and plugin compatibility
metadata. Validate catalog changes against affected plugins. Review new plugins
through the [catalog contribution workflow](README.md#-contributing-a-community-plugin).

## Code maintenance

- Audit Community plugin screens against the host UI Kit, including HTML built in
  JavaScript. Check the lowest supported host version and current stable when changing
  shared UI dependencies.
- WhatsApp, Telegram, and Facebook Messenger share the request transport, polling
  lifecycle, timeline ordering (`plugins/shared/inbox_core.js`), lightbox styles
  (`plugins/shared/inbox-lightbox.css`), admin tab/copy/picker UI
  (`plugins/shared/inbox-admin.js`), and agent picker partial
  (`plugins/shared/agent-picker.php`). Their settings, message rendering, and delivery
  states follow each provider's API. Review further candidates using the
  [shared review process](https://github.com/mahirgul/AiPBX/blob/main/docs/code-simplification.md).

## Integration backlog

- **Customer messaging.** [WhatsApp Business](plugins/community/whatsapp/README.md),
  [Telegram Inbox](plugins/community/telegram/README.md), and
  [Facebook Messenger](plugins/community/messenger/README.md) share the agent queue,
  assignment/transfer/resolve workflow, isolated `parseWebhook` / `httpRequest`
  sidecar verification, and instant `PluginChat::notice()` (`chat.notice`) alerts with
  deep-linked mobile push notifications (shared with [SMS/MMS](plugins/community/sms/README.md)).
  Evaluate further channel parity with [SMS/MMS](plugins/community/sms/README.md) as needed.
- **CRM and helpdesk.** Verify the [HubSpot](plugins/community/hubspot/) call log and
  [Zendesk](plugins/community/zendesk/) callback ticket pilots with provider test accounts.
  Evaluate click-to-call, caller cards and links to recordings and AI summaries as follow-up work.
  - Packaged, schema-validated n8n workflows for **Zoho CRM**, **Pipedrive**, **Bitrix24**,
    and **Salesforce** are available under [`templates/crm/`](templates/crm/) (validated by
    `scripts/tests/crm-templates.php`). See the [AiPBX CRM integration guide](https://github.com/mahirgul/AiPBX/blob/main/docs/crm-integrations.md).
  - Evaluate dedicated connectors or maintained templates for Microsoft Dynamics 365, Bullhorn,
    HaloCRM, Maximizer, Teamleader, Zoho Bigin, ConnectWise, Street, SugarCRM and HaloPSA.
    For helpdesks, include linking a call to a ticket in the scope.
- **Outlook.** [Outlook / Microsoft 365 contacts](plugins/community/outlook-sync/README.md)
  provides isolated Microsoft Graph contact import for shared mailboxes with bulk-delete
  preview approval. Evaluate an Outlook add-in for click-to-call, caller cards, and call
  history next. Meeting invitations already include a standard calendar attachment.

Open proposals belong in [Ideas](IDEAS.md).
