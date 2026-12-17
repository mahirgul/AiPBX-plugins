#!/usr/bin/env python3
"""Unit tests for esp-wss-bridge (WS framing, SIP Digest, RTP PCMA, DeviceStore, Unix-socket WS flow)."""

from __future__ import annotations

import asyncio
import base64
import hashlib
import json
import os
from pathlib import Path
import struct
import sys
import tempfile
import unittest

SERVICE_DIR = Path(__file__).resolve().parent.parent / 'service'
sys.path.insert(0, str(SERVICE_DIR))

import bridge  # noqa: E402
import sip_rtp  # noqa: E402
import ws_proto  # noqa: E402


def encode_client_ws_frame(opcode: int, payload: bytes) -> bytes:
    mask = b'\x12\x34\x56\x78'
    hdr = bytearray([0x80 | (opcode & 0x0F)])
    n = len(payload)
    if n < 126:
        hdr.append(0x80 | n)
    elif n < 65536:
        hdr.append(0x80 | 126)
        hdr.extend(struct.pack('!H', n))
    else:
        hdr.append(0x80 | 127)
        hdr.extend(struct.pack('!Q', n))
    masked = bytes(b ^ mask[i & 3] for i, b in enumerate(payload))
    return bytes(hdr) + mask + masked


class EspWssBridgeUnitTest(unittest.TestCase):
    def test_rtp_pcma_roundtrip(self):
        pcma = bytes([0xD5] * 160)
        pkt = sip_rtp.build_rtp_packet(pcma, seq=42, timestamp=320, ssrc=0x11223344)
        self.assertEqual(len(pkt), 172)
        extracted = sip_rtp.extract_rtp_pcma(pkt)
        self.assertEqual(extracted, pcma)

        # Non-PCMA payload type must be ignored
        pcmu_pkt = sip_rtp.build_rtp_packet(pcma, seq=1, timestamp=160, ssrc=1, pt=0)
        self.assertIsNone(sip_rtp.extract_rtp_pcma(pcmu_pkt))

    def test_sip_digest_and_sdp_parsing(self):
        chal = sip_rtp.parse_digest_challenge('Digest realm="asterisk", nonce="abc123", qop="auth", algorithm=MD5')
        auth = sip_rtp.build_digest_auth('973044', 'secret', 'REGISTER', 'sip:127.0.0.1', chal)
        self.assertIn('username="973044"', auth)
        self.assertIn('realm="asterisk"', auth)
        self.assertIn('qop=auth', auth)

        sdp = sip_rtp.build_pcma_sdp('127.0.0.1', 14000)
        self.assertEqual(sip_rtp.parse_sdp_rtp(sdp), ('127.0.0.1', 14000))

        num, name = sip_rtp.parse_from_caller('"Reception" <sip:19000@127.0.0.1>;tag=xyz')
        self.assertEqual((num, name), ('19000', 'Reception'))

    def test_device_store_auth_and_revocation(self):
        with tempfile.TemporaryDirectory() as tmp:
            store = bridge.DeviceStore(Path(tmp))
            raw_tok = 'a' * 48
            removed = store.replace_all([{
                'token_hash': hashlib.sha256(raw_tok.encode()).hexdigest(),
                'ext': '973044',
                'sip_user': '973044',
                'sip_pass': 'pw123',
                'enabled': True,
            }])
            self.assertEqual(removed, set())
            dev = store.authenticate(raw_tok)
            self.assertIsNotNone(dev)
            self.assertEqual(dev['ext'], '973044')
            self.assertIsNone(store.authenticate('wrong'))

            # Revoke
            removed2 = store.replace_all([])
            self.assertEqual(len(removed2), 1)
            self.assertIsNone(store.authenticate(raw_tok))

    def test_unix_socket_internal_api_and_ws_auth_reject(self):
        async def run():
            with tempfile.TemporaryDirectory() as tmp:
                sock = Path(tmp) / 'plugin.sock'
                state = Path(tmp) / 'state'
                api_tok = 't' * 40
                srv = bridge.BridgeServer(sock, state, api_tok)
                srv.server = await asyncio.start_unix_server(srv.handle_client, path=str(sock))
                try:
                    # 1. /healthz with valid internal token
                    r, w = await asyncio.open_unix_connection(str(sock))
                    w.write(
                        f'GET /healthz HTTP/1.1\r\nHost: localhost\r\nX-AiPBX-Plugin-Token: {api_tok}\r\n\r\n'.encode()
                    )
                    await w.drain()
                    resp = await r.read()
                    w.close()
                    self.assertIn(b'200 OK', resp)
                    self.assertIn(b'"ok":true', resp)

                    # 2. /healthz blocked when X-AiPBX-Public-Proxy: 1
                    r, w = await asyncio.open_unix_connection(str(sock))
                    w.write(
                        f'GET /healthz HTTP/1.1\r\nHost: localhost\r\nX-AiPBX-Plugin-Token: {api_tok}\r\nX-AiPBX-Public-Proxy: 1\r\n\r\n'.encode()
                    )
                    await w.drain()
                    resp = await r.read()
                    w.close()
                    self.assertIn(b'404 Not Found', resp)

                    # 3. WS /ws invalid token returns auth_failed JSON
                    r, w = await asyncio.open_unix_connection(str(sock))
                    ws_key = base64.b64encode(os.urandom(16)).decode()
                    w.write((
                        'GET /ws HTTP/1.1\r\n'
                        'Host: localhost\r\n'
                        'Upgrade: websocket\r\n'
                        'Connection: Upgrade\r\n'
                        f'Sec-WebSocket-Key: {ws_key}\r\n'
                        'Sec-WebSocket-Version: 13\r\n'
                        f'X-AiPBX-Plugin-Token: {api_tok}\r\n'
                        'X-AiPBX-Public-Proxy: 1\r\n\r\n'
                    ).encode())
                    await w.drain()
                    handshake = await r.readuntil(b'\r\n\r\n')
                    self.assertIn(b'101 Switching Protocols', handshake)

                    w.write(encode_client_ws_frame(ws_proto.OP_TEXT, json.dumps({'type': 'auth', 'token': 'bad'}).encode()))
                    await w.drain()
                    hdr = await r.readexactly(2)
                    plen = hdr[1] & 0x7F
                    body = await r.readexactly(plen)
                    data = json.loads(body.decode())
                    self.assertEqual(data['type'], 'error')
                    self.assertEqual(data['code'], 'auth_failed')
                    w.close()
                finally:
                    srv.server.close()
                    await srv.server.wait_closed()

        asyncio.run(run())


if __name__ == '__main__':
    unittest.main()
