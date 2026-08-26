"""Range and self-consistency properties of the score, swept over many inputs.

The argument for deleting `min(100.0, ...)` in Faz 3C is structural: a
convex combination of four numbers in [0, 1] is in [0, 1], so a clamp can
only ever hide a bug rather than prevent one. An argument is not a
guarantee. This file is the guarantee.

WHY A SWEEP AND NOT `hypothesis`

  A property-based testing library would say this better, and it is not in
  `requirements-dev.txt`. Pulling one in to assert four inequalities would
  add a dependency, a plugin and a source of flaky ordering to a service
  whose whole test suite runs in about two seconds. The sweep below is a
  fixed-seed enumeration over the input space that actually varies -
  proficiency levels, required levels, expiry stamps, overlap between what
  is held and what is wanted - and it is reproducible by construction.

  It is deliberately NOT random per run. A property test that finds a
  different counterexample every night is a property test nobody can bisect.
"""

from __future__ import annotations

import random
from datetime import UTC, datetime, timedelta
from pathlib import Path

import pytest

from app.services.aliases import load_vocabulary
from app.services.scoring import (
    MatchingEngine,
    RequiredSkill,
    ScoringSkill,
    ScoringTask,
    ScoringUser,
    build_engine,
    freshness_of,
)

SERVICE_ROOT = Path(__file__).resolve().parents[1]

SEED = 20260826
CASES = 400
NOW = datetime(2026, 6, 1, tzinfo=UTC)

SKILL_POOL = ["react", "javascript", "tailwind css", "laravel", "php", "mysql", "docker", "cobol"]
DESCRIPTIONS = [
    "React ve Tailwind CSS ile panel",
    "Laravel ile siparis servisi",
    "ve ile ama de",
    "",
    "Docker ve MySQL kurulumu",
    "COBOL bakim isi",
]
EXPIRIES = [
    None,
    datetime(2020, 1, 1, tzinfo=UTC),
    datetime(2026, 6, 15, tzinfo=UTC),
    datetime(2030, 1, 1, tzinfo=UTC),
]


@pytest.fixture(scope="module")
def engine() -> MatchingEngine:
    vocabulary = load_vocabulary(SERVICE_ROOT / "data" / "skill_aliases.yaml")
    return build_engine(vocabulary)


def _cases() -> list[tuple[ScoringTask, ScoringUser]]:
    """A fixed enumeration of (task, candidate) pairs across the input space."""
    rng = random.Random(SEED)  # noqa: S311 - not cryptographic
    out: list[tuple[ScoringTask, ScoringUser]] = []
    for index in range(CASES):
        held = rng.sample(SKILL_POOL, rng.randint(0, 4))
        wanted = rng.sample(SKILL_POOL, rng.randint(0, 3))
        task = ScoringTask(
            description=rng.choice(DESCRIPTIONS),
            complexity_level=rng.choice([None, 1, 2, 3, 4, 5]),
            required_skills=tuple(
                RequiredSkill(
                    name=name,
                    min_required_level=rng.choice([None, 1, 3, 5]),
                )
                for name in wanted
            ),
        )
        user = ScoringUser(
            id=index,
            name=f"candidate-{index}",
            skills=tuple(
                ScoringSkill(
                    name=name,
                    proficiency_level=rng.choice([None, 1, 2, 3, 4, 5]),
                    expires_at=rng.choice(EXPIRIES),
                )
                for name in held
            ),
        )
        out.append((task, user))
    return out


CASE_LIST = _cases()


def test_no_component_can_leave_the_unit_interval(engine: MatchingEngine) -> None:
    """Every one of the four terms, on every case in the sweep."""
    for task, user in CASE_LIST:
        entry = engine.score(task, [user], now=NOW)["recommendations"][0]
        for name, value in entry["explanation"]["components"].items():
            assert 0.0 <= value <= 1.0, f"{name}={value} for {user.name}"


def test_no_score_can_leave_the_declared_range(engine: MatchingEngine) -> None:
    """0-100, with no clamp anywhere in the arithmetic to enforce it."""
    for task, user in CASE_LIST:
        entry = engine.score(task, [user], now=NOW)["recommendations"][0]
        assert 0.0 <= entry["match_score"] <= 100.0


