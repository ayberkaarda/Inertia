"""Behavioural guarantees the matching engine SHOULD give, stated as tests.

These are not golden tests. `tests/test_golden_parity.py` pins what the engine
DOES, byte for byte, so a refactor cannot change it by accident. This file
pins what the engine OUGHT TO DO, in the product's terms: a task about Java
should not be handed to someone who only knows JavaScript.

THREE OF THESE WERE RED, AND ARE THE REASON FAZ 3C HAPPENED.

Faz 3B wrote them as `xfail(strict=True)` with the defect spelled out in the
reason, so that the suite would go red the moment one of them started
passing - the moment being the only reliable time to delete a "known broken"
marker. Faz 3C rewrote the scorer; the three now pass and the markers are
gone. What is left behind is a docstring on each saying what the defect was
and what fixed it, because a test whose history is deleted is a test nobody
dares to touch later.

WHAT MUST NOT HAPPEN TO THIS FILE: do not "fix" a red test by weakening its
assertion to match today's output. The assertions describe the target, and a
test that agrees with the bug is worse than no test - it turns the defect into
a specification and makes the eventual fix look like a regression.

Data volume is the reason these matter. The evaluation harness in `eval/` can
compute hit@3 and MRR, but the production database currently holds zero
completed assignments (see `docs/MATCHING.md`), so those numbers rest on a
synthetic fixture. Hand-written behavioural assertions do not depend on data
volume; right now they are the stronger of the two guarantees.
"""

from __future__ import annotations

import os
from pathlib import Path
from typing import Any

import pytest
from fastapi.testclient import TestClient

from app.services.aliases import load_vocabulary
from app.services.scoring import MatchingEngine, ScoringUser, build_engine
from main import app

client = TestClient(app)

RECOMMEND_URL = "/api/recommend-user"
SERVICE_ROOT = Path(__file__).resolve().parents[1]


@pytest.fixture(scope="module")
def engine() -> MatchingEngine:
    """The engine as `create_app` builds it: the alias table, and nothing else."""
    aliases_default = SERVICE_ROOT / "data" / "skill_aliases.yaml"
    vocabulary = load_vocabulary(Path(os.environ.get("SKILL_ALIASES_PATH", aliases_default)))
    return build_engine(vocabulary)


def score_of(response: dict[str, Any], user_id: int) -> float:
    """Pull one candidate's score out of a response envelope."""
    for item in response["recommendations"]:
        if item["user_id"] == user_id:
            return float(item["match_score"])
    raise AssertionError(f"user {user_id} missing from the response")


def entry_of(response: dict[str, Any], user_id: int) -> dict[str, Any]:
    for item in response["recommendations"]:
        if item["user_id"] == user_id:
            return dict(item)
    raise AssertionError(f"user {user_id} missing from the response")


def score_alone(task: str, skills: list[str], engine: MatchingEngine) -> float:
    """Score a single profile in a pool of one.

    Before 3C this had to be done in a pool of one, because TF-IDF was fitted
    over [task] + [every candidate] per request and adding a candidate moved
    everybody's cosine. The IDF is now fitted once at startup, so a pool of
    one and a pool of ten give the same answer - which is itself asserted by
    `test_a_candidates_score_does_not_depend_on_the_pool`. The helper stays
    because scoring one profile is still the clearest way to ask a question
    about one profile.
    """
    response = engine.score_from_text(task, [ScoringUser.from_names(1, "candidate", skills)])
    return score_of(response, 1)


# ---------------------------------------------------------------------------
# 1. Substring matching  (was xfail: the +25 direct-hit substring test)
# ---------------------------------------------------------------------------


