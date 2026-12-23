#!/usr/bin/env python3
"""AiPBX phone log collector: handset syslog and Asterisk log -> Gigapipe.

Settings come from the environment, or from a .env file beside this script or
at /etc/aipbx-gigapipe.env. Every line goes to Gigapipe as job=<JOB> with
labels source and host. Standard library only.
"""
import base64
import json
import os
import re
import socket
import subprocess
import threading
import time
import urllib.request


def load_env():
    data = dict(os.environ)
    here = os.path.join(os.path.dirname(os.path.abspath(__file__)), ".env")
    for path in (here, "/etc/aipbx-gigapipe.env"):
        if not os.path.isfile(path):
            continue
        with open(path) as fh:
            for line in fh:
                line = line.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                key, value = line.split("=", 1)
                data.setdefault(key.strip(), value.strip())
        break
    return data


ENV = load_env()
BASE = (ENV.get("GIGAPIPE_URL") or "http://127.0.0.1:3100").rstrip("/")
JOB = ENV.get("JOB") or "phone-debug"
LOGIN = ENV.get("GIGAPIPE_LOGIN") or ""
PASSWORD = ENV.get("GIGAPIPE_PASSWORD") or ""
AUTH = base64.b64encode(("%s:%s" % (LOGIN, PASSWORD)).encode()).decode()
PORT = int(ENV.get("SYSLOG_PORT") or "5514")
DEVICE = ENV.get("DEVICE_LABEL") or "handset"
CONTAINER = ENV.get("AIPBX_CONTAINER") or ""
FILES = [p.strip() for p in (ENV.get("ASTERISK_LOGS") or "/var/log/asterisk/full,/var/log/asterisk/sip-trace").split(",") if p.strip()]
KEEP = re.compile(r"(?i)(error|warn|fail|unreach|timeout|reject|refus|SIP/2\.0 [3-6]\d\d|INVITE|REGISTER|BYE|CANCEL)")
SYSLOG = re.compile(r"^<\d+>(.*)$", re.S)

queue = []
lock = threading.Lock()


def push(streams):
    body = json.dumps({"streams": streams}).encode()
    req = urllib.request.Request(
        BASE + "/loki/api/v1/push",
        data=body,
        headers={"Content-Type": "application/json", "Authorization": "Basic " + AUTH},
    )
    try:
        with urllib.request.urlopen(req, timeout=10) as resp:
            return resp.status
    except Exception as exc:  # noqa: BLE001 - keep the collector alive on any network error
        print("push failed: %s" % exc, flush=True)
        return None


def add(source, host, line):
    line = line[:1000]
    with lock:
        queue.append((source, host, str(time.time_ns()), line))


def flusher():
    while True:
        time.sleep(2)
        with lock:
            batch, queue[:] = queue[:1000], queue[1000:]
        if not batch:
            continue
        groups = {}
        for source, host, ts, line in batch:
            groups.setdefault((source, host), []).append([ts, line])
        streams = [
            {"stream": {"job": JOB, "source": s, "host": h}, "values": values}
            for (s, h), values in groups.items()
        ]
        if not push(streams):
            with lock:
                queue[:0] = batch


def udp_listener():
    sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    sock.bind(("0.0.0.0", PORT))
    print("udp/%d listening for handset syslog" % PORT, flush=True)
    while True:
        data, addr = sock.recvfrom(65535)
        text = data.decode("utf-8", "replace").strip()
        match = SYSLOG.match(text)
        if match:
            text = match.group(1)
        for line in text.splitlines():
            if line.strip():
                add(DEVICE, addr[0], line)


def tail(path, source):
    while True:
        if CONTAINER:
            cmd = ["docker", "exec", "-i", CONTAINER, "tail", "-n", "0", "-F", path]
        else:
            cmd = ["tail", "-n", "0", "-F", path]
        try:
            proc = subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True)
        except Exception as exc:  # noqa: BLE001
            print("cannot follow %s: %s" % (path, exc), flush=True)
            time.sleep(30)
            continue
        print("following %s" % path, flush=True)
        for line in proc.stdout:
            line = line.rstrip()
            if line and KEEP.search(line):
                add(source, "aipbx", line)
        print("follow of %s ended; retrying" % path, flush=True)
        time.sleep(5)


def main():
    threading.Thread(target=flusher, daemon=True).start()
    threading.Thread(target=udp_listener, daemon=True).start()
    for path in FILES:
        source = "asterisk" if "sip-trace" in path else "asterisk-log"
        threading.Thread(target=tail, args=(path, source), daemon=True).start()
    print("collector up: job=%s -> %s/loki/api/v1/push" % (JOB, BASE), flush=True)
    while True:
        time.sleep(3600)


if __name__ == "__main__":
    main()
