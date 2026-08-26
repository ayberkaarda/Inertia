"""The matching engine.

Faz 3C. The score is a CONVEX COMBINATION of four components, each of which
is a ratio in [0, 1]:

    score = w1*coverage + w2*proficiency_fit + w3*freshness + w4*text_sim
    with w1 + w2 + w3 + w4 = 1

so the total is in [0, 1] by construction. There is no clamp, because there
is nothing to clamp: a weighted average of numbers in [0, 1] cannot leave
[0, 1]. The wire still carries 0-100 (`match_score`), which is the same
number in percent - a unit, not a boost.

WHAT WAS DELETED, AND WHY IT HAD TO GO

  *1.5 on the cosine     an arbitrary "make the numbers look better" factor.
  +25 per direct hit     awarded when a task word appeared ANYWHERE INSIDE
                         the joined skill text, so "java" collected it from
                         "javascript". Replaced by alias-table lookup on
                         whole tokens (`app/services/aliases.py`).
  weight*2 per skill     added taxonomy weight for every skill on the
                         profile whether or not the task asked for it, so
                         padding a profile with Docker raised its score on a
                         task about React. Faz 3D then retired the file that
                         `weight` came from; its `category` column survives
                         as `domains` in the alias table.
  min(100, ...)          a clamp is what you need when the arithmetic can
                         run away. Two or three matching skills saturated
                         at 100.0, and the top of the range stopped carrying
                         information.

WHAT THE SCORE IS NOT

  It is a FIT INDEX, not a probability. Nothing here is calibrated against
  outcomes, and with the data this project has (see docs/MATCHING.md,
  "Data volume") nothing here CAN be: isotonic or Platt calibration needs
  hundreds of labelled outcomes per bin, and the production database holds
  zero completed assignments. 0.80 does not mean "80% likely to succeed";
  it means "80% of the way up this engine's own scale". The distinction is
  written into docs/MATCHING.md and must survive any UI copy.

DETERMINISM

  Scores do not depend on who else is in the request. The IDF is fitted ONCE
  at startup over the skill vocabulary, not per-request over the candidate
  pool, so adding a candidate can no longer move everybody else's number.
  The only non-pure input is `now`, which freshness needs; it is a parameter
  so tests can pin it.
"""

from __future__ import annotations

import math
from collections.abc import Iterable, Sequence
from dataclasses import dataclass
from datetime import UTC, datetime, timedelta
from typing import Any

from sklearn.feature_extraction.text import ENGLISH_STOP_WORDS, TfidfVectorizer
from sklearn.metrics.pairwise import cosine_similarity

from app.core.constants import ENGINE_NAME
from app.services.aliases import SkillVocabulary

# Turkish filler words and this project's own jargon. Carried over from the
# pre-3C engine unchanged: it is a decent list, it only affects the TF-IDF
# tie-breaker now, and changing it in the same phase as the algorithm would
# make the eval diff unreadable.
TURKISH_STOP_WORDS = {
    "acaba",
    "ama",
    "aslında",
    "az",
    "bazı",
    "belki",
    "biri",
    "birkaç",
    "birşey",
    "biz",
    "bu",
    "çok",
    "çünkü",
    "da",
    "daha",
    "de",
    "defa",
    "diye",
    "eğer",
    "en",
    "gibi",
    "hem",
    "hep",
    "hepsi",
    "her",
    "hiç",
    "için",
    "ile",
    "ise",
    "kez",
    "ki",
    "kim",
    "mı",
    "mu",
    "mü",
    "nasıl",
    "ne",
    "neden",
    "nerde",
    "nerede",
    "nereye",
    "niçin",
    "niye",
    "o",
    "sanki",
    "şey",
    "siz",
    "şu",
    "tüm",
    "ve",
    "veya",
    "ya",
    "yani",
    "bir",
    "yapılacak",
    "edilecek",
    "kullanılarak",
    "kullanılacak",
    "kullanarak",
    "olarak",
    "olan",
    "olacak",
    "gelişmiş",
    "proje",
    "projede",
    "kısmında",
    "tarafında",
    "metotları",
    "tasarlanacak",
    "yapılması",
    "gerekir",
    "istiyoruz",
    "gerekmektedir",
    "kapsamında",
    "içinde",
    "yapı",
    "sistem",
}

