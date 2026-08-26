"""HMAC gate in front of every non-exempt route.

Pure ASGI because the signature covers the RAW request body: the bytes have
to be pulled off `receive` before the route ever sees them, then replayed
verbatim so the endpoint still gets its payload. `BaseHTTPMiddleware` cannot
do that without re-serializing, and a re-serialized body has different bytes.
"""

from __future__ import annotations

import logging

from starlette.responses import JSONResponse
from starlette.types import ASGIApp, Message, Receive, Scope, Send

from app.core.config import Settings
from app.core.constants import SIGNATURE_HEADER, TIMESTAMP_HEADER, UNSIGNED_PATHS
from app.core.security import verify_signature

logger = logging.getLogger(__name__)

# The 401 body never says WHY. A caller who can tell "bad timestamp" from
# "bad signature" apart gets a free oracle; the reason goes to the logs only.
_GENERIC_401 = {"detail": "Unauthorized"}

# A signed body is read fully into memory before the route runs, so it needs
# its own ceiling independent of any framework limit.
MAX_SIGNED_BODY_BYTES = 8 * 1024 * 1024


class HmacAuthMiddleware:
    """Reject any request to a protected path that is not correctly signed."""

    def __init__(self, app: ASGIApp, settings: Settings) -> None:
        self.app = app
        self.settings = settings

    async def __call__(self, scope: Scope, receive: Receive, send: Send) -> None:
        if scope["type"] != "http" or _is_exempt(scope):
            await self.app(scope, receive, send)
            return

        body, replay = await _drain_body(receive)
        if body is None:
            logger.warning("request rejected", extra={"reason": "body_too_large"})
            await _reject(scope, send, status_code=413, payload={"detail": "Payload Too Large"})
            return

        headers = _headers(scope)
        failure = verify_signature(
            secret=self.settings.ai_engine_secret,
            timestamp=headers.get(TIMESTAMP_HEADER),
            signature=headers.get(SIGNATURE_HEADER),
            body=body,
            tolerance_seconds=self.settings.signature_tolerance_seconds,
        )

        if failure is not None:
            logger.warning(
                "request rejected: invalid signature",
                extra={"reason": failure.value, "path": scope.get("path", "")},
            )
            await _reject(scope, send, status_code=401, payload=_GENERIC_401)
            return

        await self.app(scope, replay, send)


def _is_exempt(scope: Scope) -> bool:
    path = scope.get("path", "")
    return path in UNSIGNED_PATHS


def _headers(scope: Scope) -> dict[str, str]:
    return {
        key.decode("latin-1").lower(): value.decode("latin-1")
        for key, value in scope.get("headers", [])
    }


async def _drain_body(receive: Receive) -> tuple[bytes | None, Receive]:
    """Read the whole body, returning it plus a `receive` that replays it.

    Returns `(None, ...)` when the body exceeds `MAX_SIGNED_BODY_BYTES`.
    """
    chunks: list[bytes] = []
    total = 0
    more_body = True
    while more_body:
        message = await receive()
        if message["type"] != "http.request":
            # http.disconnect: nothing more is coming.
            break
        chunk: bytes = message.get("body", b"")
        total += len(chunk)
        if total > MAX_SIGNED_BODY_BYTES:
            return None, receive
        chunks.append(chunk)
        more_body = bool(message.get("more_body", False))

    body = b"".join(chunks)
    replayed = False

    async def replay() -> Message:
        nonlocal replayed
        if not replayed:
            replayed = True
            return {"type": "http.request", "body": body, "more_body": False}
        return await receive()

    return body, replay


async def _reject(scope: Scope, send: Send, *, status_code: int, payload: dict[str, str]) -> None:
    response = JSONResponse(payload, status_code=status_code)
    await response(scope, _empty_receive, send)


async def _empty_receive() -> Message:
    return {"type": "http.disconnect"}
