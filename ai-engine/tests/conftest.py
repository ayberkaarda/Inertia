"""Test bootstrap.

Two jobs, both done at IMPORT time because `tests/test_recommend_user.py`
builds its `TestClient` at module scope:

1. Put a signing secret in the environment before any app is created.

2. Make the default `TestClient` sign what it sends.

   The six tests in `test_recommend_user.py` are golden tests for the SCORING
   behavior; they predate request signing and must not be edited (a diff
   against them has to stay legible as an intentional scoring change).
   Rather than rewrite them, `fastapi.testclient.TestClient` is swapped for a
   subclass that computes `X-Timestamp`/`X-Signature` over the request bytes
   in `send()` - the last point where the body is final. pytest imports
   conftest before any test module, so their `from fastapi.testclient import
   TestClient` picks up the patched class.

   Tests that need to exercise the auth gate itself import `UnsignedClient`
   from here instead, which is the untouched original class.
"""

from __future__ import annotations

import os
import time
from pathlib import Path
from typing import Any, ClassVar

import fastapi.testclient
import httpx
from fastapi.testclient import TestClient

TEST_SECRET = "test-secret-do-not-use-in-any-real-environment"
SERVICE_ROOT = Path(__file__).resolve().parents[1]

os.environ["AI_ENGINE_SECRET"] = TEST_SECRET
os.environ.setdefault("TAXONOMY_PATH", str(SERVICE_ROOT / "extended_skill_task_assignment.csv"))
os.environ.setdefault("LOG_LEVEL", "WARNING")

# Imported after the environment is set: app.core.security has no import-time
# environment dependency, but keeping the order explicit avoids a trap later.
from app.core.constants import UNSIGNED_PATHS  # noqa: E402
from app.core.security import compute_signature  # noqa: E402

# Captured before the patch below. Reading it back off `_INERTIA_ORIGINAL`
# makes the capture idempotent even if this module were somehow executed
# twice: a naive re-capture would record the signing subclass as the
# "original", and every 401 test would then silently pass a 200 instead.
UnsignedClient: type[TestClient] = getattr(TestClient, "_INERTIA_ORIGINAL", TestClient)


class SigningTestClient(TestClient):
    """A TestClient that signs every request to a protected path."""

    _INERTIA_ORIGINAL: ClassVar[type[TestClient]] = UnsignedClient

    def send(self, request: httpx.Request, *args: Any, **kwargs: Any) -> httpx.Response:
        if request.url.path not in UNSIGNED_PATHS:
            timestamp = str(int(time.time()))
            request.headers["X-Timestamp"] = timestamp
            request.headers["X-Signature"] = compute_signature(
                TEST_SECRET, timestamp, request.content
            )
        response: httpx.Response = super().send(request, *args, **kwargs)
        return response


fastapi.testclient.TestClient = SigningTestClient  # type: ignore[misc]
