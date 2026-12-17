"""Zero-dependency RFC 6455 WebSocket & HTTP/1.1 framing over asyncio streams."""

from __future__ import annotations

import asyncio
import base64
import hashlib
import json
import struct
from typing import Optional, Tuple

WS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11'

OP_CONT = 0x0
OP_TEXT = 0x1
OP_BINARY = 0x2
OP_CLOSE = 0x8
OP_PING = 0x9
OP_PONG = 0xA


async def read_http_request(
    reader: asyncio.StreamReader,
    max_header_bytes: int = 32768,
    max_body_bytes: int = 1048576,
) -> Optional[Tuple[str, str, dict[str, str], bytes]]:
    """Read a single HTTP/1.1 request. Returns (method, path, headers_lower, body) or None on EOF."""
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

    content_len = int(headers.get('content-length', '0') or '0')
    if content_len < 0 or content_len > max_body_bytes:
        raise ValueError('Invalid Content-Length')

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

    def __init__(self, reader: asyncio.StreamReader, writer: asyncio.StreamWriter) -> None:
        self.reader = reader
        self.writer = writer
        self.closed = False

    async def accept(self, sec_ws_key: str) -> None:
        accept = ws_accept_key(sec_ws_key)
        resp = (
            'HTTP/1.1 101 Switching Protocols\r\n'
            'Upgrade: websocket\r\n'
            'Connection: Upgrade\r\n'
            f'Sec-WebSocket-Accept: {accept}\r\n\r\n'
        ).encode('ascii')
        self.writer.write(resp)
        await self.writer.drain()

    async def send_text(self, text: str) -> None:
        if self.closed:
            return
        self.writer.write(encode_ws_frame(OP_TEXT, text.encode('utf-8')))
        await self.writer.drain()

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
        self.writer.write(encode_ws_frame(OP_BINARY, data))

    async def send_pong(self, payload: bytes = b'') -> None:
        if self.closed:
            return
        self.writer.write(encode_ws_frame(OP_PONG, payload[:125]))
        await self.writer.drain()

    async def close(self, code: int = 1000, reason: str = '') -> None:
        if self.closed:
            return
        self.closed = True
        try:
            payload = struct.pack('!H', code) + reason.encode('utf-8')[:120]
            self.writer.write(encode_ws_frame(OP_CLOSE, payload))
            await self.writer.drain()
        except Exception:
            pass
        try:
            self.writer.close()
        except Exception:
            pass

    async def recv(self, max_frame_bytes: int = 65536) -> Optional[Tuple[int, bytes]]:
        """Read next complete WebSocket message (handling fragmentation & control frames)."""
        frag_opcode: Optional[int] = None
        frag_buf = bytearray()

        while True:
            try:
                hdr = await self.reader.readexactly(2)
            except (asyncio.IncompleteReadError, ConnectionError, OSError):
                self.closed = True
                return None

            b1, b2 = hdr[0], hdr[1]
            fin = bool(b1 & 0x80)
            opcode = b1 & 0x0F
            masked = bool(b2 & 0x80)
            length = b2 & 0x7F

            if length == 126:
                length = struct.unpack('!H', await self.reader.readexactly(2))[0]
            elif length == 127:
                length = struct.unpack('!Q', await self.reader.readexactly(8))[0]

            if length > max_frame_bytes:
                await self.close(1009, 'Message too big')
                return None

            mask_key = await self.reader.readexactly(4) if masked else b''
            payload = await self.reader.readexactly(length) if length else b''

            if masked and length:
                payload = bytes(b ^ mask_key[i & 3] for i, b in enumerate(payload))

            if opcode == OP_PING:
                await self.send_pong(payload)
                continue
            if opcode == OP_PONG:
                continue
            if opcode == OP_CLOSE:
                await self.close(1000)
                return None

            if opcode == OP_CONT:
                if frag_opcode is None:
                    await self.close(1002, 'Unexpected continuation')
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
                    return out_op, out_data
            else:
                if fin:
                    return opcode, payload
                frag_opcode = opcode
                frag_buf = bytearray(payload)
