"""Zero-dependency RFC 6455 WebSocket & HTTP/1.1 framing over asyncio streams."""

from __future__ import annotations

import asyncio
import base64
import hashlib
import json
import struct
import sys
import time
from typing import Optional, Tuple

WS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11'

OP_CONT = 0x0
OP_TEXT = 0x1
OP_BINARY = 0x2
OP_CLOSE = 0x8
OP_PING = 0x9
OP_PONG = 0xA

VALID_OPCODES = frozenset((OP_CONT, OP_TEXT, OP_BINARY, OP_CLOSE, OP_PING, OP_PONG))
DEFAULT_MAX_PINGS_PER_WINDOW = 20
DEFAULT_PING_WINDOW_SECS = 10.0


def unmask_payload(payload: bytes, mask_key: bytes) -> bytes:
    """Fast RFC 6455 XOR unmasking using big-integer C-level XOR."""
    n = len(payload)
    if n == 0:
        return b''
    full_mask = (mask_key * ((n + 3) // 4))[:n]
    order = sys.byteorder
    unmasked = int.from_bytes(payload, order) ^ int.from_bytes(full_mask, order)
    return unmasked.to_bytes(n, order)


async def read_http_request(
    reader: asyncio.StreamReader,
    max_header_bytes: int = 32768,
    max_body_bytes: int = 1048576,
    allow_body: bool = True,
) -> Optional[Tuple[str, str, dict[str, str], bytes]]:
    """Read a single HTTP/1.1 request. Returns (method, path, headers_lower, body) or None on EOF.

    For upgrade requests (Content-Length == 0), any pipelined trailing bytes after CRLFCRLF
    are returned in the 4th element so the WebSocket layer can consume them without data loss.
    """
    raw = bytearray()
    while b'\r\n\r\n' not in raw:
        chunk = await reader.read(4096)
        if not chunk:
            return None
        raw.extend(chunk)
        if len(raw) > max_header_bytes:
            raise ValueError('HTTP headers too large')

    head_bytes, rest = bytes(raw).split(b'\r\n\r\n', 1)
    lines = head_bytes.decode('latin-1').split('\r\n')
    if not lines or not lines[0]:
        return None
    parts = lines[0].split(' ', 2)
    if len(parts) < 2:
        raise ValueError('Malformed HTTP request line')
    method = parts[0].upper()
    path = parts[1].split('?', 1)[0]

    headers: dict[str, str] = {}
    for line in lines[1:]:
        if ':' in line:
            k, v = line.split(':', 1)
            headers[k.strip().lower()] = v.strip()

    raw_cl = headers.get('content-length', '0') or '0'
    try:
        content_len = int(raw_cl)
    except ValueError:
        raise ValueError('Invalid Content-Length')
    if content_len < 0 or content_len > max_body_bytes:
        raise ValueError('Invalid Content-Length')

    if (not allow_body or headers.get('x-aipbx-public-proxy') == '1') and (
        content_len > 0 or 'transfer-encoding' in headers
    ):
        raise ValueError('Request body not allowed')

    if content_len == 0 and headers.get('upgrade', '').lower() == 'websocket':
        return method, path, headers, rest

    body = bytearray(rest)
    while len(body) < content_len:
        chunk = await reader.read(min(65536, content_len - len(body)))
        if not chunk:
            break
        body.extend(chunk)

    return method, path, headers, bytes(body[:content_len])


async def send_http_json(
    writer: asyncio.StreamWriter,
    status: int,
    payload: dict,
    reason: str = 'OK',
) -> None:
    body = json.dumps(payload, separators=(',', ':')).encode('utf-8')
    resp = (
        f'HTTP/1.1 {status} {reason}\r\n'
        'Content-Type: application/json\r\n'
        f'Content-Length: {len(body)}\r\n'
        'Connection: close\r\n\r\n'
    ).encode('ascii') + body
    writer.write(resp)
    await writer.drain()


def is_valid_ws_key(sec_ws_key: str) -> bool:
    key = sec_ws_key.strip()
    if not key or len(key) > 64:
        return False
    try:
        raw = base64.b64decode(key.encode('ascii'), validate=True)
    except Exception:
        return False
    return len(raw) == 16


def ws_accept_key(sec_ws_key: str) -> str:
    digest = hashlib.sha1((sec_ws_key.strip() + WS_GUID).encode('ascii')).digest()
    return base64.b64encode(digest).decode('ascii')


def encode_ws_frame(opcode: int, payload: bytes) -> bytes:
    """Encode a server->client (unmasked) RFC 6455 frame."""
    header = bytearray([0x80 | (opcode & 0x0F)])
    length = len(payload)
    if length < 126:
        header.append(length)
    elif length < 65536:
        header.append(126)
        header.extend(struct.pack('!H', length))
    else:
        header.append(127)
        header.extend(struct.pack('!Q', length))
    return bytes(header) + payload


class WebSocketConnection:
    """Lightweight RFC 6455 server-side connection over asyncio streams."""

    def __init__(
        self,
        reader: asyncio.StreamReader,
        writer: asyncio.StreamWriter,
        max_pings_per_window: int = DEFAULT_MAX_PINGS_PER_WINDOW,
        ping_window_secs: float = DEFAULT_PING_WINDOW_SECS,
        initial_buf: bytes = b'',
    ) -> None:
        self.reader = reader
        self.writer = writer
        self.closed = False
        self._write_lock = asyncio.Lock()
        self._max_pings_per_window = max_pings_per_window
        self._ping_window_secs = ping_window_secs
        self._ping_window_start = 0.0
        self._ping_count = 0
        self._initial_buf = bytearray(initial_buf)

    async def accept(self, sec_ws_key: str) -> None:
        accept = ws_accept_key(sec_ws_key)
        resp = (
            'HTTP/1.1 101 Switching Protocols\r\n'
            'Upgrade: websocket\r\n'
            'Connection: Upgrade\r\n'
            f'Sec-WebSocket-Accept: {accept}\r\n\r\n'
        ).encode('ascii')
        async with self._write_lock:
            self.writer.write(resp)
            await self.writer.drain()

    async def send_text(self, text: str) -> None:
        async with self._write_lock:
            if self.closed or self.writer.is_closing():
                return
            try:
                self.writer.write(encode_ws_frame(OP_TEXT, text.encode('utf-8')))
                await self.writer.drain()
            except (ConnectionError, OSError):
                self.closed = True

    async def send_json(self, obj: dict) -> None:
        await self.send_text(json.dumps(obj, separators=(',', ':')))

    def send_binary_nowait(self, data: bytes) -> None:
        """Non-blocking binary send for real-time 20 ms audio frames."""
        if self.closed or self.writer.is_closing():
            return
        # Drop frame if write buffer is backed up (>32 KB ~= 4 seconds of PCMA)
        transport = self.writer.transport
        if transport is not None and transport.get_write_buffer_size() > 32768:
            return
        try:
            self.writer.write(encode_ws_frame(OP_BINARY, data))
        except (ConnectionError, OSError):
            self.closed = True

    async def send_pong(self, payload: bytes = b'') -> None:
        async with self._write_lock:
            if self.closed or self.writer.is_closing():
                return
            try:
                self.writer.write(encode_ws_frame(OP_PONG, payload[:125]))
                await self.writer.drain()
            except (ConnectionError, OSError):
                self.closed = True

    async def close(self, code: int = 1000, reason: str = '') -> None:
        async with self._write_lock:
            if self.closed:
                return
            self.closed = True
            try:
                if not self.writer.is_closing():
                    payload = struct.pack('!H', code) + reason.encode('utf-8')[:120]
                    self.writer.write(encode_ws_frame(OP_CLOSE, payload))
                    await self.writer.drain()
            except (ConnectionError, OSError, Exception):
                pass
            try:
                self.writer.close()
            except Exception:
                pass

    async def _read_exact(self, n: int) -> Optional[bytes]:
        if self._initial_buf:
            if len(self._initial_buf) >= n:
                out = bytes(self._initial_buf[:n])
                del self._initial_buf[:n]
                return out
            prefix = bytes(self._initial_buf)
            self._initial_buf.clear()
            need = n - len(prefix)
            try:
                tail = await self.reader.readexactly(need)
            except (asyncio.IncompleteReadError, ConnectionError, OSError):
                self.closed = True
                return None
            return prefix + tail
        try:
            return await self.reader.readexactly(n)
        except (asyncio.IncompleteReadError, ConnectionError, OSError):
            self.closed = True
            return None

    def _allow_ping(self) -> bool:
        now = time.monotonic()
        if now - self._ping_window_start >= self._ping_window_secs:
            self._ping_window_start = now
            self._ping_count = 0
        self._ping_count += 1
        return self._ping_count <= self._max_pings_per_window

    async def recv(self, max_frame_bytes: int = 65536, max_fragments: int = 16) -> Optional[Tuple[int, bytes]]:
        """Read next complete WebSocket message (handling fragmentation & control frames)."""
        frag_opcode: Optional[int] = None
        frag_buf = bytearray()
        frag_count = 0

        while True:
            hdr = await self._read_exact(2)
            if hdr is None:
                return None

            b1, b2 = hdr[0], hdr[1]
            fin = bool(b1 & 0x80)
            rsv = b1 & 0x70
            opcode = b1 & 0x0F
            masked = bool(b2 & 0x80)
            length = b2 & 0x7F

            if rsv != 0:
                await self.close(1002, 'Non-zero RSV bits')
                return None

            if opcode not in VALID_OPCODES:
                await self.close(1002, 'Reserved opcode')
                return None

            if not masked:
                await self.close(1002, 'Unmasked client frame')
                return None

            if opcode >= 0x8 and (not fin or length > 125):
                await self.close(1002, 'Invalid control frame')
                return None

            if length == 126:
                ext = await self._read_exact(2)
                if ext is None:
                    return None
                length = struct.unpack('!H', ext)[0]
            elif length == 127:
                ext = await self._read_exact(8)
                if ext is None:
                    return None
                length = struct.unpack('!Q', ext)[0]

            if length > max_frame_bytes:
                await self.close(1009, 'Message too big')
                return None

            mask_key = await self._read_exact(4)
            if mask_key is None:
                return None

            if length:
                raw_payload = await self._read_exact(length)
                if raw_payload is None:
                    return None
                payload = unmask_payload(raw_payload, mask_key)
            else:
                payload = b''

            if opcode == OP_PING:
                if not self._allow_ping():
                    await self.close(1008, 'Ping rate limit exceeded')
                    return None
                await self.send_pong(payload)
                continue
            if opcode == OP_PONG:
                if not self._allow_ping():
                    await self.close(1008, 'Control frame rate limit exceeded')
                    return None
                continue
            if opcode == OP_CLOSE:
                await self.close(1000)
                return None

            if opcode == OP_CONT:
                if frag_opcode is None:
                    await self.close(1002, 'Unexpected continuation')
                    return None
                frag_count += 1
                if frag_count > max_fragments:
                    await self.close(1009, 'Too many fragments')
                    return None
                frag_buf.extend(payload)
                if len(frag_buf) > max_frame_bytes:
                    await self.close(1009, 'Message too big')
                    return None
                if fin:
                    out_op = frag_opcode
                    out_data = bytes(frag_buf)
                    frag_opcode = None
                    frag_buf.clear()
                    frag_count = 0
                    return out_op, out_data
            else:
                if frag_opcode is not None:
                    await self.close(1002, 'Interleaved data frame')
                    return None
                if fin:
                    return opcode, payload
                frag_opcode = opcode
                frag_buf = bytearray(payload)
                frag_count = 1
