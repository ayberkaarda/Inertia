"""Tests for POST /api/recommend-user.

These pin the endpoint's observable behaviour: shapes, edge cases and the
things that must not crash. Written in Faz 3A against the engine of the day,
and edited in Faz 3C where - and only where - the scoring rewrite changed
the answer on purpose. The saturation test at the bottom is the one that
moved; its history is kept in the docstring rather than deleted, because the
whole point of writing it that way was that the eventual diff would be
legible as an intentional change rather than a regression.
"""

from __future__ import annotations

from fastapi.testclient import TestClient

from main import app

client = TestClient(app)

RECOMMEND_URL = "/api/recommend-user"


def test_empty_skill_set_does_not_crash() -> None:
    """A user with `skills: []` must not blow up the TF-IDF/weighting pipeline.

    Empty skills collapse to an empty joined string for that user's
    document; the endpoint should still respond 200 with a well-formed
    recommendation entry (zero match, since nothing to match against).
    """
    response = client.post(
        RECOMMEND_URL,
        json={
            "task_description": "React and JavaScript frontend developer needed",
            "users": [{"id": 1, "name": "Empty Skills", "skills": []}],
        },
    )

    assert response.status_code == 200
    body = response.json()
    recommendations = body["recommendations"]
    assert len(recommendations) == 1
    entry = recommendations[0]
    assert entry["user_id"] == 1
    assert entry["matched_skills"] == []
    assert entry["match_score"] == 0.0


def test_empty_user_list_returns_empty_recommendations() -> None:
    """`users: []` short-circuits before the vectorizer even runs.

    Current behavior (see main.py: `if not user_texts: return
    {"recommendations": []}`): the response in this branch omits the
    `task` and `engine` keys entirely - it is NOT the same envelope shape
    as the normal response. This test pins that exact shape.
    """
    response = client.post(
        RECOMMEND_URL,
        json={"task_description": "Anything at all", "users": []},
    )

    assert response.status_code == 200
    assert response.json() == {"recommendations": []}


def test_all_stop_word_description_does_not_crash() -> None:
    """A task description that is entirely stop-words must not 500.

    Before Faz 3C this reached a try/except around a PER-REQUEST
    `fit_transform`: scikit-learn raises "empty vocabulary; perhaps the
    documents only contain stop words" when nothing survives stop-word
    removal across the whole corpus, and the engine caught it and scored
    everyone zero. There is no such branch any more, because there is no
    per-request fit - the vocabulary is fitted once at startup over the
    skill table, and `transform` on an all-stop-word document simply returns
    a zero vector. The failure mode is gone rather than handled; the test
    stays, because "does not 500" is the guarantee, not the mechanism.
    """
    response = client.post(
        RECOMMEND_URL,
        json={
            "task_description": "ve ile ama de",
            "users": [{"id": 1, "name": "Stopwords Only", "skills": []}],
        },
    )

    assert response.status_code == 200
    body = response.json()
    recommendations = body["recommendations"]
    assert len(recommendations) == 1
    # Nothing is asked for and nothing is held, so every component is 0 and
    # so is their weighted sum.
    assert recommendations[0]["match_score"] == 0.0


def test_equal_skills_produce_equal_scores_and_stable_order() -> None:
    """Two users with identical skill sets must score identically.

    Also pins the current tie-breaking behavior: Python's `list.sort` is
    stable, and main.py sorts once by `match_score` descending, so users
    with equal scores keep their original relative (input) order.
    """
    payload = {
        "task_description": "React ve JavaScript uzmanina ihtiyacimiz var",
        "users": [
            {"id": 1, "name": "Ada", "skills": ["react", "javascript"]},
            {"id": 2, "name": "Grace", "skills": ["react", "javascript"]},
            {"id": 3, "name": "Linus", "skills": ["php", "laravel"]},
        ],
    }

    response = client.post(RECOMMEND_URL, json=payload)

    assert response.status_code == 200
    recommendations = response.json()["recommendations"]
    by_id = {r["user_id"]: r for r in recommendations}

    assert by_id[1]["match_score"] == by_id[2]["match_score"]
    # The tied pair (ids 1 and 2) must appear before the non-matching user
    # (id 3), and in their original relative order (1 before 2).
    order = [r["user_id"] for r in recommendations]
    assert order.index(1) < order.index(3)
    assert order.index(2) < order.index(3)
    assert order.index(1) < order.index(2)


