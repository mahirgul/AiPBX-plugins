# Zammad CTI

An opt-in community plugin for AiPBX 1.85.0 or later. It sends inbound and outbound calls to the
[Zammad Generic CTI](https://docs.zammad.org/en/latest/api/generic-cti/index.html) endpoint, so the
calls appear in Zammad's caller log. Agents get a notification while the call rings. The agent who
answers gets the caller's profile or a new ticket form, as Zammad decides.

| AiPBX event | Zammad event | Sent fields |
| :--- | :--- | :--- |
| `call.ringing` | `newCall` | `from`, `to`, `direction` (`in`/`out`), `callId` (the AiPBX `linkedid`), `queue` if known, `user` (outbound: the calling agent's name, or its login from the agent map) |
| `call.answered` | `answer` | `answeringNumber` (the extension that answered), `user` (inbound: the login from the agent map, else the name of the extension's user in AiPBX, which Zammad shows as who answered) |
| `call.completed` | `hangup` | `cause`: `normalClearing` if answered, `cancel` for an unanswered inbound call (Zammad lists it as missed), `noAnswer` for an unanswered outbound call |

Internal calls are not sent: Zammad accepts only `in` and `out`.

## Setup

1. In Zammad: **Settings → Integrations → CTI (generic)**. Switch it on, save the configuration
   once, and copy the **Endpoint** (`https://<zammad>/api/v1/cti/<token>`).
2. Install **Zammad CTI** on **Integrations → Plugins** and open its settings:
   - **Zammad CTI endpoint**: the address from step 1. It is stored encrypted, because the token in it is
     the only authentication Zammad uses.
   - **Country code for national numbers** (optional): Zammad matches callers by their international
     number without `+` or `00`. Numbers with `+` or `00` are sent without them. With a country
     code, a number that starts with one `0` gets the code instead of that `0`. Any other number
     with 6 to 10 digits gets the code in front. With `44`, both `07700 900123` and
     `7700 900123` are sent as `447700900123`. Leave it empty if your trunk already delivers
     international numbers: a short international number without `+` or `00` would be prefixed
     too.
   - **Extension to Zammad login** (optional): `1000=jane@example.com` lines.
3. Select **Test saved endpoint**. The test sends a request that Zammad refuses before it stores
   anything, so the test adds no entry to the caller log.
4. Enable **Send calls to Zammad** and save.

**Which agent answered.** Zammad looks the agent up by `answeringNumber`. The **Phone** field of
the agent in Zammad must be exactly the extension (for example `1000`), because Zammad does not
index numbers that short. If no agent has that number, Zammad tries
the login from the agent map. The agent needs the `cti.agent` permission.

**Caller log filter.** AiPBX sends `newCall` when the call starts to ring, before an IVR or
queue. The queue is not known at that point, so Zammad uses the dialled number (`to`) as the
queue. In Zammad's caller log filter, map agents to your DIDs, not to AiPBX queue names.

## Limits

- **The number called (`to`) needs a recent AiPBX.** Up to AiPBX 1.85, the call events carry the
  numbers as the carrier sent them, before the trunk's rules. A registration trunk then gives `s`
  instead of the DID, and DID trim, inbound normalization, `To`/`P-Called-Party-ID`/`Diversion`
  lookups and the outbound route's prefix are not applied. The AiPBX release after 1.85 reports the
  routed numbers ([mahirgul/AiPBX#244](https://github.com/mahirgul/AiPBX/pull/244)); the plugin needs no change for it. The name of who
  answered also needs that release ([mahirgul/AiPBX#246](https://github.com/mahirgul/AiPBX/pull/246)); with an older one only mapped
  extensions are named.

- **Asynchronous events.** AiPBX delivers events a few seconds after they happen. Zammad times
  waiting and talk duration from when each event arrives, so they can be off by a few seconds.
- **Blocking and outbound caller ID.** Zammad's blocked caller IDs (`reject`) and its outbound
  caller ID rules (`dial`) need the PBX to wait for Zammad's answer before routing the call. This
  plugin does not do that. If Zammad asks for one of these actions, the delivery log notes it and
  the call continues as AiPBX routes it.
- **Transfers.** Zammad gets only the first `answer` of a call, because a second one would restart
  its talk time. The `hangup` names the extension that had the call last.
- **After updating the plugin**, AiPBX's event worker keeps running the previous version's code
  until it restarts. Up to AiPBX 1.85, run `sudo systemctl restart aipbx-webhook-worker` after an
  update; later releases restart it by themselves ([mahirgul/AiPBX#248](https://github.com/mahirgul/AiPBX/pull/248)).
- **No retries.** AiPBX does not retry plugin events. If Zammad cannot be reached, the reason
  (no DNS answer, connection refused, TLS certificate, timeout, a blocked address) is written to the
  plugin's delivery log and shown by **Test saved endpoint**. If the `newCall` of a call was not delivered, its later
  events are not sent either. The
  plugin never throws, so AiPBX's Safe Mode does not turn it off while Zammad is down.
- **Plain HTTP** is refused unless **Allow plain HTTP** is on. Use it only on test systems.
- **Network.** The service runs with `network: outbound`, so it can reach a Zammad on a private
  RFC 1918 LAN. Loopback, link-local, multicast, and cloud metadata (IMDS) addresses are blocked,
  and resolved hostnames are pinned via `CURLOPT_RESOLVE`.

## Testing

- `tests/zammad_test.php` runs the calls through AiPBX's own `CallEventTracker` against a fake
  Zammad that answers like `Cti::Log.process`:

  ```bash
  AIPBX_CORE_DIR=/path/to/AiPBX php plugins/community/zammad/tests/zammad_test.php
  ```

- **Tested against a real Zammad.** AiPBX v1.85.0 from source, MariaDB 11 and PHP 8.5 on
  Ubuntu 26.04, sending to Zammad 7.3.1 (official Docker Compose), all in Docker.
  - **Path:** AMI events → `CallEventTracker` → `WebhookService::emit` → `processPendingBatch` →
    this plugin → Zammad.
  - **Calls:** inbound answered, inbound missed, outbound answered, internal, and a blocked caller.
  - **Checked in Zammad's caller log:** the known customer is resolved in both directions,
    missed calls stay open, and `answeringNumber` resolves the agent.
  - **Zammad unreachable:** every event is processed and the plugin stays enabled.
- **The isolated service runner.** `scripts/tests/plugin-isolation-runners.php` boots AiPBX's
  Unix-socket runner for this plugin and checks that it refuses other URLs. With
  `ZAMMAD_TEST_ENDPOINT` set, it also calls a real Zammad through the socket; this was done
  against the Docker Zammad.
- **The plugin page** was rendered with real deliveries.
- **End to end (0.1.1).** A fresh Zammad 7.3.1 (official Docker Compose) and AiPBX 1.85.0 installed
  with `install.sh` in a systemd container, the plugin from the signed catalog, its isolated service
  running, and real SIP calls from a simulated carrier and phones:
  - inbound direct, queue, missed, anonymous, transferred; outbound answered and unanswered;
    internal (not sent); the answering agent gets Zammad's customer or new ticket screen;
  - HTTPS with the resolved address pinned; Zammad unresolvable, hanging and answering 502: the
    plugin stays on and the log names the reason;
  - every way of delivering the DID (request line, `s` with `To`, `P-Called-Party-ID` or
    `Diversion`, the trunk's number for calls without one, DID trim, inbound normalization,
    registration trunks) with and without the AiPBX change above.
- **Not tested:** the settings form in a browser.
