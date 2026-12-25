#!/usr/bin/env python3
"""AiPBX Universal Thin-Client WSS <-> Local Asterisk SIP/RTP Voice Bridge.

Listens strictly on $AIPBX_PLUGIN_SOCKET (Unix domain socket) and talks only to
local Asterisk (127.0.0.1:5060 SIP/UDP + 127.0.0.1 RTP/UDP) under systemd
network=loopback isolation.
"""

from __future__ import annotations

import asyncio
from collections import deque
import hashlib
import hmac
import json
import os
from pathlib import Path
import random
import re
import signal
import sys
import time
from typing import Dict, Optional, Tuple

from sip_rtp import (
    build_digest_auth,
    build_pcma_sdp,
    build_rtp_packet,
    extract_rtp_pcma,
    extract_tag,
    extract_uri,
    gen_branch,
    gen_call_id,
    gen_tag,
    parse_digest_challenge,
    parse_from_caller,
    parse_sdp_rtp,
    parse_sip_message,
)
from ws_proto import (
    OP_BINARY,
    OP_TEXT,
    WebSocketConnection,
    is_valid_ws_key,
    read_http_request,
    send_http_json,
)

SIP_HOST = '127.0.0.1'
SIP_PORT = 5060
REGISTER_EXPIRES = 120
REGISTER_REFRESH_SECS = 60
AUTH_TIMEOUT_SECS = 5.0
AUTH_MAX_FRAME_BYTES = 2048
WS_IDLE_TIMEOUT_SECS = 90.0
CANCEL_FALLBACK_TIMEOUT_SECS = 5.0
MAX_CONNECTIONS = 128
MAX_PREAUTH = 32
MAX_PREAUTH_PER_IP = 8
MAX_DIALS_PER_MIN = 10
MAX_APP_PINGS_PER_MIN = 30
PCMA_FRAME_BYTES = 160
MAX_WS_AUDIO_BYTES = 1280
EXT_RE = re.compile(r'^[A-Za-z0-9_+*#.-]{1,48}$')
TOKEN_HASH_RE = re.compile(r'^[0-9a-f]{64}$')


def log(msg: str) -> None:
    print(f'[wss-voice-bridge] {msg}', flush=True)


def load_api_token() -> str:
    cred_dir = os.environ.get('CREDENTIALS_DIRECTORY', '')
    if cred_dir:
        tok_path = Path(cred_dir) / 'api_token'
        if tok_path.is_file():
            return tok_path.read_text(encoding='utf-8').strip()
    return os.environ.get('AIPBX_PLUGIN_TOKEN', '').strip()


def sha256_hex(val: str) -> str:
    return hashlib.sha256(val.encode('utf-8')).hexdigest()


class DeviceStore:
    """Stores token_hash -> device credential dict in $AIPBX_PLUGIN_STATE_DIR/devices.json."""

    def __init__(self, state_dir: Path) -> None:
        self.state_dir = state_dir
        self.file_path = state_dir / 'devices.json'
        self._by_hash: Dict[str, dict] = {}
        self._load()

    def _load(self) -> None:
        if not self.file_path.is_file():
            return
        try:
            data = json.loads(self.file_path.read_text(encoding='utf-8'))
            if isinstance(data, dict):
                self._by_hash = {
                    str(k): v for k, v in data.items() if isinstance(v, dict) and v.get('ext')
                }
        except Exception as exc:
            log(f'Failed to load devices.json: {exc}')

    def _save(self) -> None:
        self.state_dir.mkdir(parents=True, exist_ok=True)
        tmp = self.state_dir / '.devices.json.tmp'
        fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
        try:
            with os.fdopen(fd, 'w', encoding='utf-8') as fh:
                json.dump(self._by_hash, fh, separators=(',', ':'))
                fh.flush()
                os.fsync(fh.fileno())
            os.replace(tmp, self.file_path)
        finally:
            if tmp.exists():
                try:
                    tmp.unlink()
                except OSError:
                    pass

    def replace_all(self, devices: list[dict]) -> set[str]:
        """Replace device map atomically; return set of token_hashes that were removed/disabled."""
        new_map: Dict[str, dict] = {}
        for d in devices:
            if not isinstance(d, dict) or not d.get('enabled', True):
                continue
            th = str(d.get('token_hash', '')).strip().lower()
            if not th and d.get('token'):
                th = sha256_hex(str(d['token']))
            if not th or not TOKEN_HASH_RE.fullmatch(th):
                continue
            ext = str(d.get('ext', '')).strip()
            sip_user = str(d.get('sip_user', ext)).strip()
            sip_pass = str(d.get('sip_pass', ''))
            sip_host = str(d.get('sip_host', SIP_HOST)).strip() or SIP_HOST
            try:
                sip_port = int(d.get('sip_port', SIP_PORT) or SIP_PORT)
            except (TypeError, ValueError):
                continue
            if (not ext or not EXT_RE.fullmatch(ext)
                    or not sip_user or not EXT_RE.fullmatch(sip_user)
                    or not sip_pass or '\r' in sip_pass or '\n' in sip_pass
                    or sip_host != SIP_HOST or not (1 <= sip_port <= 65535)):
                continue
            new_map[th] = {
                'token_hash': th,
                'ext': ext,
                'sip_user': sip_user,
                'sip_pass': sip_pass,
                'sip_host': sip_host,
                'sip_port': sip_port,
                'label': str(d.get('label', ''))[:64],
            }
        removed = set(self._by_hash.keys()) - set(new_map.keys())
        self._by_hash = new_map
        self._save()
        return removed

    def authenticate(self, raw_token: str) -> Optional[dict]:
        if not raw_token:
            return None
        th = sha256_hex(raw_token)
        dev = self._by_hash.get(th)
        if dev is None:
            return None
        if not hmac.compare_digest(dev['token_hash'], th):
            return None
        return dev

    def count(self) -> int:
        return len(self._by_hash)


class _SipUdpProtocol(asyncio.DatagramProtocol):
    def __init__(self, session: 'DeviceSession') -> None:
        self.session = session

    def datagram_received(self, data: bytes, addr: Tuple[str, int]) -> None:
        self.session.on_sip_datagram(data, addr)


