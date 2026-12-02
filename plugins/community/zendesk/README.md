# Zendesk Missed Calls

An opt-in community plugin for AiPBX 1.82.12 or later. A missed or abandoned inbound call
opens a callback ticket when the caller's number matches exactly one existing Zendesk end
user. The ticket uses a private note and the tag `aipbx_missed_call`.

1. Install **Zendesk Missed Calls** and open its settings under **Integrations → Plugins**.
2. Save the account subdomain and a Zendesk OAuth access token for an agent allowed to read
   users and create tickets in your account.
3. Select **Test saved connection**, then enable **Send eligible calls to Zendesk** and save.
4. Test with an existing user and review the ticket, assignment and notification triggers.
   You can use the tag to route callback tickets and control Zendesk's automatic notifications.

The plugin processes `call.completed` asynchronously. It skips answered calls, outbound calls,
unknown or ambiguous users and suspended users. Local call keys and Zendesk's idempotency
header prevent duplicate ticket creation. If ticket creation returns an uncertain result,
check Zendesk before creating a replacement. The plugin stores the OAuth token encrypted and
does not send recordings or transcripts.

[Zendesk Ticketing API](https://developer.zendesk.com/api-reference/ticketing/introduction/#idempotency)
