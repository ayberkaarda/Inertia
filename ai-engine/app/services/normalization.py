"""Collapse the two accepted request shapes into the engine's input.

Faz 3A dropped everything but the skill NAME here, because the scorer could
not read anything else: proficiency, expiry and the task's own requirements
were validated, logged, and thrown away at this boundary. Faz 3C's scorer
reads all of them, so this module now carries them through instead.
"""

from __future__ import annotations

from typing import Any

from app.schemas.matching import RecommendRequest, UserPayload
from app.services.scoring import RequiredSkill, ScoringSkill, ScoringTask, ScoringUser


def flatten_user(user: UserPayload) -> ScoringUser:
    """Flatten one candidate to what the engine scores.

    Badges join the skill list. That is not a new rule: the legacy contract
    had Laravel merge skills and badges into a single `skills` array before
    sending, so keeping them merged is what preserves behaviour for clients
    that have not moved to the structured shape. A badge carries no
    proficiency level - it is an award, not a graded skill - so it arrives
    with `proficiency_level=None`, which the scorer reads as "meets the
    requirement, level unrecorded".

    Duplicates are NOT removed here. The scorer collapses a repeated concept
    to its strongest evidence (`MatchingEngine._held_skills`), which is the
    only place that can compare "react level 2" with "React badge".
    """
    skills = [
        ScoringSkill(
            name=skill.name,
            proficiency_level=skill.proficiency_level,
            expires_at=skill.expires_at,
        )
        for skill in user.skills
    ]
    skills.extend(
        ScoringSkill(name=badge.name, proficiency_level=None, expires_at=badge.expires_at)
        for badge in user.badges
    )
    return ScoringUser(id=user.id, name=user.name, skills=tuple(skills))


def to_scoring_users(request: RecommendRequest) -> list[ScoringUser]:
    """Flatten every candidate in the request."""
    return [flatten_user(user) for user in request.users]


def to_scoring_task(request: RecommendRequest) -> ScoringTask:
    """The task side, in whichever shape it arrived.

    The legacy payload has a description and nothing else, so it produces a
    task with no complexity and no required skills - which is exactly what
    it knows, and the engine falls back to reading the description.
    """
    if request.task is None:
        return ScoringTask(description=request.description)

    return ScoringTask(
        description=request.task.description,
        complexity_level=request.task.complexity_level,
        required_skills=tuple(
            RequiredSkill(name=skill.name, min_required_level=skill.min_required_level)
            for skill in request.task.required_skills
        ),
    )


def request_summary(request: RecommendRequest) -> dict[str, Any]:
    """What the client sent, for the log line.

    This used to be `unused_fields_summary`: a record of everything the
    engine ACCEPTED AND IGNORED, kept so that 3C would know what clients
    actually populate before switching them on. 3C switched them on, so the
    same counts now describe what the score was computed FROM. `max_candidates`
    is the one field still accepted and not acted on.
    """
    proficiency_levels = [
        skill.proficiency_level
        for user in request.users
        for skill in user.skills
        if skill.proficiency_level is not None
    ]
    expiring_skills = sum(
        1 for user in request.users for skill in user.skills if skill.expires_at is not None
    )
    expiring_badges = sum(
        1 for user in request.users for badge in user.badges if badge.expires_at is not None
    )
    return {
        "complexity_level": request.task.complexity_level if request.task else None,
        "required_skills": len(request.task.required_skills) if request.task else 0,
        "min_required_levels": (
            sum(1 for skill in request.task.required_skills if skill.min_required_level is not None)
            if request.task
            else 0
        ),
        # Still accepted, still not acted on: the engine returns every
        # candidate and lets the caller cut the list.
        "max_candidates": request.max_candidates,
        "skills_with_proficiency": len(proficiency_levels),
        "skills_with_expiry": expiring_skills,
        "badges_with_expiry": expiring_badges,
        "badge_count": sum(len(user.badges) for user in request.users),
    }
