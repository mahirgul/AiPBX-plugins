# HubSpot Call Log

An opt-in community plugin for AiPBX 1.82.12 or later. When an external call finishes, it
writes a call activity to the HubSpot contact whose Phone or Mobile phone field matches. The
activity includes the time, direction, result, talk duration and phone numbers. Internal calls,
hidden numbers and contacts without a unique match are skipped.

1. Install **HubSpot Call Log** and open its settings under **Integrations → Plugins**.
2. Save an access token from an app installed privately in your HubSpot account. It needs to
   search CRM contacts, create associated call activities, and read calls for reconciliation.
3. Select **Test saved connection**, then enable **Send eligible calls to HubSpot** and save.
4. Make a test call to or from a known contact. Use the same numbering plan on both sides.
   The plugin searches by local digits and verifies the full normalized number.
   Review the result on the plugin page and the activity in HubSpot.

Settings store the token encrypted. The plugin queues calls from `call.completed`.
Its worker resumes after a rate limit and honours HubSpot’s `Retry-After` delay.
A timeout or incomplete response during call creation stays in **Calls awaiting review**.
Select **Check in HubSpot** to look for the exact AiPBX reference on the original contact.
A single match links the existing activity. Zero or multiple matches leave the call
in review, and you can check again after HubSpot’s search index catches up.

Queued calls are bound to the credential in use when they were queued. When that
credential changes, queued calls with the earlier credential are skipped, including
when a token is rotated for the same account. Earlier ambiguous calls with no AiPBX
reference must be checked directly in the original HubSpot account. Each new call
activity carries an opaque AiPBX reference in its notes.

[HubSpot Calls API](https://developers.hubspot.com/docs/api-reference/legacy/crm/activities/calls/guide) · [HubSpot CRM search](https://developers.hubspot.com/docs/api-reference/legacy/crm/search-the-crm)
