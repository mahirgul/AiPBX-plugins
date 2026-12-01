# AiPBX community plugins roadmap

Maintain the community catalog, its signed packages and plugin compatibility
metadata. Validate catalog changes against affected plugins. Review new plugins
through the [catalog contribution workflow](README.md#-contributing-a-community-plugin).

## Integration backlog

- **Customer messaging.** Pilot WhatsApp Business first, then Facebook Messenger. Reuse shared
  inbox behavior from the [SMS/MMS plugin](plugins/community/sms/README.md) where applicable, including
  number or account assignment, agent replies and delivery status.
- **CRM and helpdesk.** Start with ready-to-install HubSpot and Zendesk integrations. Reuse
  AiPBX Connections, signed call events and the contacts API for caller matching, click-to-call,
  call activity and, where supported, links to recordings and AI summaries.
  - Package and validate the existing workflow approach for Zoho CRM, Pipedrive and Bitrix24,
    and add a tested Salesforce workflow. See the [AiPBX CRM integration guide](https://github.com/mahirgul/AiPBX/blob/main/docs/crm-integrations.md).
  - Evaluate dedicated connectors or maintained templates for Microsoft Dynamics 365, Bullhorn,
    HaloCRM, Maximizer, Teamleader, Zoho Bigin, ConnectWise, Street, SugarCRM and HaloPSA.
    For helpdesks, include linking a call to a ticket in the scope.
- **Outlook.** Pilot Microsoft Graph contact import for a shared Microsoft 365 mailbox, then
  evaluate an Outlook add-in for click-to-call, caller cards and call history. Meeting invitations
  already include a standard calendar attachment.

Open proposals belong in [Ideas](IDEAS.md).