class _RtpUdpProtocol(asyncio.DatagramProtocol):
    def __init__(self, session: 'DeviceSession') -> None:
        self.session = session

    def datagram_received(self, data: bytes, addr: Tuple[str, int]) -> None:
        self.session.on_rtp_datagram(data, addr)


class DeviceSession:
    """One authenticated ESP32-S3 WebSocket connection bridged to one local Asterisk PJSIP extension."""

    def __init__(self, ws: WebSocketConnection, device: dict, fw: str, bridge: 'BridgeServer') -> None:
        self.ws = ws
        self.device = device
        self.ext: str = device['ext']
        self.sip_user: str = device['sip_user']
        self.sip_pass: str = device['sip_pass']
        self.sip_host: str = device.get('sip_host', SIP_HOST)
        self.sip_port: int = int(device.get('sip_port', SIP_PORT))
        self.token_hash: str = device['token_hash']
        self.fw = fw
        self.bridge = bridge

        self.connected_at = int(time.time())
        self.last_ping = self.connected_at
        self.state = 'registering'  # registering | idle | ringing_in | dialing | cancelling | connected | closed
        self.peer = ''

        self.sip_transport: Optional[asyncio.DatagramTransport] = None
        self.sip_local_port: int = 0
        self.rtp_transport: Optional[asyncio.DatagramTransport] = None
        self.rtp_local_port: int = 0
        self.remote_rtp_addr: Optional[Tuple[str, int]] = None

        # SIP REGISTER state
        self.reg_call_id = gen_call_id()
        self.reg_tag = gen_tag()
        self.reg_cseq = 0
        self.reg_ready = asyncio.Event()
        self.reg_ok = False
        self.reg_error = ''
        self._last_reg_expires = REGISTER_EXPIRES
        self._reg_auth_attempts = 0
        self._reg_task: Optional[asyncio.Task] = None
        self._cancel_timer: Optional[asyncio.TimerHandle] = None
        self._send_queue: deque[dict] = deque(maxlen=64)
        self._send_task: Optional[asyncio.Task] = None
        self._reg_fail_task: Optional[asyncio.Task] = None
        self._dial_times: deque[float] = deque()
        self._app_ping_times: deque[float] = deque()

        # Active call dialog state
        self.call_id = ''
        self.local_tag = ''
        self.remote_tag = ''
        self.call_cseq = 0
        self.invite_branch = ''
        self.invite_uri = ''
        self.remote_contact = ''
        self.remote_from_hdr = ''
        self.remote_to_hdr = ''
        self.incoming_vias: list[str] = []
        self.incoming_cseq = ''
        self._invite_auth_tried = False

        # RTP TX counters
        self.rtp_seq = random.randint(0, 65535)
        self.rtp_ts = random.randint(0, 0xFFFFFFFF)
        self.rtp_ssrc = random.randint(1, 0xFFFFFFFF)

    def status_dict(self) -> dict:
        return {
            'ext': self.ext,
            'online': self.state != 'closed',
            'state': self.state,
            'peer': self.peer,
            'fw': self.fw,
            'connected_at': self.connected_at,
            'last_ping': self.last_ping,
        }

    async def start(self) -> bool:
        loop = asyncio.get_running_loop()
        self.sip_transport, _ = await loop.create_datagram_endpoint(
            lambda: _SipUdpProtocol(self),
            local_addr=('127.0.0.1', 0),
        )
        self.sip_local_port = self.sip_transport.get_extra_info('sockname')[1]

        self._send_register(expires=REGISTER_EXPIRES)
        try:
            await asyncio.wait_for(self.reg_ready.wait(), timeout=8.0)
        except asyncio.TimeoutError:
            self.reg_error = 'SIP REGISTER timeout'
            if self.sip_transport:
                try:
                    self.sip_transport.close()
                except Exception:
                    pass
                self.sip_transport = None
            return False

        if self.state == 'closed' or not self.reg_ok:
            if self.sip_transport:
                try:
                    self.sip_transport.close()
                except Exception:
                    pass
                self.sip_transport = None
            return False

        self.state = 'idle'
        await self.ws.send_json({'type': 'registered', 'ext': self.ext})
        self._reg_task = asyncio.create_task(self._register_refresh_loop())
        log(f'ext={self.ext} registered on {self.sip_host}:{self.sip_port} (sip_port={self.sip_local_port}, fw={self.fw})')
        return True

    def _spawn_send(self, obj: dict) -> None:
        if self.state == 'closed' or self.ws.closed:
            return
        self._send_queue.append(obj)
        if self._send_task is None or self._send_task.done():
            try:
                self._send_task = asyncio.create_task(self._drain_send_queue())
            except RuntimeError:
                pass

    async def _drain_send_queue(self) -> None:
        try:
            while self._send_queue and not self.ws.closed and self.state != 'closed':
                obj = self._send_queue.popleft()
                try:
                    await self.ws.send_json(obj)
                except (ConnectionError, OSError) as exc:
                    log(f'ext={self.ext} WS send closed: {exc}')
                    break
                except Exception as exc:
                    log(f'ext={self.ext} WS send error: {exc}')
        except asyncio.CancelledError:
            pass

    def _spawn_reg_refresh_failure(self, err_msg: str) -> None:
        if self._reg_fail_task is not None and not self._reg_fail_task.done():
            return
        try:
            self._reg_fail_task = asyncio.create_task(self._handle_reg_refresh_failure(err_msg))
        except RuntimeError:
            pass

    async def _handle_reg_refresh_failure(self, err_msg: str) -> None:
        try:
            log(f'ext={self.ext} periodic SIP REGISTER refresh failed: {err_msg}')
            await self.ws.send_json({'type': 'error', 'code': 'sip_reg_failed', 'message': err_msg})
        except (ConnectionError, OSError, Exception):
            pass
        try:
            await self.ws.close(4003, 'SIP reg failed')
        except Exception:
            pass

    async def _register_refresh_loop(self) -> None:
        try:
            while self.state != 'closed':
                await asyncio.sleep(REGISTER_REFRESH_SECS)
                if self.state == 'closed':
                    break
                self._send_register(expires=REGISTER_EXPIRES)
        except asyncio.CancelledError:
            pass

    def _sip_send(self, raw: str) -> None:
        if self.sip_transport and not self.sip_transport.is_closing():
            self.sip_transport.sendto(raw.encode('utf-8'), (self.sip_host, self.sip_port))

    def _send_register(
        self,
        expires: int = REGISTER_EXPIRES,
        auth_hdr: str = '',
        auth_header_name: str = 'Authorization',
    ) -> None:
        self._last_reg_expires = expires
        if not auth_hdr:
            self._reg_auth_attempts = 0
        self.reg_cseq += 1
        branch = gen_branch()
        uri = f'sip:{self.sip_host}'
        lines = [
            f'REGISTER {uri} SIP/2.0',
            f'Via: SIP/2.0/UDP 127.0.0.1:{self.sip_local_port};rport;branch={branch}',
            'Max-Forwards: 70',
            f'From: <sip:{self.sip_user}@{self.sip_host}>;tag={self.reg_tag}',
            f'To: <sip:{self.sip_user}@{self.sip_host}>',
            f'Call-ID: {self.reg_call_id}',
            f'CSeq: {self.reg_cseq} REGISTER',
            f'Contact: <sip:{self.sip_user}@127.0.0.1:{self.sip_local_port}>',
            f'Expires: {expires}',
            'User-Agent: AiPBX-WSS-Voice-Bridge/1.0',
        ]
        if auth_hdr:
            lines.append(f'{auth_header_name}: {auth_hdr}')
        lines.append('Content-Length: 0')
        self._sip_send('\r\n'.join(lines) + '\r\n\r\n')

    async def _open_rtp(self) -> int:
        self._close_rtp(keep_remote=True)
        loop = asyncio.get_running_loop()
        self.rtp_transport, _ = await loop.create_datagram_endpoint(
            lambda: _RtpUdpProtocol(self),
            local_addr=('127.0.0.1', 0),
        )
        self.rtp_local_port = self.rtp_transport.get_extra_info('sockname')[1]
        self.rtp_seq = random.randint(0, 65535)
        self.rtp_ts = random.randint(0, 0xFFFFFFFF)
        self.rtp_ssrc = random.randint(1, 0xFFFFFFFF)
        return self.rtp_local_port

    def _close_rtp(self, keep_remote: bool = False) -> None:
        if self.rtp_transport:
            try:
                self.rtp_transport.close()
            except Exception:
                pass
            self.rtp_transport = None
        self.rtp_local_port = 0
        if not keep_remote:
            self.remote_rtp_addr = None

    def _reset_call(self) -> None:
        if self._cancel_timer is not None:
            self._cancel_timer.cancel()
            self._cancel_timer = None
        self._close_rtp()
        self.call_id = ''
        self.local_tag = ''
        self.remote_tag = ''
        self.call_cseq = 0
        self.invite_branch = ''
        self.invite_uri = ''
        self.remote_contact = ''
        self.remote_from_hdr = ''
        self.remote_to_hdr = ''
        self.incoming_vias = []
        self.incoming_cseq = ''
        self._invite_auth_tried = False
        self.peer = ''
        if self.state != 'closed':
            self.state = 'idle'

    def on_rtp_datagram(self, data: bytes, addr: Tuple[str, int]) -> None:
        if self.state != 'connected':
            return
        if addr[0] != SIP_HOST:
            return
        if self.remote_rtp_addr is None:
            self.remote_rtp_addr = addr
        elif addr != self.remote_rtp_addr:
            return
        payload = extract_rtp_pcma(data)
        if payload:
            self.ws.send_binary_nowait(payload)

    def handle_ws_binary(self, payload: bytes) -> None:
        if self.state != 'connected' or not self.rtp_transport or not self.remote_rtp_addr:
            return
        if not payload:
            return
        if len(payload) > MAX_WS_AUDIO_BYTES:
            payload = payload[:MAX_WS_AUDIO_BYTES]
        for offset in range(0, len(payload), PCMA_FRAME_BYTES):
            chunk = payload[offset:offset + PCMA_FRAME_BYTES]
            pkt = build_rtp_packet(chunk, self.rtp_seq, self.rtp_ts, self.rtp_ssrc)
            self.rtp_seq = (self.rtp_seq + 1) & 0xFFFF
            self.rtp_ts = (self.rtp_ts + len(chunk)) & 0xFFFFFFFF
            try:
                self.rtp_transport.sendto(pkt, self.remote_rtp_addr)
            except OSError:
                break

    @staticmethod
    def _allow_rate(bucket: deque[float], limit: int, window_secs: float = 60.0) -> bool:
        now = time.monotonic()
        while bucket and now - bucket[0] >= window_secs:
            bucket.popleft()
        if len(bucket) >= limit:
            return False
        bucket.append(now)
        return True

    async def handle_ws_json(self, msg: dict) -> None:
        mtype = str(msg.get('type', '')).strip().lower()
        if mtype == 'ping':
            if not self._allow_rate(self._app_ping_times, MAX_APP_PINGS_PER_MIN):
                await self.ws.close(1008, 'Rate limit exceeded')
                return
            self.last_ping = int(time.time())
            await self.ws.send_json({'type': 'pong'})
            return

        if mtype == 'dial':
            if not self._allow_rate(self._dial_times, MAX_DIALS_PER_MIN):
                await self.ws.send_json({'type': 'error', 'code': 'rate_limited', 'message': 'Too many dial requests'})
                return
            target = str(msg.get('to', '')).strip()
            if not target or not EXT_RE.fullmatch(target):
                await self.ws.send_json({'type': 'error', 'code': 'dial_failed', 'message': 'Invalid destination'})
                return
            if self.state != 'idle':
                await self.ws.send_json({'type': 'error', 'code': 'busy', 'message': 'Already in a call'})
                return
            await self._start_outgoing_call(target)
            return

        if mtype == 'answer':
            if self.state == 'ringing_in':
                await self._answer_incoming_call()
            return

        if mtype == 'hangup':
            await self._hangup_from_device()
            return

    async def _start_outgoing_call(self, target: str) -> None:
        rtp_port = await self._open_rtp()
        self.state = 'dialing'
        self.peer = target
        self.call_id = gen_call_id()
        self.local_tag = gen_tag()
        self.remote_tag = ''
        self.call_cseq = 0
        self.invite_uri = f'sip:{target}@{self.sip_host}'
        self.remote_contact = self.invite_uri
        self._invite_auth_tried = False
        self._send_invite(rtp_port)

    def _send_invite(
        self,
        rtp_port: int,
        auth_hdr: str = '',
        auth_header_name: str = 'Authorization',
    ) -> None:
        self.call_cseq += 1
        self.invite_branch = gen_branch()
        sdp = build_pcma_sdp('127.0.0.1', rtp_port)
        lines = [
            f'INVITE {self.invite_uri} SIP/2.0',
            f'Via: SIP/2.0/UDP 127.0.0.1:{self.sip_local_port};rport;branch={self.invite_branch}',
            'Max-Forwards: 70',
            f'From: <sip:{self.sip_user}@{self.sip_host}>;tag={self.local_tag}',
            f'To: <{self.invite_uri}>',
            f'Call-ID: {self.call_id}',
            f'CSeq: {self.call_cseq} INVITE',
            f'Contact: <sip:{self.sip_user}@127.0.0.1:{self.sip_local_port}>',
            'User-Agent: AiPBX-WSS-Voice-Bridge/1.0',
            'Content-Type: application/sdp',
        ]
        if auth_hdr:
            lines.append(f'{auth_header_name}: {auth_hdr}')
        lines.append(f'Content-Length: {len(sdp.encode("utf-8"))}')
        self._sip_send('\r\n'.join(lines) + '\r\n\r\n' + sdp)

    def _send_ack(self, to_hdr: str, branch: Optional[str] = None, cseq: Optional[int] = None) -> None:
        ack_uri = self.remote_contact or self.invite_uri
        ack_branch = branch or gen_branch()
        ack_cseq = cseq if cseq is not None else self.call_cseq
        lines = [
            f'ACK {ack_uri} SIP/2.0',
            f'Via: SIP/2.0/UDP 127.0.0.1:{self.sip_local_port};rport;branch={ack_branch}',
            'Max-Forwards: 70',
            f'From: <sip:{self.sip_user}@{self.sip_host}>;tag={self.local_tag}',
            f'To: {to_hdr}',
            f'Call-ID: {self.call_id}',
            f'CSeq: {ack_cseq} ACK',
            'Content-Length: 0',
        ]
        self._sip_send('\r\n'.join(lines) + '\r\n\r\n')

    def _send_cancel(self) -> None:
        if not self.call_id or not self.invite_branch:
            return
        lines = [
            f'CANCEL {self.invite_uri} SIP/2.0',
            f'Via: SIP/2.0/UDP 127.0.0.1:{self.sip_local_port};rport;branch={self.invite_branch}',
            'Max-Forwards: 70',
            f'From: <sip:{self.sip_user}@{self.sip_host}>;tag={self.local_tag}',
            f'To: <{self.invite_uri}>',
            f'Call-ID: {self.call_id}',
            f'CSeq: {self.call_cseq} CANCEL',
            'Content-Length: 0',
        ]
        self._sip_send('\r\n'.join(lines) + '\r\n\r\n')

    def _send_bye(self) -> None:
        if not self.call_id:
            return
        self.call_cseq += 1
        target_uri = self.remote_contact or self.invite_uri or f'sip:{self.sip_host}'
        to_hdr = self.remote_from_hdr if self.remote_from_hdr else f'<{self.invite_uri}>' + (f';tag={self.remote_tag}' if self.remote_tag else '')
        from_hdr = f'<sip:{self.sip_user}@{self.sip_host}>;tag={self.local_tag}'
        lines = [
            f'BYE {target_uri} SIP/2.0',
            f'Via: SIP/2.0/UDP 127.0.0.1:{self.sip_local_port};rport;branch={gen_branch()}',
            'Max-Forwards: 70',
            f'From: {from_hdr}',
            f'To: {to_hdr}',
            f'Call-ID: {self.call_id}',
            f'CSeq: {self.call_cseq} BYE',
            'Content-Length: 0',
        ]
        self._sip_send('\r\n'.join(lines) + '\r\n\r\n')

    def _send_sip_response(
        self,
        status: int,
        reason: str,
        vias: list[str],
        from_hdr: str,
        to_hdr: str,
        call_id: str,
        cseq_hdr: str,
        body: str = '',
        content_type: str = '',
        add_contact: bool = False,
    ) -> None:
        lines = [f'SIP/2.0 {status} {reason}']
        for v in vias:
            lines.append(f'Via: {v}')
        lines.append(f'From: {from_hdr}')
        lines.append(f'To: {to_hdr}')
        lines.append(f'Call-ID: {call_id}')
        lines.append(f'CSeq: {cseq_hdr}')
        if add_contact:
            lines.append(f'Contact: <sip:{self.sip_user}@127.0.0.1:{self.sip_local_port}>')
        if content_type:
            lines.append(f'Content-Type: {content_type}')
        body_bytes = body.encode('utf-8')
        lines.append(f'Content-Length: {len(body_bytes)}')
        self._sip_send('\r\n'.join(lines) + '\r\n\r\n' + body)

    async def _answer_incoming_call(self) -> None:
        rtp_port = await self._open_rtp()
        sdp = build_pcma_sdp('127.0.0.1', rtp_port)
        to_hdr = self.remote_to_hdr
        if ';tag=' not in to_hdr.lower():
            to_hdr = f'{to_hdr};tag={self.local_tag}'
        self._send_sip_response(
            200, 'OK',
            self.incoming_vias,
            self.remote_from_hdr,
            to_hdr,
            self.call_id,
            self.incoming_cseq,
            body=sdp,
            content_type='application/sdp',
            add_contact=True,
        )
        self.state = 'connected'
        await self.ws.send_json({'type': 'connected', 'peer': self.peer})

    async def _hangup_from_device(self) -> None:
        if self.state == 'ringing_in':
            to_hdr = self.remote_to_hdr
            if ';tag=' not in to_hdr.lower():
                to_hdr = f'{to_hdr};tag={self.local_tag}'
            self._send_sip_response(
                486, 'Busy Here',
                self.incoming_vias,
                self.remote_from_hdr,
                to_hdr,
                self.call_id,
                self.incoming_cseq,
            )
            self._reset_call()
        elif self.state == 'dialing':
            self._send_cancel()
            self.state = 'cancelling'
            self._close_rtp(keep_remote=False)
            if self._cancel_timer is not None:
                self._cancel_timer.cancel()
            try:
                loop = asyncio.get_running_loop()
                self._cancel_timer = loop.call_later(CANCEL_FALLBACK_TIMEOUT_SECS, self._on_cancel_timeout)
            except RuntimeError:
                self._cancel_timer = None
        elif self.state == 'connected':
            self._send_bye()
            self._reset_call()

    def _on_cancel_timeout(self) -> None:
        self._cancel_timer = None
        if self.state == 'cancelling':
            self._reset_call()

    def on_sip_datagram(self, data: bytes, addr: Tuple[str, int]) -> None:
        if addr != (self.sip_host, self.sip_port):
            return
        msg = parse_sip_message(data)
        if not msg:
            return
        if msg['is_response']:
            self._handle_sip_response(msg)
        else:
            self._handle_sip_request(msg)

    def _handle_sip_response(self, msg: dict) -> None:
        status = msg['status']
        cseq_method = msg['cseq_method']
        hdrs = msg['headers']

        if cseq_method == 'REGISTER':
            if status in (401, 407):
                self._reg_auth_attempts += 1
                if self._reg_auth_attempts > 2:
                    was_registered = self.reg_ok and self.state not in ('registering', 'closed') and self._last_reg_expires > 0
                    self.reg_ok = False
                    self.reg_error = f'SIP authentication failed ({status})'
                    self.reg_ready.set()
                    if was_registered:
                        self._spawn_reg_refresh_failure(self.reg_error)
                    return
                auth_header_name = 'Proxy-Authorization' if status == 407 else 'Authorization'
                chal_raw = (
                    hdrs.get('proxy-authenticate') if status == 407 else hdrs.get('www-authenticate')
                ) or hdrs.get('www-authenticate') or hdrs.get('proxy-authenticate') or ''
                chal = parse_digest_challenge(chal_raw)
                auth = build_digest_auth(self.sip_user, self.sip_pass, 'REGISTER', f'sip:{self.sip_host}', chal)
                self._send_register(expires=self._last_reg_expires, auth_hdr=auth, auth_header_name=auth_header_name)
            elif status == 200:
                self._reg_auth_attempts = 0
                if self._last_reg_expires > 0:
                    self.reg_ok = True
                    self.reg_ready.set()
            elif status >= 400:
                was_registered = self.reg_ok and self.state not in ('registering', 'closed') and self._last_reg_expires > 0
                self.reg_ok = False
                self.reg_error = f'SIP REGISTER failed ({status} {msg["reason"]})'
                self.reg_ready.set()
                if was_registered:
                    self._spawn_reg_refresh_failure(self.reg_error)
            return

        if cseq_method == 'INVITE' and self.call_id and hdrs.get('call-id') == self.call_id:
            to_hdr = hdrs.get('to', f'<{self.invite_uri}>')
            if self.state == 'cancelling':
                if status == 200:
                    self.remote_tag = extract_tag(to_hdr)
                    if hdrs.get('contact'):
                        self.remote_contact = extract_uri(hdrs['contact']) or self.remote_contact
                    self._send_ack(to_hdr, cseq=msg['cseq_num'])
                    self._send_bye()
                    self._reset_call()
                elif status >= 400:
                    self._send_ack(to_hdr, branch=self.invite_branch, cseq=msg['cseq_num'])
                    self._reset_call()
                return
            if status in (180, 183):
                if self.state == 'dialing':
                    self._spawn_send({'type': 'ringing', 'to': self.peer})
                return
            if status in (401, 407) and not self._invite_auth_tried and self.state == 'dialing':
                self._invite_auth_tried = True
                self._send_ack(to_hdr, branch=self.invite_branch, cseq=msg['cseq_num'])
                auth_header_name = 'Proxy-Authorization' if status == 407 else 'Authorization'
                chal_raw = (
                    hdrs.get('proxy-authenticate') if status == 407 else hdrs.get('www-authenticate')
                ) or hdrs.get('www-authenticate') or hdrs.get('proxy-authenticate') or ''
                chal = parse_digest_challenge(chal_raw)
                auth = build_digest_auth(self.sip_user, self.sip_pass, 'INVITE', self.invite_uri, chal)
                self._send_invite(self.rtp_local_port, auth_hdr=auth, auth_header_name=auth_header_name)
                return
            if status == 200:
                if self.state == 'connected':
                    self._send_ack(to_hdr, cseq=msg['cseq_num'])
                    return
                if self.state != 'dialing':
                    return
                self.remote_tag = extract_tag(to_hdr)
                if hdrs.get('contact'):
                    self.remote_contact = extract_uri(hdrs['contact']) or self.remote_contact
                sdp_rtp = parse_sdp_rtp(msg['body'])
                if sdp_rtp:
                    self.remote_rtp_addr = sdp_rtp
                self._send_ack(to_hdr, cseq=msg['cseq_num'])
                self.state = 'connected'
                self._spawn_send({'type': 'connected', 'peer': self.peer})
                return
            if status >= 400:
                self._send_ack(to_hdr, branch=self.invite_branch, cseq=msg['cseq_num'])
                if self.state == 'dialing':
                    reason = 'busy' if status == 486 else 'failed'
                    self._reset_call()
                    self._spawn_send({'type': 'hangup', 'reason': reason})
                return

    def _handle_sip_request(self, msg: dict) -> None:
        method = msg['method']
        hdrs = msg['headers']
        vias = msg['vias']
        from_hdr = hdrs.get('from', '')
        to_hdr = hdrs.get('to', '')
        call_id = hdrs.get('call-id', '')
        cseq_hdr = hdrs.get('cseq', '')

        if method in ('OPTIONS', 'NOTIFY'):
            to_resp = to_hdr if ';tag=' in to_hdr.lower() else f'{to_hdr};tag={gen_tag()}'
            self._send_sip_response(200, 'OK', vias, from_hdr, to_resp, call_id, cseq_hdr)
            return

        if method == 'INVITE':
            # Re-INVITE on existing call
            if self.call_id and call_id == self.call_id and self.state == 'connected':
                sdp_rtp = parse_sdp_rtp(msg['body'])
                if sdp_rtp:
                    self.remote_rtp_addr = sdp_rtp
                sdp = build_pcma_sdp('127.0.0.1', self.rtp_local_port)
                to_resp = to_hdr if ';tag=' in to_hdr.lower() else f'{to_hdr};tag={self.local_tag}'
                self._send_sip_response(200, 'OK', vias, from_hdr, to_resp, call_id, cseq_hdr, body=sdp, content_type='application/sdp', add_contact=True)
                return

            # Retransmitted incoming INVITE while ringing_in: resend 180 with existing local_tag
            if self.call_id and call_id == self.call_id and self.state == 'ringing_in':
                to_ring = f'{to_hdr};tag={self.local_tag}' if ';tag=' not in to_hdr.lower() else to_hdr
                self._send_sip_response(180, 'Ringing', vias, from_hdr, to_ring, call_id, cseq_hdr, add_contact=True)
                return

            if self.state != 'idle':
                to_resp = to_hdr if ';tag=' in to_hdr.lower() else f'{to_hdr};tag={gen_tag()}'
                self._send_sip_response(486, 'Busy Here', vias, from_hdr, to_resp, call_id, cseq_hdr)
                return

            caller_num, caller_name = parse_from_caller(from_hdr)
            self.state = 'ringing_in'
            self.peer = caller_num
            self.call_id = call_id
            self.local_tag = gen_tag()
            self.remote_tag = extract_tag(from_hdr)
            self.remote_from_hdr = from_hdr
            self.remote_to_hdr = to_hdr
            self.incoming_vias = list(vias)
            self.incoming_cseq = cseq_hdr
            self.call_cseq = msg['cseq_num']
            if hdrs.get('contact'):
                self.remote_contact = extract_uri(hdrs['contact'])
            sdp_rtp = parse_sdp_rtp(msg['body'])
            if sdp_rtp:
                self.remote_rtp_addr = sdp_rtp

            self._send_sip_response(100, 'Trying', vias, from_hdr, to_hdr, call_id, cseq_hdr)
            to_ring = f'{to_hdr};tag={self.local_tag}' if ';tag=' not in to_hdr.lower() else to_hdr
            self._send_sip_response(180, 'Ringing', vias, from_hdr, to_ring, call_id, cseq_hdr, add_contact=True)
            self._spawn_send({'type': 'incoming', 'from': caller_num, 'name': caller_name})
            return

        if method == 'CANCEL':
            if not self.call_id or call_id != self.call_id:
                to_resp = to_hdr if ';tag=' in to_hdr.lower() else f'{to_hdr};tag={gen_tag()}'
                self._send_sip_response(481, 'Call/Transaction Does Not Exist', vias, from_hdr, to_resp, call_id, cseq_hdr)
                return
            to_resp = to_hdr if ';tag=' in to_hdr.lower() else f'{to_hdr};tag={self.local_tag}'
            self._send_sip_response(200, 'OK', vias, from_hdr, to_resp, call_id, cseq_hdr)
            if self.state == 'ringing_in':
                self._send_sip_response(487, 'Request Terminated', self.incoming_vias, self.remote_from_hdr, to_resp, call_id, self.incoming_cseq)
                self._reset_call()
                self._spawn_send({'type': 'hangup', 'reason': 'remote'})
            return

        if method == 'BYE':
            if not self.call_id or call_id != self.call_id:
                to_resp = to_hdr if ';tag=' in to_hdr.lower() else f'{to_hdr};tag={gen_tag()}'
                self._send_sip_response(481, 'Call/Transaction Does Not Exist', vias, from_hdr, to_resp, call_id, cseq_hdr)
                return
            self._send_sip_response(200, 'OK', vias, from_hdr, to_hdr, call_id, cseq_hdr)
            self._reset_call()
            self._spawn_send({'type': 'hangup', 'reason': 'remote'})
            return

        if method == 'ACK':
            return

    async def cleanup(self) -> None:
        if self.state == 'closed':
            return
        prev_state = self.state
        self.state = 'closed'
        self.reg_ready.set()
        if self._cancel_timer is not None:
            self._cancel_timer.cancel()
            self._cancel_timer = None
        if self._reg_task:
            self._reg_task.cancel()
            self._reg_task = None
        if self._send_task and not self._send_task.done():
            self._send_task.cancel()
        self._send_task = None
        self._send_queue.clear()
        if self._reg_fail_task and not self._reg_fail_task.done():
            try:
                cur = asyncio.current_task()
            except RuntimeError:
                cur = None
            if self._reg_fail_task is not cur:
                self._reg_fail_task.cancel()
        self._reg_fail_task = None
        if prev_state == 'connected':
            self._send_bye()
        elif prev_state == 'dialing':
            self._send_cancel()
        elif prev_state == 'ringing_in':
            to_hdr = self.remote_to_hdr
            if ';tag=' not in to_hdr.lower():
                to_hdr = f'{to_hdr};tag={self.local_tag}'
            self._send_sip_response(486, 'Busy Here', self.incoming_vias, self.remote_from_hdr, to_hdr, self.call_id, self.incoming_cseq)
        self._close_rtp()
        if self.reg_ok and self.sip_transport and not self.sip_transport.is_closing():
            self._send_register(expires=0)
            await asyncio.sleep(0.15)
        if self.sip_transport:
            try:
                self.sip_transport.close()
            except Exception:
                pass
            self.sip_transport = None
        await self.ws.close(1000)
        log(f'ext={self.ext} disconnected (prev_state={prev_state})')


