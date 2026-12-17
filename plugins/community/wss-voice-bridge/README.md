# WSS Voice Bridge (`wss-voice-bridge`)

Isolated AiPBX plugin that provides a universal **WebSocket-over-TLS (`wss://` on port 443) → Local Asterisk SIP/RTP** voice gateway for any thin client — ESP32-S3, Raspberry Pi, RP2350, IoT intercoms, IP paging/PA speakers, or custom Python/Go/Rust/Node voice apps.

## Features
- **Zero exposed SIP/RTP ports:** Works behind any NAT, 4G/5G CGNAT, or corporate/hotel firewall via `wss://<domain>/api/plugins/wss-voice-bridge/ws` (with TLS ALPN `http/1.1`).
- **Simple thin-client wire protocol:** UTF-8 JSON call control (`auth`, `registered`, `incoming`, `answer`, `dial`, `ringing`, `connected`, `hangup`, `ping`/`pong`) + raw 160-byte G.711 A-law (PCMA, 8 kHz, 20 ms) binary frames.
- **Zero external Python dependencies:** Pure Python 3 `asyncio` (RFC 6455 WebSocket + SIP/UDP + MD5 Digest + RTP).
- **Hardened systemd isolation:** Runs under `DynamicUser=yes` with `network: "loopback"` (`IPAddressDeny=any`, `IPAddressAllow=localhost`) and Unix socket proxy (`public_ws: true`).
- **Native AiPBX features:** Registers as a standard PJSIP extension on local Asterisk so CDR, recordings, queues, ring groups, IVR, and caller ID work out of the box.

## Usage
1. Install and enable **WSS Voice Bridge** from **Integrations → Plugins**.
2. Open `/plugins/wss-voice-bridge`, select an AiPBX extension, and click **Generate Token**.
3. Configure your client with `wss://<domain>/api/plugins/wss-voice-bridge/ws`, the generated token, and TLS ALPN `http/1.1`.