def test_a_java_task_does_not_credit_a_javascript_only_candidate(engine: MatchingEngine) -> None:
    """'java' must not match 'javascript' any more than it matches 'mysql'.

    THE DEFECT THIS PINS: `word in user_skill_string` was a substring test
    over the joined skill text, so the task word "java" was found inside the
    skill "javascript" and collected the full +25 direct-hit bonus. A
    JavaScript developer scored 27.2 on a Java task where an equally
    unrelated MySQL developer scored 2.2. Matching now goes through the alias
    table on whole tokens (`app/services/aliases.py`), where "java" and
    "javascript" are two different keys.

    The two candidates are CONTROLS for each other: neither shares a token
    with the task, so any gap between them is the substring bug and nothing
    else. That makes the assertion independent of the score SCALE.
    """
    response = engine.score_from_text(
        "Java ile backend servisi gelistirilecek",
        [
            ScoringUser.from_names(1, "js-only", ["javascript"]),
            ScoringUser.from_names(2, "sql-only", ["mysql"]),
        ],
    )

    javascript_only = score_of(response, 1)
    mysql_only = score_of(response, 2)

    assert javascript_only == pytest.approx(mysql_only, abs=1.0), (
        "'javascript' collected credit for the task word 'java' that an equally "
        f"unrelated skill did not: {javascript_only} vs {mysql_only}"
    )


def test_an_alias_is_matched_but_a_prefix_is_not(engine: MatchingEngine) -> None:
    """The other half of the same rule: exact forms match, near-misses do not.

    Killing substring matching would be worthless if it also killed "ReactJS"
    on a React task, so the alias table has to carry the forms people
    actually type. `reactjs` scores like `react`; `reac` scores like nothing.
    """
    task = "React ile arayuz gelistirme"

    canonical = score_alone(task, ["react"], engine)
    alias = score_alone(task, ["ReactJS"], engine)
    prefix = score_alone(task, ["reac"], engine)

    assert alias == canonical
    assert prefix < canonical


# ---------------------------------------------------------------------------
# 2. Skill expiry  (was xfail: expires_at never reached the scorer)
# ---------------------------------------------------------------------------


def test_an_expired_skill_does_not_rank_level_with_a_fresh_one() -> None:
    """Decay has to reach the engine, not just the database.

    THE DEFECT THIS PINS: `expires_at` was accepted by the schema, written to
    the logs, and dropped by `normalization.flatten_user`, which reduced every
    candidate to a list of skill NAMES. A skill that rusted a year ago was
    worth exactly as much as one earned yesterday, and the whole
    ApplySkillDecayJob half of the product was invisible to matching.

    Exercised over HTTP rather than through the engine directly, because the
    field used to be lost at the schema-to-scorer boundary - which is the
    join this test exists to hold.
    """
    response = client.post(
        RECOMMEND_URL,
        json={
            "task": {"description": "React arayuz gelistirme", "required_skills": []},
            "users": [
                {
                    "id": 1,
                    "name": "fresh",
                    "skills": [
                        {"name": "react", "proficiency_level": 3, "expires_at": None},
                    ],
                    "badges": [],
                },
                {
                    "id": 2,
                    "name": "rusted",
                    "skills": [
                        {
                            "name": "react",
                            "proficiency_level": 3,
                            "expires_at": "2020-01-01T00:00:00+00:00",
                        },
                    ],
                    "badges": [],
                },
            ],
        },
    )

    assert response.status_code == 200
    body = response.json()

    fresh = score_of(body, 1)
    rusted = score_of(body, 2)

    assert fresh > rusted, (
        f"a skill that expired in 2020 scored the same as a current one: {rusted} vs {fresh}"
    )
    assert entry_of(body, 2)["explanation"]["matched_skills"][0]["fresh"] is False


# ---------------------------------------------------------------------------
# 3. Irrelevant skills  (was xfail: weight*2 for every skill on the profile)
# ---------------------------------------------------------------------------


