"""The things being compared: three baselines, the live engine, one ablation.

A ranker takes a `Record` and returns a score for every candidate in its
pool, keyed by user id. It never sees `record.assigned_user_id`. Ranking and
metric computation are deliberately separate so that tie handling (see
`metrics.py`) is applied identically to all of them.

Why these three baselines and not others:

  * `random` is the floor. Any recommender that cannot beat a fixed-seed
    shuffle is not a recommender. With a pool of N users, random scores
    hit@3 = min(3, N)/N and MRR = H(N)/N in expectation, so it also doubles
    as a sanity check that the pool size is not doing the work for us - on a
    three-person pool, hit@3 is 1.0 for a coin flip and means nothing.

  * `most_senior` is the cheap heuristic a human would reach for first:
    give it to whoever has the most skill points. It ignores the task text
    entirely. Anything that reads the task and still cannot beat this is not
    earning its complexity.

  * `frozen_3a` is the engine as it stood before Faz 3C touched it. It is a
    vendored copy (`eval/frozen/scoring_3a.py`), not an import of the live
    module, so that it keeps returning the pre-3C numbers after 3C lands.
    This is the bar 3C has to clear.

`current` is not a baseline; it is the subject.

WHAT `current` IS GIVEN THAT `frozen_3a` IS NOT, AND WHY THAT IS NOT CHEATING

  The 3A engine could only read skill NAMES, so that is all the harness ever
  handed it. The 3C engine reads proficiency levels, expiry stamps, the
  card's complexity and its `required_skills`. Those fields are all in the
  exported record already - they describe the state of the world BEFORE the
  assignment - so feeding them to the engine that can use them is the
  comparison, not a thumb on the scale.

  `required_skills` is the one worth arguing about: it is a curated list
  attached to the card, and a synthetic fixture whose author wrote both the
  requirements and the assignee could make coverage look better than it is.
  That is what `current_desc_only` is for. It is the same engine with
  `required_skills` withheld, forced to read the description like 3A did.
  The gap between the two rows is exactly how much of `current`'s result
  comes from the structured field rather than from the algorithm, and it is
  printed in the report so nobody has to take it on trust.
"""

from __future__ import annotations

import random
from collections.abc import Callable
from datetime import UTC, datetime
from pathlib import Path

import pandas as pd

from app.services.aliases import load_vocabulary
from app.services.scoring import (
    MatchingEngine,
    RequiredSkill,
    ScoringSkill,
    ScoringTask,
    ScoringUser,
    Weights,
    build_engine,
)
from eval.dataset import Candidate, Record
from eval.frozen.scoring_3a import ScoringUser as FrozenScoringUser
from eval.frozen.scoring_3a import recommend as frozen_recommend

# A ranker maps a record to {user_id: score}.
Ranker = Callable[[Record], dict[int, float]]

DEFAULT_RANDOM_SEED = 1337

# The 11-row taxonomy the Faz 3A engine was written against, frozen beside
# the frozen engine. The live engine has not read a CSV since Faz 3D; this
# exists so the 3A baseline reproduces 3A's numbers exactly.
FROZEN_TAXONOMY_PATH = Path(__file__).resolve().parent / "fixtures" / "taxonomy_3a.csv"

# Freshness is a function of "now", so a run today and a run next month would
# not be comparable unless the clock is pinned. This is the fixture's own
# assignment epoch, rounded to the day: scores are computed as of the moment
# the assignments were made, which is also the only honest reading of a
# historical record.
EVAL_NOW = datetime(2026, 6, 1, tzinfo=UTC)


def candidate_skill_text(candidate: Candidate) -> list[str]:
    """Flatten a candidate to bare names - what the 3A engine could read.

    `app/services/normalization.py` appends badge names to the skill list and
    de-duplicates nothing. Reproduced here rather than imported because that
    function takes a Pydantic request model, and building one per record just
    to unbuild it would make the harness slower and no more faithful.
    """
    names = [skill.name for skill in candidate.skills]
    names.extend(candidate.badges)
    return names


def scoring_user(candidate: Candidate) -> ScoringUser:
    """Flatten a candidate the way the HTTP layer does for the 3C engine."""
    skills = [
        ScoringSkill(
            name=skill.name,
            proficiency_level=skill.proficiency_level,
            expires_at=_parse_stamp(skill.expires_at),
        )
        for skill in candidate.skills
    ]
    skills.extend(ScoringSkill(name=badge) for badge in candidate.badges)
    return ScoringUser(id=candidate.id, name=candidate.name, skills=tuple(skills))


