"""Minimal local SIP/UDP (RFC 3261 + MD5 Digest) and G.711 A-law RTP helpers."""

from __future__ import annotations

import hashlib
import re
import secrets
import struct
from typing import Dict, Optional, Tuple

PCMA_PT = 8


def gen_branch() -> str:
    return 'z9hG4bK' + secrets.token_hex(8)


def gen_tag() -> str:
    return secrets.token_hex(6)


def gen_call_id() -> str:
    return secrets.token_hex(12) + '@127.0.0.1'


def parse_sip_message(data: bytes) -> Optional[dict]:
    """Parse a SIP request or response into a lightweight dictionary."""
    try:
        raw = data.decode('utf-8', errors='replace')
    except Exception:
        return None
    if '\r\n\r\n' in raw:
        head, body = raw.split('\r\n\r\n', 1)
    elif '\n\n' in raw:
        head, body = raw.split('\n\n', 1)
    else:
        head, body = raw, ''

    lines = [ln for ln in head.replace('\r\n', '\n').split('\n') if ln]
    if not lines:
        return None

    first = lines[0]
    headers: Dict[str, str] = {}
    via_list: list[str] = []
    for ln in lines[1:]:
        if ':' not in ln:
            continue
        k, v = ln.split(':', 1)
        kl = k.strip().lower()
        val = v.replace('\r', '').replace('\n', '').strip()
        if kl in ('via', 'v'):
            via_list.append(val)
            headers.setdefault('via', val)
        else:
            # Map common compact headers
            kl = {'f': 'from', 't': 'to', 'i': 'call-id', 'm': 'contact', 'l': 'content-length', 'c': 'content-type'}.get(kl, kl)
            headers[kl] = val

    msg: dict = {'headers': headers, 'vias': via_list, 'body': body}
    if first.startswith('SIP/2.0'):
        parts = first.split(' ', 2)
        msg['is_response'] = True
        msg['status'] = int(parts[1]) if len(parts) > 1 and parts[1].isdigit() else 0
        msg['reason'] = parts[2] if len(parts) > 2 else ''
    else:
        parts = first.split(' ', 2)
        if len(parts) < 2:
            return None
        msg['is_response'] = False
        msg['method'] = parts[0].upper()
        msg['uri'] = parts[1]

    cseq_hdr = headers.get('cseq', '')
    cseq_parts = cseq_hdr.split()
    msg['cseq_num'] = int(cseq_parts[0]) if cseq_parts and cseq_parts[0].isdigit() else 0
    msg['cseq_method'] = cseq_parts[1].upper() if len(cseq_parts) > 1 else ''
    return msg


def parse_digest_challenge(header_val: str) -> Dict[str, str]:
    params: Dict[str, str] = {}
    for m in re.finditer(r'(\w+)\s*=\s*(?:"([^"]*)"|([^,\s]+))', header_val):
        params[m.group(1).lower()] = m.group(2) if m.group(2) is not None else m.group(3)
    return params


def _safe_digest_param(val: str) -> str:
    return val.replace('\r', '').replace('\n', '').replace('"', '')


def build_digest_auth(
    username: str,
    password: str,
    method: str,
    uri: str,
    challenge: Dict[str, str],
) -> str:
    username = _safe_digest_param(username)
    uri = _safe_digest_param(uri)
    realm = _safe_digest_param(challenge.get('realm', ''))
    nonce = _safe_digest_param(challenge.get('nonce', ''))
    qop = _safe_digest_param(challenge.get('qop', ''))
    opaque = _safe_digest_param(challenge.get('opaque', ''))

    ha1 = hashlib.md5(f'{username}:{realm}:{password}'.encode('utf-8')).hexdigest()
    ha2 = hashlib.md5(f'{method}:{uri}'.encode('utf-8')).hexdigest()

    qop_val = ''
    if qop:
        qop_opts = [q.strip() for q in qop.split(',')]
        if 'auth' in qop_opts:
            qop_val = 'auth'

    if qop_val:
        nc = '00000001'
        cnonce = secrets.token_hex(8)
        resp = hashlib.md5(f'{ha1}:{nonce}:{nc}:{cnonce}:{qop_val}:{ha2}'.encode('utf-8')).hexdigest()
        parts = [
            f'username="{username}"',
            f'realm="{realm}"',
            f'nonce="{nonce}"',
            f'uri="{uri}"',
            f'response="{resp}"',
            'algorithm=MD5',
            f'qop={qop_val}',
            f'nc={nc}',
            f'cnonce="{cnonce}"',
        ]
    else:
        resp = hashlib.md5(f'{ha1}:{nonce}:{ha2}'.encode('utf-8')).hexdigest()
        parts = [
            f'username="{username}"',
            f'realm="{realm}"',
            f'nonce="{nonce}"',
            f'uri="{uri}"',
            f'response="{resp}"',
            'algorithm=MD5',
        ]
    if opaque:
        parts.append(f'opaque="{opaque}"')
    return 'Digest ' + ', '.join(parts)


