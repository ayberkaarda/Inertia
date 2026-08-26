"""Both request shapes must reach the engine with identical inputs.

The Laravel client is migrating from the flat legacy payload to the
structured one. During the migration both are on the wire at once, so the
only acceptable difference between them is the shape - never the score.
"""

from __future__ import annotations

from typing import Any

import pytest
from fastapi.testclient import TestClient

from main import app

client = TestClient(app)

RECOMMEND_URL = "/api/recommend-user"

DESCRIPTION = "React ve JavaScript ile frontend gelistirme yapacak deneyimli bir yazilimci ariyoruz"

LEGACY_PAYLOAD: dict[str, Any] = {
    "task_description": DESCRIPTION,
    "users": [
        {"id": 1, "name": "Ada", "skills": ["react", "javascript", "tailwind css"]},
        {"id": 2, "name": "Cobol Dev", "skills": ["cobol", "fortran"]},
    ],
}

# Same candidates, same skills, same order - expressed in the structured
# shape and carrying every field the engine does not consume yet.
STRUCTURED_PAYLOAD: dict[str, Any] = {
    "task": {
        "description": DESCRIPTION,
        "complexity_level": 4,
        "required_skills": [
            {"skill_id": 1, "name": "react", "min_required_level": 3},
            {"skill_id": 2, "name": "javascript", "min_required_level": None},
        ],
    },
    "users": [
        {
            "id": 1,
            "name": "Ada",
            "skills": [
                {
                    "id": 5,
                    "name": "react",
                    "proficiency_level": 3,
                    "expires_at": None,
                    "tasks_completed": 2,
                },
                {
                    "id": 6,
                    "name": "javascript",
                    "proficiency_level": 5,
                    "expires_at": "2027-01-01T00:00:00Z",
                    "tasks_completed": 11,
                },
                {"id": 7, "name": "tailwind css", "proficiency_level": 1},
            ],
            "badges": [],
        },
        {
            "id": 2,
            "name": "Cobol Dev",
            "skills": [
                {"id": 8, "name": "cobol", "proficiency_level": 5},
                {"id": 9, "name": "fortran", "proficiency_level": 5},
            ],
            "badges": [],
        },
    ],
    "max_candidates": 10,
}


def test_legacy_and_structured_payloads_produce_identical_responses() -> None:
    """Byte-identical, not merely equal scores.

    If normalization dropped a skill, reordered one, or changed its casing,
    `matched_skills` (echoed verbatim) would differ even when the numbers
    happened to line up.
    """
    legacy = client.post(RECOMMEND_URL, json=LEGACY_PAYLOAD)
    structured = client.post(RECOMMEND_URL, json=STRUCTURED_PAYLOAD)

    assert legacy.status_code == 200
    assert structured.status_code == 200
    assert structured.content == legacy.content


def test_fields_the_engine_does_not_use_yet_do_not_move_the_score() -> None:
    """Faz 3A accepts proficiency/expiry/complexity and ignores them.

    This test is the guard rail on that promise: flipping every unused field
    to a different value must not change a single byte of the answer. When
    Faz 3C starts consuming them, this test is expected to fail - and that
    failure is the signal that the behavior change landed where it was meant
    to, rather than leaking in early.
    """
    baseline = client.post(RECOMMEND_URL, json=STRUCTURED_PAYLOAD)

    altered: dict[str, Any] = {
        "task": {
            **STRUCTURED_PAYLOAD["task"],
            "complexity_level": 1,
            "required_skills": [],
        },
        "users": [
            {
                **user,
                "skills": [
                    {**skill, "proficiency_level": 1, "tasks_completed": 0}
                    for skill in user["skills"]
                ],
            }
            for user in STRUCTURED_PAYLOAD["users"]
        ],
        "max_candidates": 1,
    }

    response = client.post(RECOMMEND_URL, json=altered)

    assert response.status_code == 200
    assert response.content == baseline.content