class BridgeServer:
    def __init__(
        self,
        socket_path: Path,
        state_dir: Path,
        api_token: str,
        max_connections: int = MAX_CONNECTIONS,
        max_preauth: int = MAX_PREAUTH,
    ) -> None:
        self.socket_path = socket_path
        self.store = DeviceStore(state_dir)
        self.api_token = api_token
        self.sessions_by_ext: Dict[str, DeviceSession] = {}
        self.active_sessions: set[DeviceSession] = set()
        self._ext_locks: Dict[str, asyncio.Lock] = {}
        self.max_connections = max_connections
        self.max_preauth = max_preauth
        self._active_connections = 0
        self._preauth_connections = 0
        self._preauth_by_ip: Dict[str, int] = {}
        self.server: Optional[asyncio.AbstractServer] = None

    def _ext_lock(self, ext: str) -> asyncio.Lock:
        lock = self._ext_locks.get(ext)
        if lock is None:
            lock = asyncio.Lock()
            self._ext_locks[ext] = lock
        return lock

    def _check_plugin_token(self, headers: dict[str, str]) -> bool:
        if not self.api_token:
            return False
        got = headers.get('x-aipbx-plugin-token', '')
        return bool(got) and hmac.compare_digest(got, self.api_token)

    async def handle_client(self, reader: asyncio.StreamReader, writer: asyncio.StreamWriter) -> None:
        if self._active_connections >= self.max_connections:
            try:
                await send_http_json(writer, 503, {'ok': False, 'error': 'too_many_connections'}, 'Service Unavailable')
            except Exception:
                pass
            try:
                writer.close()
            except Exception:
                pass
            return

        self._active_connections += 1
        try:
            try:
                req = await asyncio.wait_for(read_http_request(reader), timeout=15.0)
            except ValueError as exc:
                try:
                    await send_http_json(writer, 400, {'ok': False, 'error': str(exc)}, 'Bad Request')
                except Exception:
                    pass
                writer.close()
                return

            if req is None:
                writer.close()
                return
            method, path, headers, body = req

            if not self._check_plugin_token(headers):
                await send_http_json(writer, 403, {'ok': False, 'error': 'forbidden'}, 'Forbidden')
                writer.close()
                return

            is_public = headers.get('x-aipbx-public-proxy') == '1'
            conn_tokens = [tok.strip().lower() for tok in headers.get('connection', '').split(',')]
            ws_key = headers.get('sec-websocket-key', '')
            ws_ver = headers.get('sec-websocket-version', '').strip()
            is_ws_upgrade = (
                method == 'GET'
                and path in ('/ws', '/ws/esp')
                and headers.get('upgrade', '').lower() == 'websocket'
                and 'upgrade' in conn_tokens
                and ws_ver == '13'
                and is_valid_ws_key(ws_key)
            )

            if is_ws_upgrade:
                # Reject cross-origin browser WebSocket attempts (CSWSH defense).
                origin = headers.get('origin', '').strip()
                host_hdr = headers.get('host', '').strip().lower()
                if origin:
                    m_orig = re.match(r'^https?://([^/\s]+)', origin, re.I)
                    orig_host = m_orig.group(1).lower() if m_orig else ''
                    if not orig_host or (host_hdr and orig_host != host_hdr):
                        await send_http_json(writer, 403, {'ok': False, 'error': 'origin_not_allowed'}, 'Forbidden')
                        writer.close()
                        return
                await self._handle_ws_session(reader, writer, headers, initial_buf=body)
                return

            if is_public:
                await send_http_json(writer, 404, {'ok': False, 'error': 'not_found'}, 'Not Found')
                writer.close()
                return

            if method == 'GET' and path == '/healthz':
                active_calls = sum(1 for s in self.sessions_by_ext.values() if s.state == 'connected')
                await send_http_json(writer, 200, {
                    'ok': True,
                    'configured_devices': self.store.count(),
                    'connected_devices': len(self.sessions_by_ext),
                    'active_calls': active_calls,
                })
                writer.close()
                return

            if method == 'GET' and path == '/internal/status':
                await send_http_json(writer, 200, {
                    'ok': True,
                    'configured_devices': self.store.count(),
                    'devices': {ext: s.status_dict() for ext, s in self.sessions_by_ext.items()},
                })
                writer.close()
                return

            if method == 'POST' and path == '/internal/sync-devices':
                try:
                    payload = json.loads(body.decode('utf-8') or '{}')
                except Exception:
                    await send_http_json(writer, 400, {'ok': False, 'error': 'invalid_json'}, 'Bad Request')
                    writer.close()
                    return
                if not isinstance(payload, dict):
                    await send_http_json(writer, 400, {'ok': False, 'error': 'payload must be a JSON object'}, 'Bad Request')
                    writer.close()
                    return
                devices = payload.get('devices', [])
                if not isinstance(devices, list):
                    await send_http_json(writer, 400, {'ok': False, 'error': 'devices must be a list'}, 'Bad Request')
                    writer.close()
                    return
                removed_hashes = self.store.replace_all(devices)
                # Disconnect any active sessions whose tokens were revoked
                for sess in list(self.active_sessions):
                    if sess.token_hash in removed_hashes:
                        async with self._ext_lock(sess.ext):
                            if self.sessions_by_ext.get(sess.ext) is sess:
                                self.sessions_by_ext.pop(sess.ext, None)
                            self.active_sessions.discard(sess)
                            await sess.cleanup()
                await send_http_json(writer, 200, {'ok': True, 'configured_devices': self.store.count()})
                writer.close()
                return

            await send_http_json(writer, 404, {'ok': False, 'error': 'not_found'}, 'Not Found')
            writer.close()
        except Exception as exc:
            log(f'Client handler error: {exc}')
            try:
                writer.close()
            except Exception:
                pass
        finally:
            self._active_connections -= 1

    async def _handle_ws_session(
        self,
        reader: asyncio.StreamReader,
        writer: asyncio.StreamWriter,
        headers: dict[str, str],
        initial_buf: bytes = b'',
    ) -> None:
        client_ip = (
            headers.get('x-real-ip')
            or headers.get('x-forwarded-for', '').split(',')[-1]
            or 'unknown'
        ).strip() or 'unknown'
        if self._preauth_connections >= self.max_preauth or self._preauth_by_ip.get(client_ip, 0) >= MAX_PREAUTH_PER_IP:
            try:
                await send_http_json(writer, 503, {'ok': False, 'error': 'too_many_preauth'}, 'Service Unavailable')
            except Exception:
                pass
            writer.close()
            return

        self._preauth_connections += 1
        self._preauth_by_ip[client_ip] = self._preauth_by_ip.get(client_ip, 0) + 1
        preauth_counted = True
        ws = WebSocketConnection(reader, writer, initial_buf=initial_buf)
        session: Optional[DeviceSession] = None
        try:
            await ws.accept(headers['sec-websocket-key'])

            header_bearer = ''
            auth_h = headers.get('authorization', '')
            if auth_h.lower().startswith('bearer '):
                header_bearer = auth_h[7:].strip()

            # 1. Wait for mandatory first text frame: {"type":"auth","token":...}
            frame = await asyncio.wait_for(ws.recv(max_frame_bytes=AUTH_MAX_FRAME_BYTES), timeout=AUTH_TIMEOUT_SECS)
            if not frame or frame[0] != OP_TEXT:
                await ws.send_json({'type': 'error', 'code': 'auth_failed', 'message': 'Auth frame required'})
                await ws.close(4001, 'Auth required')
                return

            auth_msg = json.loads(frame[1].decode('utf-8'))
            if not isinstance(auth_msg, dict) or auth_msg.get('type') != 'auth':
                await ws.send_json({'type': 'error', 'code': 'auth_failed', 'message': 'Expected auth message'})
                await ws.close(4001, 'Expected auth')
                return

            raw_token = str(auth_msg.get('token') or header_bearer or '').strip()
            device = self.store.authenticate(raw_token)
            if device is None:
                await ws.send_json({'type': 'error', 'code': 'auth_failed', 'message': 'Invalid token'})
                await ws.close(4001, 'Invalid token')
                return

            req_ext = str(auth_msg.get('ext', '')).strip()
            if req_ext and req_ext != device['ext']:
                await ws.send_json({'type': 'error', 'code': 'auth_failed', 'message': 'Extension mismatch'})
                await ws.close(4003, 'Extension mismatch')
                return

            fw = str(auth_msg.get('fw', 'wss-thin-client'))[:64]

            # Authenticated: release pre-auth slot before entering per-extension lock / SIP registration
            self._preauth_connections -= 1
            if self._preauth_by_ip.get(client_ip, 0) <= 1:
                self._preauth_by_ip.pop(client_ip, None)
            else:
                self._preauth_by_ip[client_ip] -= 1
            preauth_counted = False

            locked_ext = device['ext']
            async with self._ext_lock(locked_ext):
                # Replace any stale connection for the same extension
                prev = self.sessions_by_ext.pop(locked_ext, None)
                if prev is not None:
                    self.active_sessions.discard(prev)
                    await prev.cleanup()

                # Re-verify token after yielding during prev.cleanup() in case it was revoked
                device = self.store.authenticate(raw_token)
                if device is None:
                    await ws.send_json({'type': 'error', 'code': 'auth_failed', 'message': 'Token revoked'})
                    await ws.close(4001, 'Token revoked')
                    return
                if device['ext'] != locked_ext or (req_ext and req_ext != device['ext']):
                    await ws.send_json({'type': 'error', 'code': 'auth_failed', 'message': 'Extension mismatch'})
                    await ws.close(4003, 'Extension mismatch')
                    return

                session = DeviceSession(ws, device, fw, self)
                self.sessions_by_ext[locked_ext] = session
                self.active_sessions.add(session)

            if not await session.start():
                if not ws.closed:
                    await ws.send_json({'type': 'error', 'code': 'sip_reg_failed', 'message': session.reg_error or 'Registration failed'})
                    await ws.close(4003, 'SIP reg failed')
                return

            # 2. Main WS message loop
            while not ws.closed:
                try:
                    item = await asyncio.wait_for(ws.recv(), timeout=WS_IDLE_TIMEOUT_SECS)
                except asyncio.TimeoutError:
                    log(f'ext={session.ext} idle timeout ({WS_IDLE_TIMEOUT_SECS}s)')
                    break
                if item is None:
                    break
                opcode, payload = item
                if opcode == OP_BINARY:
                    session.handle_ws_binary(payload)
                elif opcode == OP_TEXT:
                    try:
                        jmsg = json.loads(payload.decode('utf-8'))
                    except Exception:
                        continue
                    if isinstance(jmsg, dict):
                        await session.handle_ws_json(jmsg)
        except asyncio.TimeoutError:
            await ws.close(4001, 'Auth timeout')
        except Exception as exc:
            log(f'WS session error: {exc}')
        finally:
            if preauth_counted:
                self._preauth_connections -= 1
                if self._preauth_by_ip.get(client_ip, 0) <= 1:
                    self._preauth_by_ip.pop(client_ip, None)
                else:
                    self._preauth_by_ip[client_ip] -= 1
            if session is not None:
                async with self._ext_lock(session.ext):
                    if self.sessions_by_ext.get(session.ext) is session:
                        self.sessions_by_ext.pop(session.ext, None)
                    self.active_sessions.discard(session)
                    await session.cleanup()
            else:
                await ws.close(1000)

    async def run(self) -> None:
        self.socket_path.parent.mkdir(parents=True, exist_ok=True)
        if self.socket_path.exists():
            self.socket_path.unlink()

        old_umask = os.umask(0o117)
        try:
            self.server = await asyncio.start_unix_server(self.handle_client, path=str(self.socket_path))
        finally:
            os.umask(old_umask)
        os.chmod(self.socket_path, 0o660)
        log(f'Listening on unix:{self.socket_path} (configured_devices={self.store.count()})')

        stop_ev = asyncio.Event()
        loop = asyncio.get_running_loop()
        for sig in (signal.SIGTERM, signal.SIGINT):
            loop.add_signal_handler(sig, stop_ev.set)

        await stop_ev.wait()
        log('Shutting down...')
        all_sessions = list(self.active_sessions | set(self.sessions_by_ext.values()))
        self.active_sessions.clear()
        self.sessions_by_ext.clear()
        for sess in all_sessions:
            await sess.cleanup()
        if self.server:
            self.server.close()
            await self.server.wait_closed()
        if self.socket_path.exists():
            try:
                self.socket_path.unlink()
            except OSError:
                pass


def main() -> int:
    sock = Path(os.environ.get('AIPBX_PLUGIN_SOCKET', '/run/aipbx-plugins/wss-voice-bridge/plugin.sock'))
    state = Path(os.environ.get('AIPBX_PLUGIN_STATE_DIR', '/var/lib/aipbx-plugins/wss-voice-bridge'))
    token = load_api_token()
    if not token:
        log('FATAL: Missing plugin API token; refusing to start.')
        return 1
    bridge = BridgeServer(sock, state, token)
    asyncio.run(bridge.run())
    return 0


if __name__ == '__main__':
    sys.exit(main())
