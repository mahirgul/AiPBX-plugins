# AiPBX community plugins roadmap

Maintain the community catalog, its signed packages and plugin compatibility
metadata. Validate catalog changes against affected plugins. Review new plugins
through the [catalog contribution workflow](README.md#-contributing-a-community-plugin).

## Code maintenance

- Audit Community plugin screens against the host UI Kit, including HTML built in
  JavaScript. Check the lowest supported host version and current stable when changing
  shared UI dependencies.
- WhatsApp and Telegram share the request transport, polling lifecycle and
  timeline ordering. Their settings, message rendering and delivery states follow
  each provider's API. Review further candidates using the
  [shared review process](https://github.com/mahirgul/AiPBX/blob/main/docs/code-simplification.md).

## Integration backlog

- **Customer messaging.** The [WhatsApp Business](plugins/community/whatsapp/README.md) pilot is
  available as a Community plugin. [Telegram Inbox](plugins/community/telegram/README.md)
  adds the same queue and assignment workflow for private support-bot chats.
  Evaluate Facebook Messenger next and reuse the shared inbox
  behavior from the [SMS/MMS plugin](plugins/community/sms/README.md) where applicable, including
  number or account assignment, agent replies and delivery status.
- **CRM and helpdesk.** Verify the [HubSpot](plugins/community/hubspot/) call log and
  [Zendesk](plugins/community/zendesk/) callback ticket pilots with provider test accounts.
  Evaluate click-to-call, caller cards and links to recordings and AI summaries as follow-up work.
  - Package and validate the existing workflow approach for Zoho CRM, Pipedrive and Bitrix24,
    and add a tested Salesforce workflow. See the [AiPBX CRM integration guide](https://github.com/mahirgul/AiPBX/blob/main/docs/crm-integrations.md).
  - Evaluate dedicated connectors or maintained templates for Microsoft Dynamics 365, Bullhorn,
    HaloCRM, Maximizer, Teamleader, Zoho Bigin, ConnectWise, Street, SugarCRM and HaloPSA.
    For helpdesks, include linking a call to a ticket in the scope.
- **Outlook.** Pilot Microsoft Graph contact import for a shared Microsoft 365 mailbox, then
  evaluate an Outlook add-in for click-to-call, caller cards and call history. Meeting invitations
  already include a standard calendar attachment.

Open proposals belong in [Ideas](IDEAS.md).