ALL_STOP_WORDS = list(ENGLISH_STOP_WORDS.union(TURKISH_STOP_WORDS))

# Proficiency levels and card complexity both live on a 1-5 scale in this
# product (user_skill.proficiency_level, cards.complexity_level).
MIN_LEVEL = 1
MAX_LEVEL = 5

# Level a requirement asks for when nobody said. `card_skill.min_required_level`
# is the first choice, the card's complexity the second; this is the third,
# and it sits in the middle of the scale rather than at either end so that an
# unspecified requirement neither waves everyone through nor fails everyone.
DEFAULT_REQUIRED_LEVEL = 3

# Freshness runs down over the last quarter before a skill expires rather
# than falling off a cliff on the expiry date. 90 days is one sprint quarter
# and matches the horizon ApplySkillDecayJob works on.
FRESHNESS_HORIZON = timedelta(days=90)


class ScoringError(RuntimeError):
    """The engine could not be built. Raised at startup, never per request."""


@dataclass(frozen=True, slots=True)
class ScoringSkill:
    """One skill a candidate holds, with the two facts the score reads.

    `proficiency_level` is None for badges and for the legacy string payload.
    That is treated as "meets the requirement", not as level zero: the
    absence of a recorded level is a gap in the DATA, and scoring a candidate
    down for it would punish the legacy client for being legacy. It is
    reported as `user_level: null` in the explanation so the difference
    between "level 5" and "nobody wrote it down" stays visible.
    """

    name: str
    proficiency_level: int | None = None
    expires_at: datetime | None = None


@dataclass(frozen=True, slots=True)
class ScoringUser:
    """A candidate as the engine consumes them."""

    id: int
    name: str
    skills: tuple[ScoringSkill, ...] = ()

    @classmethod
    def from_names(cls, id: int, name: str, skills: Iterable[str]) -> ScoringUser:
        """Build from bare skill names - the legacy shape, and most tests."""
        return cls(id=id, name=name, skills=tuple(ScoringSkill(name=item) for item in skills))


@dataclass(frozen=True, slots=True)
class RequiredSkill:
    """A skill the task asks for, with the level it asks for it at."""

    name: str
    min_required_level: int | None = None


@dataclass(frozen=True, slots=True)
class ScoringTask:
    """The task side of a scoring request."""

    description: str
    complexity_level: int | None = None
    required_skills: tuple[RequiredSkill, ...] = ()


@dataclass(frozen=True, slots=True)
class Weights:
    """The convex combination. Must sum to 1; each must be in [0, 1].

    The values are not folklore: they were chosen by grid search on the
    evaluation harness and the search, the grid and the runner-up are
    written down in docs/MATCHING.md. That is the whole difference between
    a tuned weight and a magic number - one of them can be re-derived.
    """

    coverage: float = 0.50
    proficiency_fit: float = 0.25
    freshness: float = 0.15
    text_sim: float = 0.10

    def __post_init__(self) -> None:
        values = (self.coverage, self.proficiency_fit, self.freshness, self.text_sim)
        if any(value < 0.0 or value > 1.0 for value in values):
            raise ScoringError(f"every weight must be in [0, 1]: {values}")
        if not math.isclose(sum(values), 1.0, abs_tol=1e-9):
            raise ScoringError(f"weights must sum to 1, got {sum(values)}: {values}")

    def as_dict(self) -> dict[str, float]:
        return {
            "coverage": self.coverage,
            "proficiency_fit": self.proficiency_fit,
            "freshness": self.freshness,
            "text_sim": self.text_sim,
        }


DEFAULT_WEIGHTS = Weights()


@dataclass(frozen=True, slots=True)
class _Held:
    """The best evidence a candidate has for one canonical skill."""

    label: str
    level: int | None
    expires_at: datetime | None
    freshness: float