def test_the_score_is_always_the_weighted_sum_of_its_components(
    engine: MatchingEngine,
) -> None:
    """The explanation is not a parallel story about the number."""
    weights = engine.weights.as_dict()
    for task, user in CASE_LIST:
        entry = engine.score(task, [user], now=NOW)["recommendations"][0]
        components = entry["explanation"]["components"]
        expected = 100 * sum(weights[name] * value for name, value in components.items())
        assert entry["match_score"] == pytest.approx(expected, abs=0.05)


def test_matched_and_missing_partition_what_the_task_asked_for(
    engine: MatchingEngine,
) -> None:
    """Every requirement is either matched or missing, exactly once."""
    for task, user in CASE_LIST:
        response = engine.score(task, [user], now=NOW)
        required = response["required_skills"]
        entry = response["recommendations"][0]
        matched = entry["matched_skills"]
        missing = entry["explanation"]["missing_skills"]

        assert sorted(matched + missing) == sorted(required)
        assert set(matched).isdisjoint(missing)
        assert [item["name"] for item in entry["explanation"]["matched_skills"]] == matched


def test_coverage_is_the_matched_share_of_the_requirements(engine: MatchingEngine) -> None:
    for task, user in CASE_LIST:
        response = engine.score(task, [user], now=NOW)
        required = response["required_skills"]
        entry = response["recommendations"][0]
        coverage = entry["explanation"]["components"]["coverage"]

        expected = len(entry["matched_skills"]) / len(required) if required else 0.0
        assert coverage == pytest.approx(expected, abs=1e-4)


def test_freshness_is_monotone_in_time_to_expiry() -> None:
    """Later expiry is never worth less than earlier expiry."""
    offsets = [-400, -1, 0, 1, 10, 45, 89, 90, 91, 400]
    values = [freshness_of(NOW + timedelta(days=days), NOW) for days in offsets]

    assert values == sorted(values)
    assert values[0] == 0.0
    assert values[-1] == 1.0
    assert freshness_of(None, NOW) == 1.0


def test_an_expired_skill_never_scores_above_the_same_skill_unexpired(
    engine: MatchingEngine,
) -> None:
    """Decay may not reward rust, on any of the sampled profiles."""
    for task, user in CASE_LIST:
        if not user.skills:
            continue
        rusted = ScoringUser(
            id=user.id,
            name=user.name,
            skills=tuple(
                ScoringSkill(skill.name, skill.proficiency_level, datetime(2020, 1, 1, tzinfo=UTC))
                for skill in user.skills
            ),
        )
        fresh = ScoringUser(
            id=user.id,
            name=user.name,
            skills=tuple(
                ScoringSkill(skill.name, skill.proficiency_level, None) for skill in user.skills
            ),
        )

        rusted_score = engine.score(task, [rusted], now=NOW)["recommendations"][0]["match_score"]
        fresh_score = engine.score(task, [fresh], now=NOW)["recommendations"][0]["match_score"]

        assert rusted_score <= fresh_score


def test_holding_more_of_what_the_task_wants_never_lowers_the_score(
    engine: MatchingEngine,
) -> None:
    """Coverage is monotone: adding a REQUIRED skill cannot cost a candidate.

    The mirror of `test_adding_a_task_irrelevant_skill_does_not_raise_the_score`
    in the behavioural suite. Together they say the score responds to
    relevance and only to relevance.
    """
    for task, user in CASE_LIST:
        if not task.required_skills:
            continue
        held = {skill.name for skill in user.skills}
        addable = [required.name for required in task.required_skills if required.name not in held]
        if not addable:
            continue

        richer = ScoringUser(
            id=user.id,
            name=user.name,
            skills=(*user.skills, ScoringSkill(addable[0], 5, None)),
        )

        before = engine.score(task, [user], now=NOW)["recommendations"][0]["match_score"]
        after = engine.score(task, [richer], now=NOW)["recommendations"][0]["match_score"]

        assert after >= before
