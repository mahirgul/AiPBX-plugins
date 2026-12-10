# Packaged CRM Workflow Templates (n8n)

Ready-to-import [n8n](https://n8n.io) workflows connecting AiPBX to **Zoho CRM**,
**Pipedrive**, **Bitrix24**, and **Salesforce**.

Each workflow implements the standard AiPBX integration contract documented in
[`docs/crm-integrations.md`](https://github.com/mahirgul/AiPBX/blob/main/docs/crm-integrations.md)
and [`docs/rest-api-v1.md`](https://github.com/mahirgul/AiPBX/blob/main/docs/rest-api-v1.md):

1. **Signed call event ingestion:** Verifies `X-AiPBX-Signature-256` (`sha256=<hex>` HMAC-SHA256 over `${timestamp}.${rawBody}`, reading raw bytes from binary webhook data when present) and `X-AiPBX-Timestamp` (within a 5-minute replay window), deduplicates `X-AiPBX-Delivery` in bounded workflow static data, responds with HTTP `401`/`200` via `Respond to Webhook`, and logs `call.completed` and `call.ai_completed` keyed by `data.linkedid`.
2. **Authenticated click-to-call:** Exposes a webhook protected by `X-Click2Call-Secret` (`CLICK2CALL_SECRET`, verified via `crypto.timingSafeEqual`) with strict validation on `from_extension` (`/^[0-9]{2,8}$/`) and `to_number` (`/^\+?[0-9]{2,20}$/`), returning HTTP `401`/`400`/`200` via `Respond to Webhook` and triggering `POST /api/v1/calls/originate` with `from_extension`, `to_number`, and `client_request_id`.
3. **Contact sync:** Periodically upserts CRM contacts into the AiPBX address book (`POST /api/v1/contacts` with `external_id: "<crm>:<id>"`).

## Workflows

| CRM | File | Call object / API |
| --- | --- | --- |
| **Zoho CRM** | [`zoho-crm.n8n.json`](zoho-crm.n8n.json) | Zoho CRM v6 `Calls/upsert` keyed by `AiPBX_LinkedId` |
| **Pipedrive** | [`pipedrive.n8n.json`](pipedrive.n8n.json) | Pipedrive `Activity` (`type: "call"`) & AI summary `Note` |
| **Bitrix24** | [`bitrix24.n8n.json`](bitrix24.n8n.json) | `telephony.externalcall.register` / `.finish` & `crm.timeline.comment.add` |
| **Salesforce** | [`salesforce.n8n.json`](salesforce.n8n.json) | Salesforce `Task` (`TaskSubtype: "Call"`, `CallObject: linkedid`) |

## Setup & Security Best Practices

1. In AiPBX, open **Integration → Connections → New connection**, choose kind **Other**, and paste the production URL of the workflow's **AiPBX Call Events Webhook** node.
2. Save secrets in n8n's encrypted Credentials store / environment secret manager — **never** hardcode tokens, webhook secrets, or passwords inside workflow JSON:
   - **n8n Credentials (recommended for API/OAuth tokens):** Bind `zohoOAuth2Api`, `pipedriveApi`, or `salesforceOAuth2Api` via **Credentials** in n8n (and prefer n8n Header Auth credentials for outbound HTTP nodes whenever your n8n edition supports custom credential reuse).
   - **Environment variables:**
     - `AIPBX_URL` — e.g. `https://pbx.example.com`
     - `AIPBX_WEBHOOK_SECRET` — `webhook_secret` from the AiPBX connection pack
     - `AIPBX_API_TOKEN` — `api_token` from the AiPBX connection pack
     - `CLICK2CALL_SECRET` — strong random shared secret (e.g. 32+ random bytes) required in the `X-Click2Call-Secret` header by the Click-to-Call webhook
     - CRM-specific URLs (`BITRIX24_WEBHOOK_URL` or `SALESFORCE_INSTANCE_URL`)
3. Import the desired `.n8n.json` file in n8n (**Workflows → Import from File**), bind your CRM credentials, verify all `CLICK2CALL_SECRET` / `AIPBX_*` env vars are set, and activate the workflow.

## Validation

```bash
php scripts/tests/crm-templates.php
```