def freshness_of(expires_at: datetime | None, now: datetime) -> float:
    """Decay factor in [0, 1] for one skill's expiry stamp.

    No expiry  -> 1.0 (nothing is known to be rusting).
    Expired    -> 0.0.
    Otherwise  -> linear from 0.0 at the expiry date to 1.0 one horizon
                  before it, so a skill that lapses next week outranks one
                  that lapsed last week and is outranked by one with a year
                  left.
    """
    if expires_at is None:
        return 1.0

    stamp = expires_at if expires_at.tzinfo is not None else expires_at.replace(tzinfo=UTC)
    remaining = stamp - now
    if remaining <= timedelta(0):
        return 0.0
    if remaining >= FRESHNESS_HORIZON:
        return 1.0
    return remaining / FRESHNESS_HORIZON


def _clamp_unit(value: float) -> float:
    """Guard rail, not arithmetic: every caller is already in range."""
    return max(0.0, min(1.0, value))


class MatchingEngine:
    """Everything scoring needs, assembled once at startup.

    Holds the alias vocabulary and - the reason this is an object rather than
    a function - the TF-IDF vectorizer, whose IDF is fitted ONCE here instead
    of per request over the candidate pool.

    Faz 3D: the domain of a skill used to come from a separate CSV passed in
    alongside the vocabulary. It now comes from the vocabulary itself, so
    there is one taxonomy object instead of two files that could disagree.
    """

    def __init__(
        self,
        vocabulary: SkillVocabulary,
        weights: Weights = DEFAULT_WEIGHTS,
    ) -> None:
        self.vocabulary = vocabulary
        self.weights = weights
        self.corpus = _build_corpus(vocabulary)
        self.vectorizer = TfidfVectorizer(stop_words=ALL_STOP_WORDS)
        try:
            self.vectorizer.fit(self.corpus)
        except ValueError as exc:  # pragma: no cover - needs a broken vocabulary
            raise ScoringError(
                f"the TF-IDF corpus built from the alias table is empty: {exc}"
            ) from exc

    # -- text similarity ---------------------------------------------------

    def text_similarity(self, task_text: str, profile_texts: Sequence[str]) -> list[float]:
        """Cosine between the task and each profile, in [0, 1].

        Vocabulary is FIXED (fitted at startup), so a word the skill
        vocabulary has never heard of contributes nothing rather than
        reshaping everybody's vector - which is also why a candidate's score
        no longer depends on who else was sent in the same request.
        """
        if not profile_texts:
            return []
        matrix = self.vectorizer.transform([task_text, *profile_texts])
        similarities = cosine_similarity(matrix[0:1], matrix[1:]).flatten()
        return [_clamp_unit(float(value)) for value in similarities]

    # -- requirements ------------------------------------------------------

    def requirements(self, task: ScoringTask) -> tuple[list[str], dict[str, int]]:
        """The canonical skills this task needs, and the level each needs.

        `required_skills` wins outright when the task carries any: it is
        curated by whoever wrote the card, whereas text extraction is a
        guess. Mixing the two would dilute a deliberate list with whatever
        technology the description mentioned in passing. When the card
        carries none, the description is all there is, and the levels come
        from the card's complexity.
        """
        default_level = _level_from_complexity(task.complexity_level)

        if task.required_skills:
            names: list[str] = []
            levels: dict[str, int] = {}
            for required in task.required_skills:
                canonical = self.vocabulary.canonicalize(required.name)
                if not canonical or canonical in levels:
                    continue
                names.append(canonical)
                levels[canonical] = _clamp_level(required.min_required_level, default_level)
            return names, levels

        extracted = list(self.vocabulary.extract(task.description))
        return extracted, {name: default_level for name in extracted}

    # -- one candidate -----------------------------------------------------

    def _held_skills(self, user: ScoringUser, now: datetime) -> dict[str, _Held]:
        """Canonical skill -> best evidence the candidate has for it.

        A candidate who holds the same concept twice (a `react` skill row and
        a `React` badge, or "reactjs" and "react") is not twice as good at
        it, so the duplicates collapse to the strongest single piece of
        evidence rather than counting twice as they did before 3C.
        """
        held: dict[str, _Held] = {}
        for skill in user.skills:
            canonical = self.vocabulary.canonicalize(skill.name)
            if not canonical:
                continue
            fresh = freshness_of(skill.expires_at, now)
            existing = held.get(canonical)
            if existing is None:
                held[canonical] = _Held(
                    skill.name, skill.proficiency_level, skill.expires_at, fresh
                )
                continue
            better_level = _max_level(existing.level, skill.proficiency_level)
            if fresh > existing.freshness:
                held[canonical] = _Held(skill.name, better_level, skill.expires_at, fresh)
            else:
                held[canonical] = _Held(
                    existing.label, better_level, existing.expires_at, existing.freshness
                )
        return held

    def explain(
        self,
        user: ScoringUser,
        required: Sequence[str],
        levels: dict[str, int],
        text_sim: float,
        now: datetime,
    ) -> tuple[float, dict[str, Any], list[str]]:
        """Score one candidate and say why. Returns (score, explanation, matched)."""
        held = self._held_skills(user, now)

        matched = [name for name in required if name in held]
        missing = [name for name in required if name not in held]

        if required:
            coverage = len(matched) / len(required)
        else:
            # Nothing known is being asked for, so coverage has no denominator.
            # Zero, not "everyone passes": the honest reading of a task that
            # names no recognised skill is that the engine cannot tell who
            # fits, and the score should stay near the floor to say so. What
            # separates candidates there is the text tie-breaker alone.
            coverage = 0.0

        if matched:
            proficiency_fit = sum(
                _fit(held[name].level, levels.get(name, DEFAULT_REQUIRED_LEVEL)) for name in matched
            ) / len(matched)
            freshness = sum(held[name].freshness for name in matched) / len(matched)
        else:
            # Both are averages over the matched skills; with none matched
            # there is nothing to average. They read 0 rather than being
            # dropped from the combination, so a candidate who matches
            # nothing cannot pick up credit for being reliably nothing.
            proficiency_fit = 0.0
            freshness = 0.0

        components = {
            "coverage": _clamp_unit(coverage),
            "proficiency_fit": _clamp_unit(proficiency_fit),
            "freshness": _clamp_unit(freshness),
            "text_sim": _clamp_unit(text_sim),
        }

        weights = self.weights
        score = (
            weights.coverage * components["coverage"]
            + weights.proficiency_fit * components["proficiency_fit"]
            + weights.freshness * components["freshness"]
            + weights.text_sim * components["text_sim"]
        )

        explanation = {
            "matched_skills": [
                {
                    "name": name,
                    "user_level": held[name].level,
                    "required_level": levels.get(name, DEFAULT_REQUIRED_LEVEL),
                    "fresh": held[name].freshness > 0.0,
                }
                for name in matched
            ],
            "missing_skills": missing,
            "components": {key: round(value, 4) for key, value in components.items()},
        }

        return _clamp_unit(score), explanation, matched

    # -- the whole request -------------------------------------------------

    def score(
        self,
        task: ScoringTask,
        users: Sequence[ScoringUser],
        now: datetime | None = None,
    ) -> dict[str, Any]:
        """Score every candidate. Pure apart from `now`; no I/O, no globals."""
        moment = now or datetime.now(UTC)

        if not users:
            # Pre-existing observable behaviour: the empty-pool envelope
            # carries neither `task` nor `engine`. Pinned by a test; left
            # alone because changing it is a wire change, not a scoring one.
            return {"recommendations": []}

        required, levels = self.requirements(task)
        task_text = self.vocabulary.canonicalize_text(task.description)
        profile_texts = [self._profile_text(user) for user in users]
        similarities = self.text_similarity(task_text, profile_texts)

        recommendations: list[dict[str, Any]] = []
        for user, similarity in zip(users, similarities, strict=True):
            score, explanation, matched = self.explain(user, required, levels, similarity, moment)
            recommendations.append(
                {
                    "user_id": user.id,
                    "name": user.name,
                    # 0-100 because that is the wire contract and what the UI
                    # renders. It is score*100, a percent sign on a number
                    # already in [0, 1] - not the 3A boost, which multiplied
                    # an unbounded quantity and then clamped it.
                    "match_score": round(score * 100, 1),
                    # The skills that actually earned the score. Before 3C
                    # this field echoed the candidate's ENTIRE skill list,
                    # so a candidate scoring 0.0 still came back with every
                    # skill they own listed as "matched".
                    "matched_skills": matched,
                    "explanation": explanation,
                }
            )

        # Stable sort: ties keep their input order.
        recommendations.sort(key=lambda item: item["match_score"], reverse=True)

        return {
            "task": task.description,
            "engine": ENGINE_NAME,
            "weights": self.weights.as_dict(),
            "required_skills": required,
            "recommendations": recommendations,
        }

    def score_from_text(
        self,
        description: str,
        users: Sequence[ScoringUser],
        now: datetime | None = None,
    ) -> dict[str, Any]:
        """Score against a bare description - the legacy request shape.

        Same path as `score`, with a task that carries no complexity and no
        curated requirements, so the engine falls back to reading the text.
        """
        return self.score(ScoringTask(description=description), users, now=now)

    def _profile_text(self, user: ScoringUser) -> str:
        """The document the TF-IDF side sees for one candidate.

        Canonical skill name plus its domain - never the raw string. Both
        sides of the cosine are therefore written in the same vocabulary
        (`canonicalize_text` does the task side), which is what makes the
        whole score alias-invariant: "ReactJS" and "react" are one concept in
        the matching half, and they must not be two documents in the
        similarity half. The domain is what lets a candidate holding `vue`
        pick up a little similarity to a task about `frontend` without that
        ever becoming a skill match.

        Skills with no domain contribute their name only. That is the normal
        case, not a fault: `domains` in the alias table is partial (see the
        YAML), so this must never assume a domain is there.
        """
        parts: list[str] = []
        for skill in user.skills:
            canonical = self.vocabulary.canonicalize(skill.name)
            if not canonical:
                continue
            parts.append(canonical)
            domain = self.vocabulary.domain(canonical)
            if domain:
                parts.append(domain)
        return " ".join(parts)


