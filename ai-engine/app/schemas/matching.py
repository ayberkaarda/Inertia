"""Wire models for /api/recommend-user.

Two request shapes are accepted on the same endpoint:

  legacy  {"task_description": "...", "users": [{"id":1,"name":"Ada",
           "skills": ["react","javascript"]}]}
  current {"task": {"description": "...", "complexity_level": null,
           "required_skills": [...]}, "users": [{"id":1,"name":"Ada",
           "skills":[{"id":5,"name":"react","proficiency_level":3,...}],
           "badges":[...]}], "max_candidates": null}

They are normalized to the engine's internal form (`ScoringTask`,
`ScoringUser`) before scoring.

WHAT THE ENGINE READS, AS OF FAZ 3C: `description`, `complexity_level`,
`required_skills[].name`, `required_skills[].min_required_level`,
`skills[].name`, `skills[].proficiency_level`, `skills[].expires_at`,
`badges[].name`, `badges[].expires_at`. Everything on that list used to be
accepted, logged and discarded.

STILL ACCEPTED AND NOT ACTED ON: `tasks_completed` (a count of finished
work is a seniority signal, not a fit signal, and nothing measures it yet)
and `max_candidates` (the engine returns every candidate; truncation is the
caller's decision to make).
"""

from __future__ import annotations

from datetime import datetime
from typing import Annotated, Any

from pydantic import BaseModel, ConfigDict, Field, model_validator

# Hard ceilings. Scoring is linear in candidates x skills and runs
# synchronously in the request, so an unbounded `users` list is a trivially
# cheap way to pin a worker. Pydantic enforces this before any of our code
# runs.
MAX_USERS = 1000
MAX_SKILLS_PER_USER = 500
MAX_TASK_DESCRIPTION_CHARS = 20_000


class _Payload(BaseModel):
    """Base for inbound models: unknown keys are ignored, not rejected.

    The Laravel client and this service are versioned independently; a new
    optional field appearing on the client must not 422 the whole request.
    """

    model_config = ConfigDict(extra="ignore")


class RequiredSkill(_Payload):
    """A skill the task asks for, at the level it asks for it.

    When a task carries any of these they are authoritative: the engine
    computes coverage against exactly this list and does not go looking for
    more skills in the description. An empty list means the description is
    all there is, and the engine extracts what it can from the text.
    """

    skill_id: int | None = None
    name: str
    min_required_level: int | None = None


class UserSkill(_Payload):
    """One skill held by a candidate.

    Accepts either the object form or a bare string (legacy `["react", ...]`),
    which is widened to `{"name": "react"}` before validation.
    """

    id: int | None = None
    name: str
    proficiency_level: int | None = None
    expires_at: datetime | None = None
    tasks_completed: int | None = None

    @model_validator(mode="before")
    @classmethod
    def _accept_bare_string(cls, value: Any) -> Any:
        if isinstance(value, str):
            return {"name": value}
        return value


class UserBadge(_Payload):
    """A badge held by a candidate. Contributes its name to the skill text."""

    name: str
    expires_at: datetime | None = None

    @model_validator(mode="before")
    @classmethod
    def _accept_bare_string(cls, value: Any) -> Any:
        if isinstance(value, str):
            return {"name": value}
        return value


class TaskSpec(_Payload):
    """The current, structured task shape."""

    description: Annotated[str, Field(max_length=MAX_TASK_DESCRIPTION_CHARS)]
    complexity_level: int | None = None
    required_skills: Annotated[list[RequiredSkill], Field(max_length=MAX_SKILLS_PER_USER)] = []


class UserPayload(_Payload):
    """A candidate, in either shape."""

    id: int
    name: str
    skills: Annotated[list[UserSkill], Field(max_length=MAX_SKILLS_PER_USER)] = []
    badges: Annotated[list[UserBadge], Field(max_length=MAX_SKILLS_PER_USER)] = []


