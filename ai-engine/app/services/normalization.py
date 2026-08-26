"""Collapse the two accepted request shapes into the engine's flat input.

The engine takes `(task_description, [ScoringUser(id, name, skills[str])])`
and nothing else. Everything the current schema added beyond that is carried
to the logs and dropped here, on purpose - see the note in
`app/schemas/matching.py` about Faz 3C.
"""

from __future__ import annotations

from typing import Any

from app.schemas.matching import RecommendRequest, UserPayload
from app.services.scoring import ScoringUser


def flatten_user(user: UserPayload) -> ScoringUser:
    """Flatten one candidate to the skill strings the engine scores.

    Badge names are appended to the skill list. That is not a new rule: the
    legacy contract had Laravel merge skills and badges into a single
    `skills` array before sending ("Laravel'den birleşik geliyor" in the
    original code), so keeping them merged here is what preserves behavior
    when the client moves to the structured shape. No de-duplication, again
    to match the old merged list exactly - a skill that is also a badge
    counts twice, as it always did.

    Order and original casing are preserved: this list is echoed back as
    `matched_skills`.
    """
    names = [skill.name for skill in user.skills]
    names.extend(badge.name for badge in user.badges)
    return ScoringUser(id=user.id, name=user.name, skills=names)


def to_scoring_users(request: RecommendRequest) -> list[ScoringUser]:
    """Flatten every candidate in the request."""
    return [flatten_user(user) for user in request.users]


def unused_fields_summary(request: RecommendRequest) -> dict[str, Any]:
    """Fields the client sent that the engine does not consume yet.

    Emitted as a log record so that, by the time Faz 3C switches them on,
    there is evidence of what clients actually populate in practice.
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
        "max_candidates": request.max_candidates,
        "skills_with_proficiency": len(proficiency_levels),
        "skills_with_expiry": expiring_skills,
        "badges_with_expiry": expiring_badges,
        "badge_count": sum(len(user.badges) for user in request.users),
    }
