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


def encode_client_ws_frame(
    opcode: int,
    payload: bytes,
    *,
    fin: bool = True,
    rsv: int = 0,
    masked: bool = True,
    mask: bytes = b'\x12\x34\x56\x78',
) -> bytes:
    b1 = (0x80 if fin else 0x00) | (rsv & 0x70) | (opcode & 0x0F)
    hdr = bytearray([b1])
    n = len(payload)
    mask_bit = 0x80 if masked else 0x00
    if n < 126:
        hdr.append(mask_bit | n)
    elif n < 65536:
        hdr.append(mask_bit | 126)
        hdr.extend(struct.pack('!H', n))
    else:
        hdr.append(mask_bit | 127)
        hdr.extend(struct.pack('!Q', n))
    if masked:
        body = bytes(b ^ mask[i & 3] for i, b in enumerate(payload))
        return bytes(hdr) + mask + body
    return bytes(hdr) + payload


async def read_server_ws_frame(reader: asyncio.StreamReader) -> tuple[int, bytes]:
    hdr = await reader.readexactly(2)
    opcode = hdr[0] & 0x0F
    length = hdr[1] & 0x7F
    if length == 126:
        length = struct.unpack('!H', await reader.readexactly(2))[0]
    elif length == 127:
        length = struct.unpack('!Q', await reader.readexactly(8))[0]
    payload = await reader.readexactly(length) if length else b''
    return opcode, payload


class _FakeTransport:
    def __init__(self) -> None:
        self.sent: list[tuple[bytes, tuple[str, int]]] = []
        self._closing = False

    def sendto(self, data: bytes, addr: tuple[str, int]) -> None:
        self.sent.append((data, addr))

    def is_closing(self) -> bool:
        return self._closing

    def close(self) -> None:
        self._closing = True


