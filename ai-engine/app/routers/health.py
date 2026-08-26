"""Liveness/readiness endpoint. Deliberately unsigned.

`/healthz` has to answer before anything else is known to work - including
the shared secret - so an orchestrator can tell "process is up but
misconfigured" from "process is down". It exposes no candidate data.
"""

from __future__ import annotations

import time

from fastapi import APIRouter, Request

from app.core.constants import ENGINE_NAME, ENGINE_VERSION
from app.schemas.matching import HealthResponse, SkillTaxonomyHealth

router = APIRouter(tags=["health"])


@router.get("/healthz", response_model=HealthResponse, summary="Service health")
def healthz(request: Request) -> HealthResponse:
    """Report taxonomy size, engine version, uptime and whether signing is configured."""
    state = request.app.state
    vocabulary = state.vocabulary
    return HealthResponse(
        status="ok",
        engine=ENGINE_NAME,
        engine_version=ENGINE_VERSION,
        uptime_seconds=round(time.monotonic() - state.started_at, 3),
        # Reported off the loaded vocabulary rather than off the file, so the
        # numbers describe what the process is actually matching with. If the
        # table ever half-loads, `surface_forms` collapses and that is visible
        # here without shelling into the container.
        taxonomy=SkillTaxonomyHealth(
            loaded=True,
            concepts=len(vocabulary.canonical_names),
            surface_forms=len(vocabulary.forms),
            domains=len(vocabulary.domain_names),
            path=str(state.settings.skill_aliases_path),
        ),
        # False here means every signed route is returning 401. Surfaced so a
        # broken deployment is visible from the outside instead of looking
        # like a client bug.
        signing_secret_configured=bool(state.settings.ai_engine_secret),
    )
