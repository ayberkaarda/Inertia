"""POST /api/recommend-user - the one scoring route."""

from __future__ import annotations

import logging
from typing import Any

from fastapi import APIRouter, Request

from app.schemas.matching import RecommendRequest
from app.services.normalization import request_summary, to_scoring_task, to_scoring_users
from app.services.scoring import MatchingEngine

logger = logging.getLogger(__name__)

router = APIRouter(tags=["matching"])


@router.post(
    "/api/recommend-user",
    # No `response_model`: the envelope is returned as the engine builds it,
    # including the no-candidates short circuit that omits `task` and
    # `engine` entirely. `RecommendResponse` documents the shape (and is
    # asserted against in the tests); letting FastAPI re-project the dict
    # through it would risk reordering keys or filling in nulls.
    response_model=None,
    summary="Rank candidates against a task description",
)
def recommend_user(payload: RecommendRequest, request: Request) -> dict[str, Any]:
    """Normalize either request shape, then score.

    The engine is built once at startup (`main.create_app`) and read off
    `app.state`; nothing here fits a vectorizer or loads a file per request.
    """
    users = to_scoring_users(payload)
    task = to_scoring_task(payload)

    logger.info(
        "scoring request",
        extra={
            "shape": "structured" if payload.task is not None else "legacy",
            "user_count": len(users),
            "fields": request_summary(payload),
        },
    )

    engine: MatchingEngine = request.app.state.engine
    return engine.score(task, users)
