"""Wire models for /api/recommend-user.

Two request shapes are accepted on the same endpoint:

  legacy  {"task_description": "...", "users": [{"id":1,"name":"Ada",
           "skills": ["react","javascript"]}]}
  current {"task": {"description": "...", "complexity_level": null,
           "required_skills": [...]}, "users": [{"id":1,"name":"Ada",
           "skills":[{"id":5,"name":"react","proficiency_level":3,...}],
           "badges":[...]}], "max_candidates": null}

They are normalized to one flat internal form (`ScoringUser`) before scoring.

FIELDS THE ENGINE DOES NOT READ YET - `complexity_level`,
`min_required_level`, `proficiency_level`, `expires_at`, `tasks_completed`,
`required_skills`, `max_candidates` - are accepted, validated and logged so
the Laravel client can start sending them today, but they are deliberately
NOT fed into the score. Consuming them is Faz 3C's job, gated behind the
measurement harness of Faz 3B; wiring them in now would change scores with
nothing in place to tell an improvement from a regression.
"""

from __future__ import annotations

from datetime import datetime
from typing import Annotated, Any

from pydantic import BaseModel, ConfigDict, Field, model_validator

# Hard ceilings. A single request is a synchronous TF-IDF fit over the whole
# corpus, so an unbounded `users` list is a trivially cheap way to pin a
# worker. Pydantic enforces this before any of our code runs.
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
    """A skill the task asks for. NOT used by the engine yet (Faz 3C)."""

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


class Recommendation(BaseModel):
    """One scored candidate. Field ORDER is part of the wire contract."""

    user_id: int
    name: str
    match_score: float
    matched_skills: list[str]


class RecommendResponse(BaseModel):
    """The response envelope. Field ORDER is part of the wire contract.

    `task` and `engine` are optional because the no-candidates short circuit
    returns `{"recommendations": []}` and nothing else. That asymmetry is
    pre-existing observable behavior pinned by a test, so it is reproduced
    exactly rather than tidied up.
    """

    task: str | None = None
    engine: str | None = None
    recommendations: list[Recommendation]


class SkillTaxonomyHealth(BaseModel):
    """Taxonomy facts reported by /healthz."""

    loaded: bool
    rows: int
    path: str


class HealthResponse(BaseModel):
    """/healthz payload."""

    status: str
    engine: str
    engine_version: str
    uptime_seconds: float
    taxonomy: SkillTaxonomyHealth
    signing_secret_configured: bool