class _FakeWs:
    def __init__(self) -> None:
        self.closed = False
        self.close_code: int | None = None
        self.sent_json: list[dict] = []

    async def send_json(self, obj: dict) -> None:
        self.sent_json.append(obj)

    async def close(self, code: int = 1000, reason: str = '') -> None:
        self.closed = True
        self.close_code = code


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

    def test_sdp_multimedia_and_hold_parsing(self):
        # Video c= line must not overwrite audio IP
        multi_sdp = (
            'v=0\r\n'
            'o=- 1 1 IN IP4 127.0.0.1\r\n'
            's=Test\r\n'
            'c=IN IP4 127.0.0.1\r\n'
            't=0 0\r\n'
            'm=audio 14000 RTP/AVP 8\r\n'
            'a=rtpmap:8 PCMA/8000\r\n'
            'm=video 16000 RTP/AVP 96\r\n'
            'c=IN IP4 10.9.9.9\r\n'
        )
        self.assertEqual(sip_rtp.parse_sdp_rtp(multi_sdp), ('127.0.0.1', 14000))

        # Audio-level c= overrides session c= and ignores subsequent video c=
        audio_override_sdp = (
            'v=0\r\n'
            'c=IN IP4 10.0.0.1\r\n'
            'm=audio 14200 RTP/AVP 8\r\n'
            'c=IN IP4 127.0.0.1\r\n'
            'm=video 16200 RTP/AVP 96\r\n'
            'c=IN IP4 10.0.0.2\r\n'
        )
        self.assertEqual(sip_rtp.parse_sdp_rtp(audio_override_sdp), ('127.0.0.1', 14200))

        # Hold SDP (0.0.0.0) must be ignored
        hold_sdp = (
            'v=0\r\n'
            'c=IN IP4 0.0.0.0\r\n'
            'm=audio 14000 RTP/AVP 8\r\n'
        )
        self.assertIsNone(sip_rtp.parse_sdp_rtp(hold_sdp))

    def test_fail_closed_empty_token_and_public_body_rejection(self):
        # main() refuses to start when no token is configured
        old_cred = os.environ.pop('CREDENTIALS_DIRECTORY', None)
        old_tok = os.environ.pop('AIPBX_PLUGIN_TOKEN', None)
        try:
            self.assertEqual(bridge.main(), 1)
        finally:
            if old_cred is not None:
                os.environ['CREDENTIALS_DIRECTORY'] = old_cred
            if old_tok is not None:
                os.environ['AIPBX_PLUGIN_TOKEN'] = old_tok

        async def run():
            with tempfile.TemporaryDirectory() as tmp:
                sock_empty = Path(tmp) / 'empty.sock'
                srv_empty = bridge.BridgeServer(sock_empty, Path(tmp) / 'st1', '')
                self.assertFalse(srv_empty._check_plugin_token({}))
                self.assertFalse(srv_empty._check_plugin_token({'x-aipbx-plugin-token': ''}))
                srv_empty.server = await asyncio.start_unix_server(srv_empty.handle_client, path=str(sock_empty))
                try:
                    r, w = await asyncio.open_unix_connection(str(sock_empty))
                    w.write(b'GET /healthz HTTP/1.1\r\nHost: localhost\r\n\r\n')
                    await w.drain()
                    resp = await r.read()
                    w.close()
                    self.assertIn(b'403 Forbidden', resp)
                finally:
                    srv_empty.server.close()
                    await srv_empty.server.wait_closed()

                # Public POST with Content-Length > 0 rejected immediately BEFORE reading body
                sock_pub = Path(tmp) / 'pub.sock'
                api_tok = 'p' * 40
                srv_pub = bridge.BridgeServer(sock_pub, Path(tmp) / 'st2', api_tok)
                srv_pub.server = await asyncio.start_unix_server(srv_pub.handle_client, path=str(sock_pub))
                try:
                    r, w = await asyncio.open_unix_connection(str(sock_pub))
                    # Deliberately do NOT send the 500000-byte body; must reject immediately
                    w.write((
                        'POST /ws HTTP/1.1\r\n'
                        'Host: localhost\r\n'
                        f'X-AiPBX-Plugin-Token: {api_tok}\r\n'
                        'X-AiPBX-Public-Proxy: 1\r\n'
                        'Content-Length: 500000\r\n\r\n'
                    ).encode())
                    await w.drain()
                    resp = await asyncio.wait_for(r.read(), timeout=2.0)
                    w.close()
                    self.assertIn(b'400 Bad Request', resp)
                finally:
                    srv_pub.server.close()
                    await srv_pub.server.wait_closed()

                # Direct read_http_request(allow_body=False) rejects Content-Length > 0 before reading body
                sr = asyncio.StreamReader()
                sr.feed_data(b'POST /x HTTP/1.1\r\nContent-Length: 99999\r\n\r\n')
                with self.assertRaises(ValueError):
                    await ws_proto.read_http_request(sr, allow_body=False)

        asyncio.run(run())

    def test_ws_rfc6455_validation_unmask_and_ping_ratelimit(self):
        # Fast XOR unmasking matches reference byte-by-byte XOR
        mask = b'\xDE\xAD\xBE\xEF'
        for n in (0, 1, 2, 3, 4, 5, 160, 1025):
            raw = bytes((i * 37) & 0xFF for i in range(n))
            ref = bytes(b ^ mask[i & 3] for i, b in enumerate(raw))
            self.assertEqual(ws_proto.unmask_payload(raw, mask), ref)

        async def run():
            with tempfile.TemporaryDirectory() as tmp:
                sock = Path(tmp) / 'ws.sock'
                api_tok = 'w' * 40
                srv = bridge.BridgeServer(sock, Path(tmp) / 'state', api_tok)
                srv.server = await asyncio.start_unix_server(srv.handle_client, path=str(sock))

                async def open_ws():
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
                    return r, w

                try:
                    # 1. Unmasked client frame -> close 1002
                    r, w = await open_ws()
                    w.write(encode_client_ws_frame(ws_proto.OP_TEXT, b'hi', masked=False))
                    await w.drain()
                    op, payload = await asyncio.wait_for(read_server_ws_frame(r), timeout=2.0)
                    self.assertEqual(op, ws_proto.OP_CLOSE)
                    self.assertEqual(struct.unpack('!H', payload[:2])[0], 1002)
                    w.close()

                    # 2. Non-zero RSV bits -> close 1002
                    r, w = await open_ws()
                    w.write(encode_client_ws_frame(ws_proto.OP_TEXT, b'hi', rsv=0x40))
                    await w.drain()
                    op, payload = await asyncio.wait_for(read_server_ws_frame(r), timeout=2.0)
                    self.assertEqual(op, ws_proto.OP_CLOSE)
                    self.assertEqual(struct.unpack('!H', payload[:2])[0], 1002)
                    w.close()

                    # 3. Reserved opcode -> close 1002
                    r, w = await open_ws()
                    w.write(encode_client_ws_frame(0x3, b'hi'))
                    await w.drain()
                    op, payload = await asyncio.wait_for(read_server_ws_frame(r), timeout=2.0)
                    self.assertEqual(op, ws_proto.OP_CLOSE)
                    self.assertEqual(struct.unpack('!H', payload[:2])[0], 1002)
                    w.close()

                    # 4. Oversized control frame (PING 126 bytes) -> close 1002
                    r, w = await open_ws()
                    w.write(encode_client_ws_frame(ws_proto.OP_PING, b'x' * 126))
                    await w.drain()
                    op, payload = await asyncio.wait_for(read_server_ws_frame(r), timeout=2.0)
                    self.assertEqual(op, ws_proto.OP_CLOSE)
                    self.assertEqual(struct.unpack('!H', payload[:2])[0], 1002)
                    w.close()

                    # 5. Fragmented control frame (PING fin=False) -> close 1002
                    r, w = await open_ws()
                    w.write(encode_client_ws_frame(ws_proto.OP_PING, b'x', fin=False))
                    await w.drain()
                    op, payload = await asyncio.wait_for(read_server_ws_frame(r), timeout=2.0)
                    self.assertEqual(op, ws_proto.OP_CLOSE)
                    self.assertEqual(struct.unpack('!H', payload[:2])[0], 1002)
                    w.close()

                    # 6. Interleaved data frame during fragmentation -> close 1002
                    r, w = await open_ws()
                    w.write(encode_client_ws_frame(ws_proto.OP_TEXT, b'part1', fin=False))
                    w.write(encode_client_ws_frame(ws_proto.OP_TEXT, b'interleaved', fin=True))
                    await w.drain()
                    op, payload = await asyncio.wait_for(read_server_ws_frame(r), timeout=2.0)
                    self.assertEqual(op, ws_proto.OP_CLOSE)
                    self.assertEqual(struct.unpack('!H', payload[:2])[0], 1002)
                    w.close()

                    # 7. PING flood -> close 1008
                    r, w = await open_ws()
                    for i in range(ws_proto.DEFAULT_MAX_PINGS_PER_WINDOW + 1):
                        w.write(encode_client_ws_frame(ws_proto.OP_PING, f'p{i}'.encode()))
                    await w.drain()
                    got_close = None
                    for _ in range(ws_proto.DEFAULT_MAX_PINGS_PER_WINDOW + 2):
                        op, payload = await asyncio.wait_for(read_server_ws_frame(r), timeout=2.0)
                        if op == ws_proto.OP_CLOSE:
                            got_close = struct.unpack('!H', payload[:2])[0]
                            break
                    self.assertEqual(got_close, 1008)
                    w.close()
                finally:
                    srv.server.close()
                    await srv.server.wait_closed()

        asyncio.run(run())

    def test_sip_hardening_and_audio_chunking(self):
        async def run():
            with tempfile.TemporaryDirectory() as tmp:
                srv = bridge.BridgeServer(Path(tmp) / 's.sock', Path(tmp) / 'st', 'tok')
                dev = {
                    'token_hash': 'h' * 64,
                    'ext': '1001',
                    'sip_user': '1001',
                    'sip_pass': 'secret',
                    'sip_host': '127.0.0.1',
                    'sip_port': 5060,
                }
                ws = _FakeWs()
                sess = bridge.DeviceSession(ws, dev, 'test-fw', srv)
                sess.sip_transport = _FakeTransport()
                sess.sip_local_port = 5070
                sess.state = 'idle'
                sess.reg_ok = True

                # 1. Unmatched BYE / CANCEL -> 481
                sess.on_sip_datagram(
                    b'BYE sip:1001@127.0.0.1:5070 SIP/2.0\r\n'
                    b'Via: SIP/2.0/UDP 127.0.0.1:5060;branch=z9hG4bK1\r\n'
                    b'From: <sip:2002@127.0.0.1>;tag=a1\r\n'
                    b'To: <sip:1001@127.0.0.1>;tag=b1\r\n'
                    b'Call-ID: unknown-call\r\n'
                    b'CSeq: 1 BYE\r\n\r\n',
                    ('127.0.0.1', 5060),
                )
                self.assertIn(b'SIP/2.0 481 Call/Transaction Does Not Exist', sess.sip_transport.sent[-1][0])

                sess.on_sip_datagram(
                    b'CANCEL sip:1001@127.0.0.1:5070 SIP/2.0\r\n'
                    b'Via: SIP/2.0/UDP 127.0.0.1:5060;branch=z9hG4bK2\r\n'
                    b'From: <sip:2002@127.0.0.1>;tag=a2\r\n'
                    b'To: <sip:1001@127.0.0.1>\r\n'
                    b'Call-ID: unknown-cancel\r\n'
                    b'CSeq: 1 CANCEL\r\n\r\n',
                    ('127.0.0.1', 5060),
                )
                self.assertIn(b'SIP/2.0 481 Call/Transaction Does Not Exist', sess.sip_transport.sent[-1][0])

                # 2. Retransmitted incoming INVITE while ringing_in re-sends 180 with same local_tag
                invite_pkt = (
                    b'INVITE sip:1001@127.0.0.1:5070 SIP/2.0\r\n'
                    b'Via: SIP/2.0/UDP 127.0.0.1:5060;branch=z9hG4bKinv1\r\n'
                    b'From: "Bob" <sip:2002@127.0.0.1>;tag=rem1\r\n'
                    b'To: <sip:1001@127.0.0.1>\r\n'
                    b'Call-ID: inc-call-1\r\n'
                    b'CSeq: 1 INVITE\r\n'
                    b'Content-Length: 0\r\n\r\n'
                )
                sess.on_sip_datagram(invite_pkt, ('127.0.0.1', 5060))
                await asyncio.sleep(0)
                first_tag = sess.local_tag
                self.assertEqual(sess.state, 'ringing_in')
                self.assertEqual(len(ws.sent_json), 1)
                self.assertEqual(ws.sent_json[0]['type'], 'incoming')

                sess.on_sip_datagram(invite_pkt, ('127.0.0.1', 5060))
                await asyncio.sleep(0)
                self.assertEqual(sess.local_tag, first_tag)
                self.assertEqual(len(ws.sent_json), 1)  # no duplicate incoming event
                last_msg = sess.sip_transport.sent[-1][0].decode()
                self.assertIn('SIP/2.0 180 Ringing', last_msg)
                self.assertIn(f';tag={first_tag}', last_msg)
                sess._reset_call()

                # 3. 407 uses Proxy-Authorization on REGISTER and INVITE
                sess.sip_transport.sent.clear()
                sess._send_register()
                sess.on_sip_datagram(
                    f'SIP/2.0 407 Proxy Authentication Required\r\n'
                    f'Call-ID: {sess.reg_call_id}\r\n'
                    f'CSeq: {sess.reg_cseq} REGISTER\r\n'
                    f'Proxy-Authenticate: Digest realm="asterisk", nonce="n1", qop="auth"\r\n\r\n'.encode(),
                    ('127.0.0.1', 5060),
                )
                self.assertIn(b'Proxy-Authorization: Digest ', sess.sip_transport.sent[-1][0])

                # 4. Outgoing CANCEL enters 'cancelling', ACKs 487 before reset
                sess.state = 'dialing'
                sess.call_id = 'out-call-1'
                sess.local_tag = 'ltag1'
                sess.call_cseq = 1
                sess.invite_branch = 'z9hG4bKout1'
                sess.invite_uri = 'sip:2002@127.0.0.1'
                sess.sip_transport.sent.clear()
                await sess._hangup_from_device()
                self.assertEqual(sess.state, 'cancelling')
                self.assertIn(b'CANCEL sip:2002@127.0.0.1', sess.sip_transport.sent[-1][0])
                sess.on_sip_datagram(
                    b'SIP/2.0 487 Request Terminated\r\n'
                    b'To: <sip:2002@127.0.0.1>;tag=rtag1\r\n'
                    b'Call-ID: out-call-1\r\n'
                    b'CSeq: 1 INVITE\r\n\r\n',
                    ('127.0.0.1', 5060),
                )
                self.assertEqual(sess.state, 'idle')
                self.assertIn(b'ACK sip:2002@127.0.0.1', sess.sip_transport.sent[-1][0])

                # 5. Racing 200 OK during 'cancelling' is ACKed + BYEd and does NOT emit connected
                sess.state = 'dialing'
                sess.call_id = 'out-call-2'
                sess.local_tag = 'ltag2'
                sess.call_cseq = 1
                sess.invite_branch = 'z9hG4bKout2'
                sess.invite_uri = 'sip:2002@127.0.0.1'
                ws.sent_json.clear()
                await sess._hangup_from_device()
                sess.sip_transport.sent.clear()
                sess.on_sip_datagram(
                    b'SIP/2.0 200 OK\r\n'
                    b'To: <sip:2002@127.0.0.1>;tag=rtag2\r\n'
                    b'Contact: <sip:2002@127.0.0.1:5060>\r\n'
                    b'Call-ID: out-call-2\r\n'
                    b'CSeq: 1 INVITE\r\n\r\n',
                    ('127.0.0.1', 5060),
                )
                await asyncio.sleep(0)
                self.assertEqual(sess.state, 'idle')
                self.assertEqual(len(ws.sent_json), 0)
                sent_texts = [p[0].decode() for p in sess.sip_transport.sent]
                self.assertTrue(any(m.startswith('ACK ') for m in sent_texts))
                self.assertTrue(any(m.startswith('BYE ') for m in sent_texts))

                # 6. Retransmitted 200 OK while already connected re-sends ACK only
                sess.state = 'connected'
                sess.call_id = 'out-call-3'
                sess.local_tag = 'ltag3'
                sess.call_cseq = 1
                sess.invite_uri = 'sip:2002@127.0.0.1'
                sess.remote_contact = 'sip:2002@127.0.0.1:5060'
                ws.sent_json.clear()
                sess.sip_transport.sent.clear()
                sess.on_sip_datagram(
                    b'SIP/2.0 200 OK\r\n'
                    b'To: <sip:2002@127.0.0.1>;tag=rtag3\r\n'
                    b'Call-ID: out-call-3\r\n'
                    b'CSeq: 1 INVITE\r\n\r\n',
                    ('127.0.0.1', 5060),
                )
                await asyncio.sleep(0)
                self.assertEqual(len(ws.sent_json), 0)
                self.assertIn(b'ACK sip:2002@127.0.0.1:5060', sess.sip_transport.sent[-1][0])

                # 7. Audio chunking >160B and cap at 1280B
                rtp_tr = _FakeTransport()
                sess.rtp_transport = rtp_tr
                sess.remote_rtp_addr = ('127.0.0.1', 15000)
                sess.rtp_seq = 100
                sess.rtp_ts = 1000
                sess.handle_ws_binary(b'\xD5' * 350)
                self.assertEqual(len(rtp_tr.sent), 3)
                self.assertEqual([len(p[0]) - 12 for p in rtp_tr.sent], [160, 160, 30])
                self.assertEqual(sess.rtp_seq, 103)
                self.assertEqual(sess.rtp_ts, 1350)

                rtp_tr.sent.clear()
                sess.handle_ws_binary(b'\xD5' * 2000)
                self.assertEqual(len(rtp_tr.sent), 8)  # capped at 1280B = 8 * 160B

                # 8. Periodic REGISTER refresh failure sends sip_reg_failed and closes WS
                ws.sent_json.clear()
                sess.reg_ok = True
                sess.state = 'idle'
                sess._last_reg_expires = 120
                sess.on_sip_datagram(
                    f'SIP/2.0 403 Forbidden\r\n'
                    f'Call-ID: {sess.reg_call_id}\r\n'
                    f'CSeq: {sess.reg_cseq} REGISTER\r\n\r\n'.encode(),
                    ('127.0.0.1', 5060),
                )
                await asyncio.sleep(0.05)
                self.assertTrue(ws.closed)
                self.assertEqual(ws.close_code, 4003)
                self.assertTrue(any(m.get('code') == 'sip_reg_failed' for m in ws.sent_json))

        asyncio.run(run())

    def test_phase10_ws_handshake_pong_frag_and_sdp_loopback_hardening(self):
        # SDP must only allow loopback 127.0.0.1 and ports 1..65535
        self.assertIsNone(sip_rtp.parse_sdp_rtp('v=0\r\nc=IN IP4 10.0.0.5\r\nm=audio 14000 RTP/AVP 8\r\n'))
        self.assertIsNone(sip_rtp.parse_sdp_rtp('v=0\r\nc=IN IP4 127.0.0.1\r\nm=audio 70000 RTP/AVP 8\r\n'))
        self.assertEqual(sip_rtp.parse_sdp_rtp('v=0\r\nc=IN IP4 127.0.0.1\r\nm=audio 14000 RTP/AVP 8\r\n'), ('127.0.0.1', 14000))

        async def run():
            with tempfile.TemporaryDirectory() as tmp:
                sock = Path(tmp) / 'h.sock'
                api_tok = 'h' * 40
                srv = bridge.BridgeServer(sock, Path(tmp) / 'state', api_tok)
                srv.server = await asyncio.start_unix_server(srv.handle_client, path=str(sock))
                try:
                    # 1. Cross-origin browser WS upgrade rejected with 403
                    r, w = await asyncio.open_unix_connection(str(sock))
                    ws_key = base64.b64encode(os.urandom(16)).decode()
                    w.write((
                        'GET /ws HTTP/1.1\r\n'
                        'Host: pbx.example\r\n'
                        'Origin: https://evil.example\r\n'
                        'Upgrade: websocket\r\n'
                        'Connection: Upgrade\r\n'
                        f'Sec-WebSocket-Key: {ws_key}\r\n'
                        'Sec-WebSocket-Version: 13\r\n'
                        f'X-AiPBX-Plugin-Token: {api_tok}\r\n'
                        'X-AiPBX-Public-Proxy: 1\r\n\r\n'
                    ).encode())
                    await w.drain()
                    resp = await r.read()
                    w.close()
                    self.assertIn(b'403 Forbidden', resp)

                    # 2. Invalid non-dict JSON on /internal/sync-devices returns 400
                    r, w = await asyncio.open_unix_connection(str(sock))
                    w.write((
                        'POST /internal/sync-devices HTTP/1.1\r\n'
                        'Host: localhost\r\n'
                        f'X-AiPBX-Plugin-Token: {api_tok}\r\n'
                        'Content-Length: 2\r\n\r\n[]'
                    ).encode())
                    await w.drain()
                    resp = await r.read()
                    w.close()
                    self.assertIn(b'400 Bad Request', resp)

                    # 3. Unsolicited PONG flood closes with 1008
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
                    await r.readuntil(b'\r\n\r\n')
                    for _ in range(ws_proto.DEFAULT_MAX_PINGS_PER_WINDOW + 1):
                        w.write(encode_client_ws_frame(ws_proto.OP_PONG, b''))
                    await w.drain()
                    op, payload = await asyncio.wait_for(read_server_ws_frame(r), timeout=2.0)
                    self.assertEqual(op, ws_proto.OP_CLOSE)
                    self.assertEqual(struct.unpack('!H', payload[:2])[0], 1008)
                    w.close()

                    # 4. Fragmentation bomb (>16 fragments) closes with 1009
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
                    await r.readuntil(b'\r\n\r\n')
                    w.write(encode_client_ws_frame(ws_proto.OP_TEXT, b'a', fin=False))
                    for _ in range(16):
                        w.write(encode_client_ws_frame(ws_proto.OP_CONT, b'b', fin=False))
                    await w.drain()
                    op, payload = await asyncio.wait_for(read_server_ws_frame(r), timeout=2.0)
                    self.assertEqual(op, ws_proto.OP_CLOSE)
                    self.assertEqual(struct.unpack('!H', payload[:2])[0], 1009)
                    w.close()

                    # 5. Pipelined WS auth frame sent in same write as HTTP upgrade is preserved
                    r, w = await asyncio.open_unix_connection(str(sock))
                    ws_key = base64.b64encode(os.urandom(16)).decode()
                    pipelined = encode_client_ws_frame(ws_proto.OP_TEXT, json.dumps({'type': 'auth', 'token': 'bad'}).encode())
                    w.write((
                        'GET /ws HTTP/1.1\r\n'
                        'Host: localhost\r\n'
                        'Upgrade: websocket\r\n'
                        'Connection: Upgrade\r\n'
                        f'Sec-WebSocket-Key: {ws_key}\r\n'
                        'Sec-WebSocket-Version: 13\r\n'
                        f'X-AiPBX-Plugin-Token: {api_tok}\r\n'
                        'X-AiPBX-Public-Proxy: 1\r\n\r\n'
                    ).encode() + pipelined)
                    await w.drain()
                    await r.readuntil(b'\r\n\r\n')
                    op, payload = await asyncio.wait_for(read_server_ws_frame(r), timeout=2.0)
                    self.assertEqual(op, ws_proto.OP_TEXT)
                    self.assertEqual(json.loads(payload.decode())['code'], 'auth_failed')
                    w.close()
                finally:
                    srv.server.close()
                    await srv.server.wait_closed()

        asyncio.run(run())


if __name__ == '__main__':
    unittest.main()
