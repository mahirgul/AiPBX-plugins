# HubSpot Call Log

An opt-in community plugin for AiPBX 1.82.12 or later. When an external call finishes, it
writes a call activity to the HubSpot contact whose Phone or Mobile phone field matches. The
activity includes the time, direction, result, talk duration and phone numbers. Internal calls,
hidden numbers and contacts without a unique match are skipped.

1. Install **HubSpot Call Log** and open its settings under **Integrations → Plugins**.
2. Save an access token from an app installed privately in your HubSpot account. It needs to
   search CRM contacts and create calls associated with those contacts.
3. Select **Test saved connection**, then enable **Send eligible calls to HubSpot** and save.
4. Make a test call to or from a known contact. Use the same numbering plan on both sides.
   Searches include compact and international-prefix variants and the original format.
   Review the result on the plugin page and the activity in HubSpot.

Settings store the token encrypted. The plugin works asynchronously from `call.completed`.
Call keys and activity IDs are kept in the plugin table to prevent duplicate writes. If the
provider may have accepted a write but returned no usable response, check HubSpot before
creating a replacement. Automatic historical import, retry, recording upload and AI summary
export are outside this pilot's scope.

[HubSpot Calls API](https://developers.hubspot.com/docs/api-reference/legacy/crm/activities/calls/guide)