def test_same_request_is_deterministic() -> None:
    """Calling the endpoint twice with the same payload yields the same response.

    The pipeline (TF-IDF fit_transform per-request, deterministic weighting
    arithmetic, a deterministic sort) has no randomness, so this should
    hold exactly - not just "close enough" scores.
    """
    payload = {
        "task_description": "React ve JavaScript uzmanina ihtiyacimiz var",
        "users": [
            {"id": 1, "name": "Ada", "skills": ["react", "javascript"]},
            {"id": 2, "name": "Linus", "skills": ["php", "laravel"]},
        ],
    }

    first = client.post(RECOMMEND_URL, json=payload)
    second = client.post(RECOMMEND_URL, json=payload)

    assert first.status_code == 200
    assert second.status_code == 200
    assert first.json() == second.json()


def test_a_strong_match_no_longer_pins_at_the_top_of_the_scale() -> None:
    """The Faz 3C counterpart of a Faz 3A golden test.

    WHAT THIS TEST USED TO SAY, verbatim from its name: "matched user hits
    100, unmatched hits 0". That was measured behaviour, and it was the
    defect - `min(100.0, ...)` clamped a runaway sum, so a candidate at the
    cap might have "scored" 100 or 400 and the response could not tell you
    which. It was written down as a golden test precisely so that the day
    Faz 3C changed it, this test would go red and the change would be
    visible in the diff instead of slipping through.

    It went red. What replaces it:

      * the strong match is high but NOT at the ceiling, because the score
        is a weighted average of four ratios and the text-similarity term
        is almost never 1.0;
      * the unrelated candidate is still exactly 0.0 - "nothing you have was
        asked for" is a real zero, not a floor artefact;
      * and the gap between them is still enormous, so removing the clamp
        did not cost the engine its ability to separate people.
    """
    payload = {
        "task_description": (
            "React ve JavaScript ile frontend gelistirme yapacak deneyimli bir yazilimci ariyoruz"
        ),
        "users": [
            {
                "id": 1,
                "name": "Ada",
                "skills": ["react", "javascript", "tailwind css"],
            },
            {
                "id": 2,
                "name": "Cobol Dev",
                "skills": ["cobol", "fortran"],
            },
        ],
    }

    response = client.post(RECOMMEND_URL, json=payload)

    assert response.status_code == 200
    recommendations = {r["user_id"]: r for r in response.json()["recommendations"]}

    strong = recommendations[1]["match_score"]
    unrelated = recommendations[2]["match_score"]

    assert 80.0 < strong < 100.0
    assert unrelated == 0.0


def test_every_score_stays_inside_the_declared_range() -> None:
    """0-100 is a contract, and the arithmetic has no clamp to enforce it.

    The convex combination cannot leave [0, 1] by construction - that is the
    argument for deleting `min(100, ...)`. This test is the check on the
    argument.
    """
    response = client.post(
        RECOMMEND_URL,
        json={
            "task": {
                "description": "React ve Tailwind CSS ile panel",
                "complexity_level": 1,
                "required_skills": [{"name": "react", "min_required_level": 1}],
            },
            "users": [
                {
                    "id": 1,
                    "name": "Maxed",
                    "skills": [
                        {"name": "react", "proficiency_level": 5},
                        {"name": "tailwind css", "proficiency_level": 5},
                    ],
                    "badges": [{"name": "react"}],
                }
            ],
        },
    )

    assert response.status_code == 200
    entry = response.json()["recommendations"][0]

    assert 0.0 <= entry["match_score"] <= 100.0
    for value in entry["explanation"]["components"].values():
        assert 0.0 <= value <= 1.0
