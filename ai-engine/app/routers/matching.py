"""POST /api/recommend-user - the one scoring route."""

from __future__ import annotations

import logging
from typing import Any

from fastapi import APIRouter, Request

from app.schemas.matching import RecommendRequest
from app.services.normalization import to_scoring_users, unused_fields_summary
from app.services.scoring import recommend

logger = logging.getLogger(__name__)

router = APIRouter(tags=["matching"])


@router.post(
    "/api/recommend-user",
    # No `response_model`: the success envelope must stay byte-identical to
    # the pre-refactor output, including the no-candidates short circuit that
    # omits `task` and `engine` entirely. `RecommendResponse` documents the
    # shape (and is asserted against in the tests); letting FastAPI re-project
    # the dict through it would risk reordering keys or filling in nulls.
    response_model=None,
    summary="Rank candidates against a task description",
)
def recommend_user(payload: RecommendRequest, request: Request) -> dict[str, Any]:
    """Normalize either request shape, then score with the untouched engine."""
    users = to_scoring_users(payload)

    logger.info(
        "scoring request",
        extra={
            "shape": "structured" if payload.task is not None else "legacy",
            "user_count": len(users),
            # Accepted, logged, and NOT scored on. Faz 3C consumes these.
            "unused_fields": unused_fields_summary(payload),
        },
    )

    return recommend(payload.description, users, request.app.state.taxonomy)