def test_adding_a_task_irrelevant_skill_does_not_raise_the_score(engine: MatchingEngine) -> None:
    """Padding a profile with unrelated skills must not pay.

    THE DEFECT THIS PINS: step 5 of the old `recommend()` added `weight * 2`
    for EVERY skill on the profile that the taxonomy knew, with no reference
    to the task.
    Adding "docker" (weight 1.4) raised a profile's score by 2.8 on a task
    that had nothing to do with Docker. Taxonomy weight no longer enters the
    score at all; what the task asks for is the only thing that can earn any.
    """
    task = "kubernetes cluster kurulumu"

    focused = score_alone(task, ["react"], engine)
    padded = score_alone(task, ["react", "docker"], engine)

    assert padded <= focused, (
        f"adding the task-irrelevant skill 'docker' raised the score from {focused} to {padded}"
    )


def test_covering_more_of_what_the_task_asks_for_does_raise_the_score(
    engine: MatchingEngine,
) -> None:
    """The converse, so the rule above cannot be satisfied by scoring nothing.

    A test that only forbids increases is passed perfectly by an engine that
    returns a constant. RELEVANT skills must still pay.
    """
    task = "React ve Tailwind CSS ile panel arayuzu"

    partial = score_alone(task, ["react"], engine)
    complete = score_alone(task, ["react", "tailwind css"], engine)

    assert complete > partial


# ---------------------------------------------------------------------------
# 4. Proficiency
# ---------------------------------------------------------------------------


def test_a_deeper_skill_outranks_a_shallower_one_on_a_demanding_task() -> None:
    """Level has to matter when the task is harder than the candidate is deep."""
    response = client.post(
        RECOMMEND_URL,
        json={
            "task": {
                "description": "React ile karmasik gosterge paneli",
                "complexity_level": 5,
                "required_skills": [{"name": "react"}],
            },
            "users": [
                {"id": 1, "name": "deep", "skills": [{"name": "react", "proficiency_level": 5}]},
                {"id": 2, "name": "shallow", "skills": [{"name": "react", "proficiency_level": 1}]},
            ],
        },
    )

    assert response.status_code == 200
    body = response.json()
    assert score_of(body, 1) > score_of(body, 2)


def test_being_over_qualified_is_not_punished() -> None:
    """A level-5 candidate on a level-2 task scores like a level-2 candidate.

    Whether over-qualification SHOULD cost something is a product question -
    do you want your strongest engineer on a trivial ticket? - and the answer
    is not being invented inside a scoring function. `min(1, level/required)`
    saturates instead of curving back down, and this test is what stops
    someone quietly adding the curve.
    """
    response = client.post(
        RECOMMEND_URL,
        json={
            "task": {
                "description": "React ile kucuk bir duzeltme",
                "complexity_level": 2,
                "required_skills": [{"name": "react", "min_required_level": 2}],
            },
            "users": [
                {"id": 1, "name": "exact", "skills": [{"name": "react", "proficiency_level": 2}]},
                {"id": 2, "name": "over", "skills": [{"name": "react", "proficiency_level": 5}]},
            ],
        },
    )

    assert response.status_code == 200
    body = response.json()
    assert score_of(body, 1) == score_of(body, 2)


# ---------------------------------------------------------------------------
# 5. Explainability - the response has to be true
# ---------------------------------------------------------------------------


def test_matched_skills_lists_only_skills_the_task_asked_for() -> None:
    """`matched_skills` was a lie before 3C; this is the test that keeps it true.

    The field echoed the candidate's ENTIRE skill list, so a candidate who
    scored 0.0 came back with every skill they own labelled as matched. The
    Laravel side then overwrote it with the user's full skill list anyway,
    which is how nobody noticed.
    """
    response = client.post(
        RECOMMEND_URL,
        json={
            "task": {
                "description": "React arayuzu",
                "required_skills": [{"name": "react"}, {"name": "redis"}],
            },
            "users": [
                {
                    "id": 1,
                    "name": "partial",
                    "skills": [
                        {"name": "react", "proficiency_level": 3},
                        {"name": "cobol", "proficiency_level": 5},
                    ],
                },
                {"id": 2, "name": "nothing", "skills": [{"name": "cobol"}]},
            ],
        },
    )

    assert response.status_code == 200
    body = response.json()

    partial = entry_of(body, 1)
    assert partial["matched_skills"] == ["react"]
    assert partial["explanation"]["missing_skills"] == ["redis"]

    nothing = entry_of(body, 2)
    assert nothing["matched_skills"] == []
    assert nothing["explanation"]["matched_skills"] == []
    assert sorted(nothing["explanation"]["missing_skills"]) == ["react", "redis"]