def test_max_candidates_does_not_truncate_yet() -> None:
    """`max_candidates` is accepted and logged, but the engine returns everyone.

    Pinned explicitly so that "we already truncate" is never assumed by the
    Laravel side before Faz 3C actually implements it.
    """
    response = client.post(RECOMMEND_URL, json={**STRUCTURED_PAYLOAD, "max_candidates": 1})

    assert response.status_code == 200
    assert len(response.json()["recommendations"]) == 2


def test_badges_join_the_skill_text() -> None:
    """Badge names count exactly like the merged list the legacy client sent.

    Laravel used to concatenate skills and badges into one `skills` array
    before posting; keeping them merged after the split is what preserves
    behavior, so a badge-only candidate must score like a skill-only one.
    """
    with_badge = client.post(
        RECOMMEND_URL,
        json={
            "task": {"description": DESCRIPTION},
            "users": [{"id": 1, "name": "Ada", "skills": [], "badges": [{"name": "react"}]}],
        },
    )
    with_skill = client.post(
        RECOMMEND_URL,
        json={
            "task_description": DESCRIPTION,
            "users": [{"id": 1, "name": "Ada", "skills": ["react"]}],
        },
    )

    assert with_badge.status_code == 200
    assert with_badge.content == with_skill.content


def test_structured_description_wins_when_both_shapes_are_sent() -> None:
    """A client mid-migration may send both; the structured one is authoritative."""
    response = client.post(
        RECOMMEND_URL,
        json={
            "task": {"description": "react"},
            "task_description": "cobol",
            "users": [{"id": 1, "name": "Ada", "skills": ["react"]}],
        },
    )

    assert response.status_code == 200
    assert response.json()["task"] == "react"


def test_unknown_fields_are_ignored_not_rejected() -> None:
    """Client and service version independently; a new field must not 422."""
    response = client.post(
        RECOMMEND_URL,
        json={
            "task": {"description": DESCRIPTION, "invented_later": True},
            "users": [{"id": 1, "name": "Ada", "skills": ["react"], "department": "web"}],
            "also_invented": 1,
        },
    )

    assert response.status_code == 200


def test_a_request_with_no_task_at_all_is_rejected() -> None:
    """Neither shape present -> 422, not a silent match against an empty string."""
    response = client.post(RECOMMEND_URL, json={"users": []})

    assert response.status_code == 422


@pytest.mark.parametrize(
    ("payload", "reason"),
    [
        (
            {
                "task_description": "x",
                "users": [{"id": i, "name": "u", "skills": []} for i in range(1001)],
            },
            "too many users",
        ),
        ({"task_description": "x", "users": [], "max_candidates": 0}, "max_candidates below 1"),
        (
            {"task_description": "x", "users": [], "max_candidates": 1001},
            "max_candidates above the cap",
        ),
        (
            {"task_description": "x", "users": [{"id": 1, "name": "u", "skills": ["s"] * 501}]},
            "too many skills",
        ),
    ],
    ids=["users-over-cap", "max-candidates-zero", "max-candidates-over-cap", "skills-over-cap"],
)
def test_oversized_requests_are_rejected(payload: dict[str, Any], reason: str) -> None:
    """Bounds are enforced by pydantic, before any TF-IDF work happens.

    A single request fits a vectorizer over the whole candidate corpus
    synchronously, so an unbounded `users` list is a cheap way to pin a
    worker. The ceiling costs nothing and removes that.
    """
    response = client.post(RECOMMEND_URL, json=payload)

    assert response.status_code == 422, reason


def test_users_at_the_cap_are_accepted() -> None:
    """1000 is allowed - the limit must not be off by one against a real client."""
    payload = {
        "task_description": "react",
        "users": [{"id": i, "name": f"u{i}", "skills": ["react"]} for i in range(1000)],
    }

    response = client.post(RECOMMEND_URL, json=payload)

    assert response.status_code == 200
    assert len(response.json()["recommendations"]) == 1000
