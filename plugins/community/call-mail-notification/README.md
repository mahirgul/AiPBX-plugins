# Call Mail Notification

Real-time "ticker tape" email notifications for AiPBX calls: sends an email at call start and/or call end with talk duration, pre-answer waiting time, queue name, and call outcome, delivered through local Postfix SMTP (`127.0.0.1:25`).

- **Call types:** inbound, outbound, and internal (each individually toggleable), plus an optional **Missed calls only** mode and **Minimum talk duration** filter.
- **Recipients:** one or more administrator email addresses (comma-separated, up to 10) and/or each involved extension owner's email from `sys_users`.
- **Reliable delivery:** deduplicated MariaDB queue (`plg_call_mail_queue`), automatic exponential backoff retries, **Send test email** and **Retry failed** actions on the **Delivery log** tab, and automatic log retention pruning.
- **Isolated transport:** runs SMTP delivery inside the plugin's isolated `loopback` service (`service/runner.php`, `127.0.0.1:25` only, no external hosts) when service isolation is enforced by AiPBX.

## Setup

1. Install **Call Mail Notification** from **Integrations → Plugins** (community catalog or ZIP upload) and enable it.
2. Configure **Administrator email address(es)** (comma-separated if you want multiple recipients).
3. Configure **Sender email address**, or leave it empty to automatically use the portal sender address from **Settings → Mail**.
4. Leave **Timezone** empty to use the PBX system timezone, or set an IANA timezone (e.g. `Europe/Berlin`, `Europe/Istanbul`, `UTC`).
5. Use **Send test email** on the **Delivery log** tab to verify that local Postfix (`127.0.0.1:25`) accepts messages.
6. Turn on **Enable notifications** and save.

Upgrading from v1.0.2: existing settings and tables (`plg_call_mail_calls`, `plg_call_mail_queue`) remain compatible. All new filters default to preserving v1.0.2 behavior.

## Subject formats

- Incoming start: `incomingcall <caller> "<name>" <start> to <DID> destination <extension> "<name>" id <linkedid>`
- Incoming end: `endcall <caller> "<name>" duration <talk> wait <pre-answer> <start> to <DID> destination <extension> "<name>" id <linkedid>`
- Incoming missed: `endcalllost ... duration 0:00 wait <pre-answer> ...`
- Outgoing: `outgoingcall`, `endoutgoingcall`, `endoutgoingcalllost`, with `from <origin> extension <extension> "<name>"`.
- Internal: `internalcall`, `endinternalcall`, `endinternalcalllost`, with `to extension <extension> "<name>"`.

Date/time format: `YYYY.MM.DD HH:MM` (in the configured or system timezone). Duration format: `M:SS` (minutes may exceed 59).

## Time values

- **Talk duration**: `talk_seconds` (conversation time only).
- **Waiting time before answer**: `wait_seconds`, when AiPBX provides it (may include IVR and ringing, not only queue time).
- **Total call duration**: elapsed time between `started_at` and `ended_at`, when both are available.
- Missed calls keep a talk duration of `0:00`; wait time is reported separately.
- Unavailable fields are shown as `unknown` or `not available`, never fabricated.

## Known limitations

- The initial start email is generated at `call.ringing`, when the final destination extension after an IVR or queue may not yet be known; the final email reflects all accumulated call data.
- `accepted` means local Postfix accepted the SMTP transaction; final remote delivery depends on your relay configuration.
- Email subjects are capped at 255 UTF-8 bytes to match the queue table column.

## Tests

```bash
php plugins/community/call-mail-notification/tests/call_mail_notification_test.php
```
