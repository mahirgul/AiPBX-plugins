# Gigapipe Logs plugin

Your own private Gigapipe log store for AiPBX, with one door. The plugin ships
the stack (Gigapipe + ClickHouse + a small phone log collector), tests the
connection, draws a 24-hour activity chart and hands the AI engineers one
bounded log evidence block. An administrator never opens Gigapipe, does not
write a LogQL query and does not need to learn a log or dashboard tool.

## What it does

- **Setup in one download.** "Download setup files (.zip)" makes a random
  Gigapipe login password (saved as an encrypted secret setting) and a random
  ClickHouse password, then streams:
  - `docker-compose.yml` — `ghcr.io/metrico/gigapipe:latest` on
    `127.0.0.1:<port>` plus `clickhouse/clickhouse-server:latest` with a
    persistent volume;
  - `.env` — the generated logins, port, job label and collector settings
    (permissions 600 after install);
  - `collector.py` — standard-library Python: listens for handset syslog on
    UDP 5514, follows Asterisk `full` / `sip-trace` logs (through `docker exec`
    when `AIPBX_CONTAINER` is set), keeps warning/error/SIP failure lines and
    pushes them to `/loki/api/v1/push` under `job=<job>` with `source` and
    `host` labels;
  - `install.sh` — copies the files to `/opt/aipbx-gigapipe`, runs
    `docker compose up -d`, installs and starts the collector systemd unit;
  - `README.txt` — the same steps on the server.
- **Connection check.** `GET /ready` with basic auth, short timeout. Reports
  `connected`, `auth` (refused), `unreachable` or `unconfigured` in plain
  words. The worker repeats the check at most once a minute and stores it in
  `sys_plugin_kv` (`state` / `connection`) for other plugins.
- **Plain-language evidence for the AI engineers
  (`Gigapipe::evidenceFor`).** A bounded block: total log lines in 24 hours,
  busiest hour, host labels, and the newest warning/error lines of the last
  60 minutes. It tells the engineer to answer from that evidence, not to
  invent lines, and not to name Loki, LogQL, Gigapipe or Grafana unless asked.
  It never contains the password. The `ai-engineer` plugin reads this block
  when the two plugins sit side by side and the engineer answers in chat.
- **Page chart and lines.** When connected, `/plugins/gigapipe` shows an
  inline SVG bar chart of log lines per hour (24 hours) built from a
  `count_over_time` metric query, and a table of the newest warning/error
  lines. No external dashboard is needed.

## Settings

| Key | Default | Meaning |
| --- | --- | --- |
| `logs_on` | on | Let the AI engineers read the log evidence block |
| `url` | `http://127.0.0.1:3100` | Gigapipe address as seen from the PBX |
| `login` | `gigapipe` | Basic-auth login |
| `password` | (empty, secret) | Basic-auth password; made on first setup download |
| `job` | `phone-debug` | Label the collector writes and the reader queries |
| `port` | `3100` | Host port in the downloaded compose file |

Hidden secret setting used only by the setup zip:
`_stack_clickhouse_password`.

## Safety and limits

- Reads are `GET` only, to the address the administrator configured, with
  connect timeout 3 s and total timeout 4–6 s. No redirects are followed.
  The address is validated as `http`/`https` with no embedded credentials,
  query or fragment.
- The plugin never runs Docker, never runs `install.sh` itself and never
  changes the PBX or Asterisk. The administrator runs the downloaded setup
  once on the server.
- The password is stored encrypted (`secret: true`) and never appears in
  error messages, evidence text or the page.
- If the PBX runs in a container, `127.0.0.1` on the host is not reachable
  from it; set `url` to an address the container can reach (for example the
  Docker bridge gateway on port 3100). The page and README say this.
- The chart uses `sum by (host) (count_over_time({job="..."}[1h]))`, which
  Gigapipe answered with HTTP 200 in the live test below.

## Tests

- `php -l` on every PHP file: clean.
- `php plugins/community/gigapipe/tests/gigapipe_test.php`: all checks passed
  (settings validation, URL policy, status states, log query and parsing,
  chart aggregation, evidence block, SVG escaping, setup files, password
  generation). No database or network: in-memory `PluginManager` and a fake
  HTTP transport. `plugin.json` is valid JSON, version 0.1.0.
- `python3 -m py_compile stack/collector.py`, `bash -n stack/install.sh`:
  clean.
- Live read check: the plugin's query code was run with PHP against a real
  Gigapipe instance (`ghcr.io/metrico/gigapipe:latest`, job `phone-debug`)
  through a local tunnel: `/ready` 200, newest stream lines and the 1-hour
  `count_over_time` matrix parsed correctly. See the pull request for the
  exact output.
- Not yet tested live: running `install.sh` end to end on a fresh server
  (Docker compose up and the systemd collector), and phone syslog arriving on
  UDP 5514 from a new handset.

## Install

On AiPBX 1.84+: **Integrations -> Plugins**, tick **Show community plugins
from the catalog**, install **Gigapipe Logs**, or upload the zip. Then open
**Integrations -> Gigapipe Logs**, click **Download setup files (.zip)**,
run `sudo bash install.sh` on the PBX server, and click **Test connection**.
