#!/usr/bin/env bash
# Install the AiPBX Gigapipe log stack (Gigapipe + ClickHouse) and the phone
# log collector on this server. Run as root from the folder with the setup
# files: sudo bash install.sh
set -euo pipefail

SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DIR="${INSTALL_DIR:-/opt/aipbx-gigapipe}"

if ! command -v docker >/dev/null 2>&1; then
  echo "Docker is required on this server. Install Docker, then run this script again."
  exit 1
fi
if ! docker compose version >/dev/null 2>&1; then
  echo "Docker Compose (the 'docker compose' plugin) is required on this server."
  exit 1
fi

mkdir -p "$DIR"
cp "$SRC/docker-compose.yml" "$SRC/.env" "$SRC/collector.py" "$DIR/"
chmod 600 "$DIR/.env"
chmod 755 "$DIR/collector.py"

cd "$DIR"
docker compose up -d
echo "Gigapipe is starting. Open Integrations -> Gigapipe Logs in AiPBX and click Test connection in a minute."

if command -v python3 >/dev/null 2>&1 && [ -d /run/systemd/system ] && [ "$(id -u)" = "0" ]; then
  cat > /etc/systemd/system/aipbx-gigapipe-collector.service <<UNIT
[Unit]
Description=AiPBX phone log collector -> Gigapipe
After=network-online.target docker.service
Wants=network-online.target docker.service

[Service]
Type=simple
EnvironmentFile=$DIR/.env
ExecStart=/usr/bin/python3 $DIR/collector.py
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
UNIT
  systemctl daemon-reload
  systemctl enable --now aipbx-gigapipe-collector.service
  echo "Phone log collector installed and started."
else
  echo "To collect phone logs, run: sudo python3 $DIR/collector.py"
fi

echo "Done. Log label (job): {{JOB}} on port {{PORT}}."