def _build_corpus(vocabulary: SkillVocabulary) -> list[str]:
    """One document per canonical skill: its surface forms plus its domain."""
    corpus: list[str] = []
    for canonical in vocabulary.canonical_names:
        parts = list(vocabulary.surface_forms(canonical))
        domain = vocabulary.domain(canonical)
        if domain:
            parts.append(domain)
        corpus.append(" ".join(parts))
    return corpus


def _level_from_complexity(complexity_level: int | None) -> int:
    """Level a task of this complexity is assumed to need.

    The two scales are both 1-5 and mean the same kind of thing, so the map
    is the identity rather than an invented curve. A complexity the product
    has not set falls back to the middle of the scale.
    """
    if complexity_level is None:
        return DEFAULT_REQUIRED_LEVEL
    return max(MIN_LEVEL, min(MAX_LEVEL, int(complexity_level)))


def _clamp_level(level: int | None, default: int) -> int:
    if level is None:
        return default
    return max(MIN_LEVEL, min(MAX_LEVEL, int(level)))


def _max_level(first: int | None, second: int | None) -> int | None:
    if first is None:
        return second
    if second is None:
        return first
    return max(first, second)


def _fit(user_level: int | None, required_level: int) -> float:
    """min(1, level/required). Penalises shortfall only.

    Being over-qualified is not punished. Whether it SHOULD be is a product
    question - do you want your strongest backend engineer on a trivial
    ticket? - and answering it inside a scoring function, unmeasured, is how
    the previous set of magic numbers got here.
    """
    if user_level is None:
        return 1.0
    if required_level <= 0:
        return 1.0
    return _clamp_unit(user_level / required_level)


def build_engine(
    vocabulary: SkillVocabulary,
    weights: Weights = DEFAULT_WEIGHTS,
) -> MatchingEngine:
    """Assemble the engine. Startup work: fits the IDF, builds the corpus."""
    return MatchingEngine(vocabulary=vocabulary, weights=weights)
