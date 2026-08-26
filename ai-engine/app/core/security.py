"""HMAC request-signing primitives.

Protocol (mirrored by the Laravel client, see docs/MATCHING.md):

    signing_string = f"{timestamp}.{raw_body}"
    X-Signature    = "sha256=" + hex(HMAC_SHA256(secret, signing_string))
    X-Timestamp    = unix seconds, integer, as a string

`raw_body` is the exact bytes on the wire - never a re-serialized copy of the
parsed JSON, because key order and whitespace would differ and the MAC would
not match.
"""

from __future__ import annotations

import hashlib
import hmac
import time
from enum import StrEnum

from app.core.constants import SIGNATURE_PREFIX


class SignatureError(StrEnum):
    """Why a signature check failed.

    Used for server-side logging ONLY. The 401 body must stay generic: telling
    a caller *which* half of the check failed hands them a free oracle for
    probing timestamps and signature shapes.
    """

    MISSING_SECRET = "server_secret_not_configured"
    MISSING_TIMESTAMP = "missing_timestamp_header"
    MALFORMED_TIMESTAMP = "malformed_timestamp_header"
    STALE_TIMESTAMP = "timestamp_outside_tolerance"
    MISSING_SIGNATURE = "missing_signature_header"
    MALFORMED_SIGNATURE = "malformed_signature_header"
    MISMATCH = "signature_mismatch"


def compute_signature(secret: str, timestamp: str, body: bytes) -> str:
    """Return the `sha256=<hex>` header value for this (timestamp, body) pair."""
    signing_string = timestamp.encode("utf-8") + b"." + body
    digest = hmac.new(secret.encode("utf-8"), signing_string, hashlib.sha256).hexdigest()
    return f"{SIGNATURE_PREFIX}{digest}"


def verify_signature(
    *,
    secret: str,
    timestamp: str | None,
    signature: str | None,
    body: bytes,
    tolerance_seconds: int,
    now: float | None = None,
) -> SignatureError | None:
    """Validate a signed request. Returns None when valid, else the reason.

    The reason is for logs; callers must not put it in the response body.
    """
    if not secret:
        return SignatureError.MISSING_SECRET

    if timestamp is None:
        return SignatureError.MISSING_TIMESTAMP
    # Verbatim, never normalized: the client signed the exact header string,
    # so trimming or reformatting it here would change the signing string.
    try:
        sent_at = int(timestamp)
    except ValueError:
        return SignatureError.MALFORMED_TIMESTAMP

    current = time.time() if now is None else now
    if abs(current - sent_at) > tolerance_seconds:
        return SignatureError.STALE_TIMESTAMP

    if signature is None:
        return SignatureError.MISSING_SIGNATURE
    if not signature.startswith(SIGNATURE_PREFIX):
        return SignatureError.MALFORMED_SIGNATURE

    expected = compute_signature(secret, timestamp, body)
    # Timing-safe: a plain `==` leaks the length of the matching prefix.
    if not hmac.compare_digest(expected, signature):
        return SignatureError.MISMATCH

    return None
