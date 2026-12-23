AiPBX Gigapipe Logs - setup files
=================================

These files run a private log store on your PBX server:

  docker-compose.yml  Gigapipe (log store) + ClickHouse (storage)
  .env                logins and ports; one is made for you. Keep it private.
  collector.py        sends handset syslog and Asterisk log lines to the store
  install.sh          starts the stack and the collector service

Run on the PBX server (as root, in this folder):

  sudo bash install.sh

Then open Integrations -> Gigapipe Logs in AiPBX and click "Test connection".
The address is http://127.0.0.1:{{PORT}} on the PBX host.

Phones send their debug log by syslog to the PBX on UDP port 5514 (the
collector listens there). Point each phone's "syslog server" setting at the
PBX address with port 5514.

If AiPBX runs inside a Docker container, the plugin cannot reach the host's
127.0.0.1. Set the "Gigapipe address" in the plugin settings to an address the
container can reach, for example the Docker bridge gateway on port {{PORT}}.

If Asterisk runs in a container, put its container name in AIPBX_CONTAINER in
.env so the collector reads its logs through "docker exec", then restart the
collector: sudo systemctl restart aipbx-gigapipe-collector

The log label (job) is {{JOB}}. The AI engineers read this store for you: you
do not need to open Gigapipe or write any query.
