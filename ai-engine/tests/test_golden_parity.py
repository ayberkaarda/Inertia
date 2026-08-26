"""Byte-for-byte parity with the pre-refactor engine.

Faz 3A moved the scoring code out of a single-file `main.py` into
`app/services/scoring.py` and put an HMAC gate, a request schema and
structured logging around it. The one thing that had to NOT change is the
answer.

`tests/golden/*.response.json` are RECORDINGS: each file is the exact
response body, byte for byte, captured over real HTTP from the single-file
implementation before any of it was touched, then replayed against the
refactored service and confirmed identical (sha256 of the bodies compared,
not just the parsed JSON). They live as data files rather than string
literals so a change to a recording shows up as a readable diff.

The comparison is on bytes, not `response.json()`, because the parsed form
hides the two things a careless refactor breaks first: key ORDER in the
envelope (`task`, `engine`, `recommendations`) and in each recommendation
(`user_id`, `name`, `match_score`, `matched_skills`), and float formatting
(`100.0` vs `100`).

The recordings are pinned against the taxonomy CSV checked in at
`extended_skill_task_assignment.csv`; editing that dataset changes the
expected scores and is a deliberate act, not a refactor.

Faz 3C is expected to change these numbers on purpose. When it does, this
file goes red loudly - which is the point. Re-record then, and only then.
"""

from __future__ import annotations

from pathlib import Path

import pytest
from fastapi.testclient import TestClient

from main import app

client = TestClient(app)

RECOMMEND_URL = "/api/recommend-user"
GOLDEN_DIR = Path(__file__).parent / "golden"

CASE_IDS = [
    # Five candidates spanning saturated / partial / zero matches.
    "mixed_pool",
    # Punctuation-heavy description plus a tied pair (stable-sort order).
    "punctuation_and_ties",
    # Description that is entirely stop words - the ValueError fallback.
    "all_stop_words",
    # The short-circuit envelope, which omits `task` and `engine`.
    "no_candidates",
]


@pytest.mark.parametrize("case_id", CASE_IDS)
def test_response_bytes_match_the_pre_refactor_recording(case_id: str) -> None:
    """The refactored service must return the recorded bytes exactly."""
    request_body = (GOLDEN_DIR / f"{case_id}.request.json").read_bytes()
    expected_body = (GOLDEN_DIR / f"{case_id}.response.json").read_bytes()

    response = client.post(
        RECOMMEND_URL,
        content=request_body,
        headers={"Content-Type": "application/json"},
    )

    assert response.status_code == 200
    assert response.content == expected_body


def test_every_recording_on_disk_is_exercised() -> None:
    """Guard against a recording being added and then silently never run."""
    recorded = {path.name.split(".")[0] for path in GOLDEN_DIR.glob("*.request.json")}

    assert recorded == set(CASE_IDS)