def _parse_stamp(value: str | None) -> datetime | None:
    if not value:
        return None
    try:
        return datetime.fromisoformat(value)
    except ValueError:
        return None


def random_ranker(seed: int = DEFAULT_RANDOM_SEED) -> Ranker:
    """Shuffle the pool. Seeded per card, so the whole run is reproducible.

    Seeding on `(seed, card_id)` rather than once per run means a record's
    ranking does not depend on how many records preceded it, so filtering the
    dataset (say, to clean records only) does not silently move this baseline.
    """

    def rank(record: Record) -> dict[int, float]:
        rng = random.Random(f"{seed}:{record.card_id}")  # noqa: S311 - not cryptographic
        ids = [candidate.id for candidate in record.candidates]
        rng.shuffle(ids)
        # Descending scores so the shuffled order is the ranked order.
        return {user_id: float(len(ids) - position) for position, user_id in enumerate(ids)}

    return rank


def most_senior_ranker(record: Record) -> dict[int, float]:
    """Rank by summed `proficiency_level`. Ignores the task text completely."""
    return {candidate.id: float(candidate.total_proficiency) for candidate in record.candidates}


def _frozen_scores(record: Record, taxonomy: pd.DataFrame) -> dict[int, float]:
    users = [
        FrozenScoringUser(
            id=candidate.id, name=candidate.name, skills=candidate_skill_text(candidate)
        )
        for candidate in record.candidates
    ]
    response = frozen_recommend(record.description, users, taxonomy)
    return {
        int(item["user_id"]): float(item["match_score"])
        for item in response.get("recommendations", [])
    }


def frozen_3a_ranker(taxonomy: pd.DataFrame) -> Ranker:
    """The Faz 3A engine, vendored. The bar Faz 3C has to clear."""

    def rank(record: Record) -> dict[int, float]:
        return _frozen_scores(record, taxonomy)

    return rank


def _current_scores(record: Record, engine: MatchingEngine, use_required: bool) -> dict[int, float]:
    task = ScoringTask(
        description=record.description,
        complexity_level=record.complexity_level,
        required_skills=(
            tuple(
                RequiredSkill(name=row.name, min_required_level=row.min_required_level)
                for row in record.required_skills
            )
            if use_required
            else ()
        ),
    )
    users = [scoring_user(candidate) for candidate in record.candidates]
    response = engine.score(task, users, now=EVAL_NOW)
    return {
        int(item["user_id"]): float(item["match_score"])
        for item in response.get("recommendations", [])
    }


def current_ranker(engine: MatchingEngine) -> Ranker:
    """The live engine, imported directly - no HTTP, no signing, no server."""

    def rank(record: Record) -> dict[int, float]:
        return _current_scores(record, engine, use_required=True)

    return rank


def current_desc_only_ranker(engine: MatchingEngine) -> Ranker:
    """The live engine with `required_skills` withheld. The honesty control."""

    def rank(record: Record) -> dict[int, float]:
        return _current_scores(record, engine, use_required=False)

    return rank


def build_engine_for_eval(
    aliases_path: Path,
    weights: Weights | None = None,
) -> MatchingEngine:
    """The live engine, built the way `main.create_app` builds it."""
    vocabulary = load_vocabulary(aliases_path)
    return build_engine(vocabulary, weights or Weights())


def build_rankers(
    aliases_path: Path,
    seed: int = DEFAULT_RANDOM_SEED,
    weights: Weights | None = None,
    frozen_taxonomy_path: Path = FROZEN_TAXONOMY_PATH,
) -> dict[str, Ranker]:
    """The full comparison set, in the order the report should print them.

    Only `frozen_3a` still needs a taxonomy CSV, and it needs the SPECIFIC
    one it was written against - see `eval/fixtures/README.md`. The live
    engine takes its domains from the alias table like the service does.
    """
    taxonomy = pd.read_csv(frozen_taxonomy_path)
    engine = build_engine_for_eval(aliases_path, weights)
    return {
        "random": random_ranker(seed),
        "most_senior": most_senior_ranker,
        "frozen_3a": frozen_3a_ranker(taxonomy),
        "current": current_ranker(engine),
        "current_desc_only": current_desc_only_ranker(engine),
    }
