# ClientFence SIP Orders

This AiPBX plugin adds a settings screen under **Integrations → Plugins**.
It takes effect when enabled on AiPBX 1.82.8 or later. Set the reserved
extension range, an active default-deny Calling Permissions group ID and
the outbound route group number. The provisioner reads these settings
while the plugin is enabled. Enter values before switching over from
environment-file settings.

Install the [AiPBX-ClientFence adapter](https://github.com/mahirgul/AiPBX-ClientFence)
on the ClientFence server. Its **Custom** product handles order activation,
suspension, resumption, cancellation and mobile pairing. Create a dedicated
`clientfence:write` key in AiPBX and store it in the adapter's server-side
configuration. Apply queued telephony changes from AiPBX after a test order.
