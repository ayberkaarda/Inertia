"""Tests for POST /api/recommend-user (main.py).

These tests pin down the CURRENT observable behavior of the matching engine
as it exists today (Faz 3A: tooling only). They intentionally do not judge
whether that behavior is "correct" - main.py is out of scope for this phase
(see repo root notes: algorithm changes are Faz 3's job). Where the current
behavior is known to be a defect that a later phase will fix on purpose
(the 100.0 / 0.0 saturation), the test says so explicitly in its name and
docstring so a future diff against it is legible as an intentional change,
not a regression.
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


def test_all_stop_word_description_hits_the_value_error_fallback() -> None:
    """A task description that is entirely stop-words must not 500.

    main.py wraps `vectorizer.fit_transform(...)` in a try/except ValueError
    (~line 89-91) because scikit-learn raises "empty vocabulary; perhaps the
    documents only contain stop words" when, after stop-word filtering,
    nothing is left across the WHOLE corpus. To actually reach that branch
    (not just coincidentally score 0 via cosine similarity), every document
    - the task description AND every user's skill text - must reduce to
    nothing after stop-word removal. Verified directly against
    TfidfVectorizer with this project's combined EN+TR stop-word list
    before writing this test: "ve ile ama de" + "" (empty skills) reliably
    raises ValueError.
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
    # cosine_similarities fell back to [0.0], and there are no direct-hit
    # words or Kaggle-weight boosts available (empty skills), so the score
    # is deterministically 0.0 - this would NOT hold if the ValueError
    # branch were broken and an unhandled exception propagated instead.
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


def test_golden_saturation_matched_user_hits_100_unmatched_hits_0() -> None:
    """GOLDEN TEST - documents a known scoring defect, on purpose.

    Measured current behavior: a strongly-matching user saturates at the
    100.0 cap (the `min(100.0, ...)` clamp in main.py), while a completely
    unrelated user (skills absent from the Kaggle dataset AND absent from
    the task text) lands at exactly 0.0. In between, the "Direct Hit
    Booster" (+25 per matched word) and Kaggle-weight boosts (+weight*2 per
    skill) push scores in coarse, easily-saturating jumps rather than a
    smooth 0-100 distribution.

    This is intentionally NOT a judgment that 100.0/0.0 is "correct" -
    Faz 3C is expected to change this scoring/saturation behavior on
    purpose. This test exists so that when Faz 3C lands, THIS test is the
    one that goes red - making the intentional behavior change visible in
    the diff instead of silently slipping through. Do not "fix" this test
    without also reading the Faz 3C change that motivated it.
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

    assert recommendations[1]["match_score"] == 100.0
    assert recommendations[2]["match_score"] == 0.0
