# AiPBX Call Mail Notification v1.0.2

Complete community plugin. All UI labels, email subjects, email bodies and plugin error messages are in English.

## Installation / upgrade

1. Back up the existing plugin and AiPBX database before upgrading.
2. In **Integrations > Plugins**, upload this complete ZIP as a custom plugin. If your installed AiPBX rejects replacing the same slug, disable the old plugin and follow the installed version's update procedure; do not uninstall without backing up plugin tables.
3. Set **Administrator email address** and **Sender email address**. Keep notifications disabled until configuration is complete.
4. Verify that `aipbx-webhook-worker` can reach `127.0.0.1:25`. The transport remains direct SMTP to local Postfix without SMTP credentials.
5. Enable notifications. Test incoming, outgoing, internal, answered and missed calls; check the plugin delivery log and Postfix logs.
6. Run `php -l` on each PHP file on the server before production use. Restart the webhook worker during a maintenance window if it retains older plugin code.

## Subject formats

- Incoming start: `incomingcall <caller> "<name>" <start> to <DID> destination <extension> "<name>" id <linkedid>`
- Incoming end: `endcall <caller> "<name>" duration <talk> wait <pre-answer> <start> to <DID> destination <extension> "<name>" id <linkedid>`
- Incoming missed: `endcalllost ... duration 0:00 wait <pre-answer> ...`
- Outgoing: `outgoingcall`, `endoutgoingcall`, `endoutgoingcalllost`, with `from <origin> extension <extension> "<name>"`.
- Internal: `internalcall`, `endinternalcall`, `endinternalcalllost`, with `to extension <extension> "<name>"`.

Date/time format: `YYYY.MM.DD HH:MM` in Europe/Berlin. Duration format: `M:SS` (minutes may exceed 59).

## Time values

- **Talk duration**: `talk_seconds` (conversation time only).
- **Waiting time before answer**: `wait_seconds`, when AiPBX provides it. It may include IVR and ringing, not only queue time.
- **Total call duration**: elapsed time between `started_at` and `ended_at`, when both are available.
- Missed calls retain a talk duration of `0:00`; wait time is reported separately.
- Unavailable fields are shown as `unknown` or `not available`, not fabricated.

## Known limitations

- The initial admin email is generated at `call.ringing`. Its destination extension or final destination name may not yet be known for IVR/queues. The final email reflects later event data.
- The plugin depends on the AiPBX worker providing `getDB()` and on `sys_users` fields confirmed from the supplied repository excerpts.
- Existing queued emails retain their original subject/body. Already accepted emails cannot be rewritten.
- `accepted` means Postfix accepted the SMTP transaction; final delivery is not guaranteed.
- In rare worker crashes between SMTP acceptance and DB state update, a retry can duplicate a message.
- Email subject is limited to 255 bytes by the plugin table. Very long subjects are truncated.
- This package has not been integration-tested on the user's PBX. Validate in a test environment first.

## Files

`plugin.json`, `schema.sql`, `events/handler.php`, `worker/tick.php`, `lib/Notification.php`, `lib/SmtpClient.php`, `admin/page.php`.

## References

- https://github.com/mahirgul/AiPBX/blob/main/docs/plugin-development.md
- https://github.com/mahirgul/AiPBX/blob/main/docs/rest-api-v1.md
