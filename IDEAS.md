# AiPBX community plugins ideas

Record proposals for this repository here as they come up. Agreed work belongs in the [roadmap](ROADMAP.md).

## Security & isolation follow-ups

- ~~**Kernel-level private-IP egress restriction (`outbound_public`):**~~ *(Done in AiPBX 1.82.39: adopted `service.network: "outbound_public"` on `hubspot`, `zendesk`, `sms`, `whatsapp`, `telegram`, `messenger`, `outlook-sync`, and `voip-billing`, while keeping `outbound` for LAN-capable `ldap-sync` and custom `cnam`.)*
- ~~**Isolate inbound webhook parsing & signature verification:**~~ *(Done in AiPBX 1.82.39: moved raw untrusted payload parsing and cryptographic webhook signature verification for `whatsapp`, `telegram`, `sms`, and `messenger` inside each plugin's `DynamicUser` `service/runner.php` `parseWebhook` Unix-socket hook before portal MariaDB writes in `public/handler.php`.)*
