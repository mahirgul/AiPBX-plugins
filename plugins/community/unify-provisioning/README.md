# Unify SIP Provisioning

This pilot sends basic SIP registrar, transport, extension and digest credentials to
enrolled Unify OpenStage and OpenScape Desk Phone IP handsets via HTTPS WPI. It handles
phone-initiated startup and acknowledges the phone's reply without sending credentials
again in that exchange. The first hardware target is an OpenStage 40 with SIP firmware.
Other OpenStage and Desk Phone IP models still need firmware-specific verification.

## Pilot setup

1. In AiPBX 1.82.12 or newer, upload the plugin ZIP under **Integrations → Plugins**.
   Enable **Unify SIP Provisioning** and create a device-only SIP extension with digest
   authentication. Apply the pending PBX changes.
2. Generate a gateway key with `openssl rand -hex 32`. Save it in the plugin settings.
   Set **Trusted gateway IPs** to the gateway address that connects to AiPBX. Use
   `127.0.0.1` for the same-host NGINX example. Set the SIP server, port and transport.
3. Reserve the handset's IPv4 address in DHCP. Enroll it via **Enrolled devices**, one
   line per device. For example, `02:00:00:00:00:31, 192.168.50.31, 42031`.
   Each MAC, IPv4 address and extension may appear only once.
4. Put the WPI listener on a dedicated, trusted phone VLAN. On the PBX host, place
   [nginx-origin-stream.conf](examples/nginx-origin-stream.conf) at
   `/etc/nginx/aipbx-stream.d/unify-provisioning.conf` (included automatically inside
   the `stream` context in AiPBX 1.82.12+) and load [nginx-lan.conf](examples/nginx-lan.conf)
   in the `http` context. The loopback listener sends the PROXY protocol preface expected by the
   Apache TLS backend. Forward the documented WPI path
   `/DeploymentService/LoginService` to the plugin. Set the same gateway key in the
   reverse proxy, restrict file access and permit only the reserved handset IPs.
   Set the TLS certificate chain the handset can validate. The proxy overwrites
   the key and client IP headers and verifies the upstream AiPBX certificate.
   A separate gateway connecting to the public 443 listener must offer
   `http/1.1` ALPN to the AiPBX TLS multiplexer and use its own configured source IP.
5. Point the handset's DLS setting at the listener. For DHCP-based discovery, apply
   the vendor-specific option 43 DLS address suitable for the firmware. The OpenStage
   guide shows the `OptiIpPhone` vendor class and an address such as
   `sdlp://192.168.50.10:18443`. Reboot one phone and verify the new settings,
   SIP registration and audio in both directions. Remove enrollment after the pilot
   if the device no longer needs updates.

WPI Default Mode here uses server-authenticated HTTPS and gateway attestations of a
trusted source IP. The MAC in a WPI request is supplied by the phone itself. Use IP
source protection on the phone VLAN. Place the gateway before any NAT for the
handset traffic. Firmware that requires WPI Secure Mode bootstrap, OpenScape CP,
HFA, remote contact-me, firmware updates and programmable keys are outside this pilot.

## Verification

```sh
php plugins/community/unify-provisioning/tests/wpi.php
php scripts/build-catalog.php /tmp/aipbx-plugin-catalog
```

Simulated WPI messages cover startup, XML escaping, acknowledgment, gateway and
device checks, HFA rejection, duplicate enrollments and malformed XML. The
catalog ZIP was installed through the AiPBX plugin installer in an isolated test
database. A local NGINX HTTPS gateway exercised the actual plugin route, replaced
client-supplied headers, and verified that credentials were withheld for a wrong
MAC, an untrusted gateway request or a portal user account. Hardware acceptance
still requires a handset's exact model, SIP firmware and a test call.

[Unify Provisioning Service Developer's Guide, A31003-S2000-R102-16-7620](https://device.report/m/bae726262b728cc47d9471fc7d67b80d1d11ba56e5d96322d25685470fc148b2.pdf)
· [Unify OpenStage with Asterisk](https://wiki.unify.com/images/2/25/HowTo_OpenStage_Asterisk.pdf)

### Pilot verification

| Device | Firmware | Verification |
| --- | --- | --- |
| OpenStage 40 | SIP firmware, version to be recorded | Physical device acceptance pending |

The Device status tab records the model and firmware last seen in a configuration
response, its timestamp, and the last error category. The record contains no SIP
passwords. Enrollment rejects invalid lines and duplicate MAC, IP and extension
values at save time. Verify DHCP, HTTPS WPI, SIP registration after reboot, and
two-way audio on the pilot device.
