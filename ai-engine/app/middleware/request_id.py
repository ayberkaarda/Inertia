"""Correlation id for every request.

Pure ASGI rather than `BaseHTTPMiddleware`: this has to run outermost, and a
pure ASGI app can add a response header without buffering the body.
"""

from __future__ import annotations

import uuid

from starlette.types import ASGIApp, Message, Receive, Scope, Send

from app.core.constants import REQUEST_ID_HEADER
from app.core.logging import set_request_id

_MAX_INBOUND_LENGTH = 200


class RequestIdMiddleware:
    """Adopt the caller's `X-Request-Id`, or mint one, and echo it back."""

    def __init__(self, app: ASGIApp) -> None:
        self.app = app

    async def __call__(self, scope: Scope, receive: Receive, send: Send) -> None:
        if scope["type"] != "http":
            await self.app(scope, receive, send)
            return

        request_id = _inbound_request_id(scope) or uuid.uuid4().hex
        # The ContextVar is the single source of truth: it reaches the log
        # formatter without threading an argument through every call site, and
        # it survives the fact that Starlette rebuilds `scope["state"]` below
        # this middleware.
        set_request_id(request_id)

        header = (REQUEST_ID_HEADER.encode("latin-1"), request_id.encode("latin-1"))

        async def send_with_request_id(message: Message) -> None:
            if message["type"] == "http.response.start":
                headers = list(message.get("headers", []))
                headers.append(header)
                message = {**message, "headers": headers}
            await send(message)

        await self.app(scope, receive, send_with_request_id)


def _inbound_request_id(scope: Scope) -> str | None:
    """Read and sanitize the inbound header.

    The value ends up in log lines, so it is length-capped and restricted to
    printable ASCII - an attacker-controlled header must not be able to
    inject newlines into the log stream or blow up the latin-1 encode.
    """
    wanted = REQUEST_ID_HEADER.encode("latin-1")
    for key, value in scope.get("headers", []):
        # `scope` is a TypedDict-ish Mapping[str, Any]; pin the header pair to
        # bytes so the rest of this function is actually type-checked.
        name: bytes = key
        raw: bytes = value
        if name.lower() != wanted:
            continue
        try:
            candidate = raw.decode("latin-1").strip()
        except UnicodeDecodeError:  # pragma: no cover - latin-1 decodes any byte
            return None
        if not candidate or len(candidate) > _MAX_INBOUND_LENGTH:
            return None
        if not all(32 <= ord(char) < 127 for char in candidate):
            return None
        return candidate
    return None
