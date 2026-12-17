# ESP32 WSS Bridge (`esp-wss-bridge`)

Isolated AiPBX plugin that bridges **ESP32-S3 thin SIP clients** (`esp-sip-client`) over **WebSocket over TLS (`wss://` on port 443)** to local Asterisk PJSIP (`127.0.0.1:5060`) and local RTP (`127.0.0.1`).

## Features
- **Zero exposed SIP/RTP ports:** Works behind any NAT / 4G / 5G / hotel firewall via `wss://<domain>/api/plugins/esp-wss-bridge/ws`.
- **Zero external Python dependencies:** Pure Python 3 `asyncio` (RFC 6455 WebSocket + SIP/UDP + MD5 Digest + G.711 A-law RTP).
- **Hardened systemd isolation:** Runs under `DynamicUser=yes` with `network: "loopback"` (`IPAddressDeny=any`, `IPAddressAllow=localhost`) and Unix socket proxy (`public_ws: true`).
- **Native AiPBX features:** Registers as a standard PJSIP extension on local Asterisk so CDR, recordings, queues, ring groups, IVR, and caller ID work out of the box.

## Usage
1. Install and enable **ESP32 WSS Bridge** from **Integrations → Plugins**.
2. Open `/plugins/esp-wss-bridge`, select an AiPBX extension, and click **Generate Token**.
3. Copy the WSS URL (`wss://<domain>/api/plugins/esp-wss-bridge/ws`) and the generated token into your ESP32-S3 Web Portal (**SIP / Cloud → Cloud WSS**).
