"""Byte-for-byte recordings of what the engine answers.

`tests/golden/*.response.json` are RECORDINGS: each file is the exact
response body, byte for byte, captured over real HTTP. They live as data
files rather than string literals so a change to a recording shows up as a
readable diff.

THE RECORDINGS WERE RE-CUT IN FAZ 3C. The originals were captured from the
single-file implementation that predated Faz 3A and were what proved the 3A
refactor changed nothing. Faz 3C changed the algorithm on purpose, so they
went red on purpose, and re-recording them was the deliberate act the Faz 3A
docstring said it would be ("Faz 3C is expected to change these numbers on
purpose... re-record then, and only then"). What moved, and by how much, is
written up in docs/MATCHING.md under "What the rewrite did to the numbers";
if you are reading this because a recording just went red again, that write-
up is the format to follow - re-recording without saying what changed turns
this file from evidence into decoration.

The comparison is on bytes, not `response.json()`, because the parsed form
hides the two things a careless refactor breaks first: key ORDER in the
envelope (`task`, `engine`, `recommendations`) and in each recommendation
(`user_id`, `name`, `match_score`, `matched_skills`), and float formatting
(`100.0` vs `100`).

The recordings are pinned against the taxonomy in `data/skill_aliases.yaml`
- its canonical names, its aliases and its `domains` block. Editing that
file changes the expected scores and is a deliberate act, not a refactor.

Faz 3D retired the separate 11-row taxonomy CSV that used to own `domains`
(as `category`). The rows were carried across verbatim precisely so this
file would NOT move: retiring the file and changing the numbers it fed are
two different changes, and doing both at once makes neither reviewable.

A future phase that changes the numbers again will make this file go red
loudly - which is the point.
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
    # Description that is entirely stop words: nothing to match on either side.
    "all_stop_words",
    # The short-circuit envelope, which omits `task` and `engine`.
    "no_candidates",
    # Faz 3C: the structured shape, exercising the three fields the engine
    # could not read before - proficiency level, minimum required level and
    # expiry - plus an alias form ("ReactJS") and a partial cover. Every
    # expiry stamp in it is either absent or long past, so the recording does
    # not rot as the clock moves.
    "levels_and_expiry",
]


@pytest.mark.parametrize("case_id", CASE_IDS)
def test_response_bytes_match_the_pre_refactor_recording(case_id: str) -> None:
    """The service must return the recorded bytes exactly."""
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