def test_the_reported_components_reproduce_the_reported_score() -> None:
    """The explanation is not decoration: the score has to fall out of it.

    Weights come back in the envelope, components come back per candidate,
    so anybody holding a response can recompute the number without this
    service. If they ever disagree, one of the two is fiction.
    """
    response = client.post(
        RECOMMEND_URL,
        json={
            "task": {
                "description": "Laravel ve MySQL ile siparis servisi",
                "complexity_level": 4,
                "required_skills": [{"name": "laravel"}, {"name": "mysql"}],
            },
            "users": [
                {
                    "id": 1,
                    "name": "Bora",
                    "skills": [
                        {"name": "laravel", "proficiency_level": 4},
                        {"name": "mysql", "proficiency_level": 2},
                    ],
                }
            ],
        },
    )

    assert response.status_code == 200
    body = response.json()
    weights = body["weights"]
    entry = entry_of(body, 1)
    components = entry["explanation"]["components"]

    recomputed = 100 * sum(weights[name] * value for name, value in components.items())

    assert entry["match_score"] == pytest.approx(recomputed, abs=0.05)


# ---------------------------------------------------------------------------
# 6. Determinism  (green before 3C; keep it that way)
# ---------------------------------------------------------------------------


def test_two_identical_skill_sets_score_identically(engine: MatchingEngine) -> None:
    """Same input, same score. No positional or per-candidate randomness.

    If this ever goes red, every number in `eval/` stops meaning anything,
    because ranking would no longer be a function of the profile.
    """
    response = engine.score_from_text(
        "React ve MySQL ile yonetim paneli",
        [
            ScoringUser.from_names(1, "first", ["react", "mysql"]),
            ScoringUser.from_names(2, "second", ["react", "mysql"]),
        ],
    )

    assert score_of(response, 1) == score_of(response, 2)


def test_candidate_order_does_not_change_any_score(engine: MatchingEngine) -> None:
    """Reversing the request order must not move a single score.

    A stronger form of the test above: identical profiles could tie for
    reasons that would not survive different profiles. The engine sorts
    stably, so the ORDER of tied candidates may differ - only the scores are
    compared here.
    """
    users = [
        ScoringUser.from_names(1, "ada", ["react", "javascript"]),
        ScoringUser.from_names(2, "bora", ["laravel", "php"]),
        ScoringUser.from_names(3, "ceren", ["python"]),
    ]
    task = "Laravel ile siparis servisi"

    forward = engine.score_from_text(task, users)
    backward = engine.score_from_text(task, list(reversed(users)))

    assert {item["user_id"]: item["match_score"] for item in forward["recommendations"]} == {
        item["user_id"]: item["match_score"] for item in backward["recommendations"]
    }


def test_a_candidates_score_does_not_depend_on_the_pool(engine: MatchingEngine) -> None:
    """Adding a candidate must not move anybody else's number.

    It used to. TF-IDF was fitted per request over [task] + [every
    candidate], so document frequencies - and therefore every cosine -
    depended on who else was in the request. The same person could be worth
    41.3 in one pool and 44.2 in another with nothing about them changed.
    The IDF is now fitted once at startup over the skill vocabulary.
    """
    ada = ScoringUser.from_names(1, "ada", ["react", "javascript"])
    task = "React ile arayuz gelistirme"

    alone = engine.score_from_text(task, [ada])
    crowded = engine.score_from_text(
        task,
        [
            ada,
            ScoringUser.from_names(2, "bora", ["laravel", "php", "mysql"]),
            ScoringUser.from_names(3, "ceren", ["python", "docker", "redis"]),
        ],
    )

    assert score_of(alone, 1) == score_of(crowded, 1)