def parse_from_caller(from_hdr: str) -> Tuple[str, str]:
    """Extract (number, display_name) from a SIP From header."""
    name = ''
    m_name = re.match(r'\s*"([^"]*)"\s*<', from_hdr)
    if m_name:
        name = m_name.group(1).strip()
    else:
        m_plain = re.match(r'\s*([^<]+?)\s*<', from_hdr)
        if m_plain:
            name = m_plain.group(1).strip().strip('"')
    m_uri = re.search(r'sips?:([^@>;\s]+)', from_hdr)
    number = m_uri.group(1) if m_uri else ''
    return number, name


def extract_tag(hdr: str) -> str:
    m = re.search(r';\s*tag=([^;\s>]+)', hdr, re.I)
    return m.group(1) if m else ''


def extract_uri(hdr: str) -> str:
    clean = hdr.replace('\r', '').replace('\n', '')
    m = re.search(r'<(sips?:[^>\s]+)>', clean)
    if m:
        return m.group(1)
    m2 = re.search(r'(sips?:[^\s;>]+)', clean)
    return m2.group(1) if m2 else ''


def build_pcma_sdp(local_ip: str, rtp_port: int) -> str:
    return (
        'v=0\r\n'
        'o=aipbx-wss 0 0 IN IP4 ' + local_ip + '\r\n'
        's=AiPBX WSS Voice Bridge\r\n'
        f'c=IN IP4 {local_ip}\r\n'
        't=0 0\r\n'
        f'm=audio {rtp_port} RTP/AVP 8\r\n'
        'a=rtpmap:8 PCMA/8000\r\n'
        'a=ptime:20\r\n'
        'a=sendrecv\r\n'
    )


def parse_sdp_rtp(sdp: str) -> Optional[Tuple[str, int]]:
    session_ip: Optional[str] = None
    audio_ip: Optional[str] = None
    audio_port = 0
    section = 'session'  # 'session' | 'audio' | 'other'

    for raw_ln in sdp.replace('\r\n', '\n').split('\n'):
        ln = raw_ln.strip()
        if ln.startswith('m='):
            if ln.startswith('m=audio '):
                parts = ln.split()
                p = int(parts[1]) if len(parts) >= 2 and parts[1].isdigit() else 0
                if audio_port == 0 and p > 0:
                    audio_port = p
                    section = 'audio'
                else:
                    section = 'other'
            else:
                section = 'other'
        elif ln.startswith('c=IN IP4 '):
            cand = ln[9:].strip().split('/', 1)[0]
            if section == 'session':
                session_ip = cand
            elif section == 'audio':
                audio_ip = cand

    if audio_port <= 0 or audio_port > 65535:
        return None
    ip = audio_ip if audio_ip is not None else (session_ip if session_ip is not None else '127.0.0.1')
    # Bridge runs strictly under network=loopback against local Asterisk on 127.0.0.1.
    if ip != '127.0.0.1':
        return None
    return ip, audio_port


def build_rtp_packet(payload: bytes, seq: int, timestamp: int, ssrc: int, pt: int = PCMA_PT) -> bytes:
    header = struct.pack('!BBHII', 0x80, pt & 0x7F, seq & 0xFFFF, timestamp & 0xFFFFFFFF, ssrc & 0xFFFFFFFF)
    return header + payload


def extract_rtp_pcma(packet: bytes) -> Optional[bytes]:
    """Strip RTP header (including CSRC, extension, padding) and return PCMA payload."""
    if len(packet) < 12:
        return None
    b0, b1 = packet[0], packet[1]
    if (b0 >> 6) != 2:
        return None
    if (b1 & 0x7F) != PCMA_PT:
        return None
    csrc_count = b0 & 0x0F
    has_ext = bool(b0 & 0x10)
    has_pad = bool(b0 & 0x20)

    offset = 12 + csrc_count * 4
    if len(packet) < offset:
        return None
    if has_ext:
        if len(packet) < offset + 4:
            return None
        ext_words = struct.unpack('!H', packet[offset + 2:offset + 4])[0]
        offset += 4 + ext_words * 4
        if len(packet) < offset:
            return None

    end = len(packet)
    if has_pad and end > offset:
        pad_len = packet[-1]
        if 0 < pad_len <= (end - offset):
            end -= pad_len

    payload = packet[offset:end]
    return payload if payload else None
