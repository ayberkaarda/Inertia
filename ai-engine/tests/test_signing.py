"""The HMAC gate in front of /api/recommend-user.

Every test here uses `UnsignedClient` (the untouched `TestClient`) so it can
control the headers itself; the auto-signing client that `conftest.py`
installs for the scoring tests would defeat the point.
"""

from __future__ import annotations

import time

import pytest

from app.core.security import compute_signature
from main import app
from tests.conftest import TEST_SECRET, UnsignedClient

client = UnsignedClient(app)

RECOMMEND_URL = "/api/recommend-user"
BODY = b'{"task_description":"React frontend","users":[{"id":1,"name":"Ada","skills":["react"]}]}'
JSON_HEADERS = {"Content-Type": "application/json"}


def signed_headers(body: bytes = BODY, *, offset_seconds: int = 0) -> dict[str, str]:
    """Correct headers for `body`, optionally with a clock offset."""
    timestamp = str(int(time.time()) + offset_seconds)
    return {
        **JSON_HEADERS,
        "X-Timestamp": timestamp,
        "X-Signature": compute_signature(TEST_SECRET, timestamp, body),
    }


def test_valid_signature_is_accepted() -> None:
    """The happy path: correct timestamp + correct MAC over the raw body."""
    response = client.post(RECOMMEND_URL, content=BODY, headers=signed_headers())

    assert response.status_code == 200
    assert response.json()["recommendations"][0]["user_id"] == 1


def test_unsigned_request_is_rejected() -> None:
    """No headers at all -> 401, and the body must not say why."""
    response = client.post(RECOMMEND_URL, content=BODY, headers=JSON_HEADERS)

    assert response.status_code == 401
    # A caller that can distinguish "bad timestamp" from "bad signature" has
    # an oracle for probing the protocol. The reason belongs in the logs.
    assert response.json() == {"detail": "Unauthorized"}


def test_invalid_signature_is_rejected() -> None:
    """Right shape, wrong MAC."""
    headers = signed_headers()
    headers["X-Signature"] = "sha256=" + "0" * 64

    response = client.post(RECOMMEND_URL, content=BODY, headers=headers)

    assert response.status_code == 401


def test_signature_computed_over_a_different_body_is_rejected() -> None:
    """A valid MAC does not travel: replaying it with other bytes must fail.

    This is the check that catches a middleware which verifies against a
    re-serialized copy of the parsed JSON instead of the bytes on the wire.
    """
    headers = signed_headers(b'{"task_description":"something else","users":[]}')

    response = client.post(RECOMMEND_URL, content=BODY, headers=headers)

    assert response.status_code == 401


@pytest.mark.parametrize(
    "offset",
    [-301, 301, -4000, 4000],
    ids=["old", "future", "very-old", "very-future"],
)
def test_stale_or_future_timestamp_is_rejected(offset: int) -> None:
    """Outside the +/-300s window, even with a MAC that is correct for it.

    The window is two-sided on purpose: a far-future timestamp is just as
    much a replay tool as an old one.
    """
    response = client.post(
        RECOMMEND_URL, content=BODY, headers=signed_headers(offset_seconds=offset)
    )

    assert response.status_code == 401


@pytest.mark.parametrize("offset", [-299, 0, 299], ids=["near-old", "now", "near-future"])
def test_timestamp_inside_the_tolerance_is_accepted(offset: int) -> None:
    """The edges of the window must still work - an off-by-one here locks out a client."""
    response = client.post(
        RECOMMEND_URL, content=BODY, headers=signed_headers(offset_seconds=offset)
    )

    assert response.status_code == 200


@pytest.mark.parametrize(
    "timestamp",
    ["", "not-a-number", "1.5", "0x10"],
    ids=["empty", "words", "float", "hex"],
)
def test_malformed_timestamp_is_rejected(timestamp: str) -> None:
    """A timestamp that is not an integer must 401, not 500."""
    headers = {
        **JSON_HEADERS,
        "X-Timestamp": timestamp,
        "X-Signature": compute_signature(TEST_SECRET, timestamp, BODY),
    }

    response = client.post(RECOMMEND_URL, content=BODY, headers=headers)

    assert response.status_code == 401


def test_signature_without_the_sha256_prefix_is_rejected() -> None:
    """Bare hex is not the agreed format."""
    headers = signed_headers()
    headers["X-Signature"] = headers["X-Signature"].removeprefix("sha256=")

    response = client.post(RECOMMEND_URL, content=BODY, headers=headers)

    assert response.status_code == 401


def test_healthz_needs_no_signature() -> None:
    """Health has to answer before the secret is known to be right."""
    response = client.get("/healthz")

    assert response.status_code == 200
    body = response.json()
    assert body["status"] == "ok"
    assert body["taxonomy"]["concepts"] > 0
    assert body["taxonomy"]["surface_forms"] >= body["taxonomy"]["concepts"]


def test_docs_and_openapi_need_no_signature() -> None:
    """The schema is not a secret and is the client author's reference."""
    assert client.get("/docs").status_code == 200
    assert client.get("/openapi.json").status_code == 200


def test_unknown_path_is_rejected_before_routing() -> None:
    """The gate runs as middleware, so an unsigned request never reaches the
    router - an unknown path is 401, not 404. That is deliberate: 404-vs-401
    would let an unauthenticated caller enumerate which routes exist."""
    response = client.post("/api/does-not-exist", content=b"{}", headers=JSON_HEADERS)

    assert response.status_code == 401


def test_request_id_is_echoed_back() -> None:
    """A caller-supplied correlation id comes back on the response."""
    response = client.get("/healthz", headers={"X-Request-Id": "laravel-abc-123"})

    assert response.headers["x-request-id"] == "laravel-abc-123"


def test_request_id_is_generated_when_absent() -> None:
    """And one is minted when the caller does not send one."""
    response = client.get("/healthz")

    assert response.headers["x-request-id"]


def test_request_id_is_present_on_a_rejected_request() -> None:
    """Including on the 401 - otherwise a rejection is untraceable."""
    response = client.post(RECOMMEND_URL, content=BODY, headers=JSON_HEADERS)

    assert response.status_code == 401
    assert response.headers["x-request-id"]


@pytest.mark.parametrize(
    "hostile",
    ["a" * 300, "line1\nline2", "tab\there"],
    ids=["too-long", "newline-injection", "control-char"],
)
def test_hostile_request_id_is_replaced_not_reflected(hostile: str) -> None:
    """The id lands in log lines, so a caller must not be able to inject into them."""
    response = client.get("/healthz", headers={"X-Request-Id": hostile})

    assert response.status_code == 200
    assert response.headers["x-request-id"] != hostile
