# Packaged CRM Workflow Templates (n8n)

Ready-to-import [n8n](https://n8n.io) workflows connecting AiPBX to **Zoho CRM**,
**Pipedrive**, **Bitrix24**, and **Salesforce**.

Each workflow implements the standard AiPBX integration contract documented in
[`docs/crm-integrations.md`](https://github.com/mahirgul/AiPBX/blob/main/docs/crm-integrations.md)
and [`docs/rest-api-v1.md`](https://github.com/mahirgul/AiPBX/blob/main/docs/rest-api-v1.md):

1. **Signed call event ingestion:** Verifies `X-AiPBX-Signature-256` (`sha256=<hex>` HMAC-SHA256 over `${timestamp}.${rawBody}`) and `X-AiPBX-Timestamp` (within a 5-minute replay window), then logs `call.completed` and `call.ai_completed` keyed by `data.linkedid`.
2. **Click-to-call:** Exposes a webhook that triggers `POST /api/v1/calls/originate` with `from_extension`, `to_number`, and `client_request_id`.
3. **Contact sync:** Periodically upserts CRM contacts into the AiPBX address book (`POST /api/v1/contacts` with `external_id: "<crm>:<id>"`).

## Workflows

| CRM | File | Call object / API |
| --- | --- | --- |
| **Zoho CRM** | [`zoho-crm.n8n.json`](zoho-crm.n8n.json) | Zoho CRM v6 `Calls/upsert` keyed by `AiPBX_LinkedId` |
| **Pipedrive** | [`pipedrive.n8n.json`](pipedrive.n8n.json) | Pipedrive `Activity` (`type: "call"`) & AI summary `Note` |
| **Bitrix24** | [`bitrix24.n8n.json`](bitrix24.n8n.json) | `telephony.externalcall.register` / `.finish` & `crm.timeline.comment.add` |
| **Salesforce** | [`salesforce.n8n.json`](salesforce.n8n.json) | Salesforce `Task` (`TaskSubtype: "Call"`, `CallObject: linkedid`) |

## Setup

1. In AiPBX, open **Integration → Connections → New connection**, choose kind **Other**, and paste the production URL of the workflow's **AiPBX Call Events Webhook** node.
2. Save the generated `webhook_secret` and `api_token` in your n8n environment or credential store (never hardcode secrets inside workflow JSON):
   - `AIPBX_URL` — e.g. `https://pbx.example.com`
   - `AIPBX_WEBHOOK_SECRET` — `webhook_secret` from the AiPBX connection pack
   - `AIPBX_API_TOKEN` — `api_token` from the AiPBX connection pack
   - CRM-specific credential (`zohoOAuth2Api`, `pipedriveApi`, `BITRIX24_WEBHOOK_URL`, or `salesforceOAuth2Api` + `SALESFORCE_INSTANCE_URL`)
3. Import the desired `.n8n.json` file in n8n (**Workflows → Import from File**), bind your CRM credentials, and activate the workflow.

## Validation

```bash
php scripts/tests/crm-templates.php
```