class RecommendRequest(_Payload):
    """Accepts both the legacy and the current request shape.

    Exactly one of `task` / `task_description` must be present. When both are
    sent, `task.description` wins and the flat one is ignored - the structured
    field is the forward-looking one.
    """

    task: TaskSpec | None = None
    task_description: Annotated[str | None, Field(max_length=MAX_TASK_DESCRIPTION_CHARS)] = None
    users: Annotated[list[UserPayload], Field(max_length=MAX_USERS)]
    max_candidates: int | None = Field(default=None, ge=1, le=MAX_USERS)

    @model_validator(mode="after")
    def _require_a_task(self) -> RecommendRequest:
        if self.task is None and self.task_description is None:
            raise ValueError("either 'task.description' or 'task_description' is required")
        return self

    @property
    def description(self) -> str:
        """The task text the engine scores against, whichever shape arrived."""
        if self.task is not None:
            return self.task.description
        # _require_a_task guarantees this branch has a value.
        assert self.task_description is not None
        return self.task_description


class MatchedSkill(BaseModel):
    """One skill that actually earned score, and at what level."""

    name: str
    user_level: int | None
    required_level: int
    fresh: bool


class ScoreComponents(BaseModel):
    """The four terms of the convex combination. Each is in [0, 1]."""

    coverage: float = Field(ge=0.0, le=1.0)
    proficiency_fit: float = Field(ge=0.0, le=1.0)
    freshness: float = Field(ge=0.0, le=1.0)
    text_sim: float = Field(ge=0.0, le=1.0)


class Explanation(BaseModel):
    """Why this candidate got this number.

    `matched_skills` holds the intersection with what the task asked for -
    not, as before Faz 3C, the candidate's entire skill list regardless of
    whether any of it was relevant. `components` are the raw terms, so the
    score can be recomputed from the response with the weights the envelope
    reports.
    """

    matched_skills: list[MatchedSkill]
    missing_skills: list[str]
    components: ScoreComponents


class Recommendation(BaseModel):
    """One scored candidate. Field ORDER is part of the wire contract.

    `match_score` is a 0-100 fit index: the convex combination in [0, 1],
    expressed as a percentage. It is NOT a probability of success and must
    not be presented as one - see docs/MATCHING.md, "Calibration".
    """

    user_id: int
    name: str
    match_score: float = Field(ge=0.0, le=100.0)
    matched_skills: list[str]
    explanation: Explanation


class RecommendResponse(BaseModel):
    """The response envelope. Field ORDER is part of the wire contract.

    `task`, `engine`, `weights` and `required_skills` are optional because
    the no-candidates short circuit returns `{"recommendations": []}` and
    nothing else. That asymmetry is pre-existing observable behavior pinned
    by a test, so it is reproduced exactly rather than tidied up.
    """

    task: str | None = None
    engine: str | None = None
    weights: dict[str, float] | None = None
    required_skills: list[str] | None = None
    recommendations: list[Recommendation]


class SkillTaxonomyHealth(BaseModel):
    """Taxonomy facts reported by /healthz.

    Faz 3D replaced `rows` with three counts. `rows` was the line count of an
    11-row CSV, and a line count is not a fact anyone can act on: it went up
    when a row was added and said nothing about whether the matcher could
    recognise anything. The alias table is now the only taxonomy, so the
    report describes it in the terms that decide whether matching works.

      concepts       canonical skills the matcher knows
      surface_forms  spellings that resolve to one of them, canonicals
                     included - this is the number that collapses to
                     something tiny when a table half-loads
      domains        distinct field labels in use (frontend, backend, ...)

    A truncated or wrong-shaped table is visible from outside the process as
    a collapsed `surface_forms`, which is what `rows` was meant to give and
    never did.
    """

    loaded: bool
    concepts: int
    surface_forms: int
    domains: int
    path: str


class HealthResponse(BaseModel):
    """/healthz payload."""

    status: str
    engine: str
    engine_version: str
    uptime_seconds: float
    taxonomy: SkillTaxonomyHealth
    signing_secret_configured: bool
