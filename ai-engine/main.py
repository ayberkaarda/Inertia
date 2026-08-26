"""Application factory and ASGI entrypoint.

This module wires things together and does nothing else: configuration lives
in `app/core/config.py`, the wire contract in `app/schemas/`, the scoring
engine in `app/services/scoring.py`, and the routes in `app/routers/`.

There is deliberately NO CORS middleware. The previous version shipped
`allow_origins=["*"]` together with `allow_credentials=True` - a combination
browsers reject anyway - on a service that no browser ever calls. Its only
client is the Laravel backend, server to server. Adding CORS back would only
create a browser-reachable, credential-bearing attack surface for a use case
that does not exist.
"""

from __future__ import annotations

import logging
import time

from fastapi import FastAPI

from app.core.config import Settings, get_settings
from app.core.constants import ENGINE_VERSION
from app.core.logging import configure_logging
from app.middleware.hmac_auth import HmacAuthMiddleware
from app.middleware.request_id import RequestIdMiddleware
from app.routers import health, matching
from app.services.aliases import load_vocabulary, phrase_count
from app.services.scoring import build_engine

logger = logging.getLogger(__name__)


def create_app(settings: Settings | None = None) -> FastAPI:
    """Build the ASGI app.

    Raises `AliasError` if the skill alias table is missing or malformed.
    That is intentional: the service cannot score anything without it, so it
    refuses to start rather than matching nothing at all while reporting
    itself healthy.

    Faz 3D removed the second startup load. The service used to also require
    an 11-row taxonomy CSV that was never committed to the repository, so a
    fresh clone could not boot at all; its only remaining contribution to the
    score - the `category` column - now lives in the alias table as
    `domains`, and there is one taxonomy instead of two.
    """
    settings = settings or get_settings()
    configure_logging(settings.log_level)

    vocabulary = load_vocabulary(settings.skill_aliases_path)

    # Startup work, done once: this fits the TF-IDF vocabulary over the skill
    # corpus. Before 3C the vectorizer was fitted PER REQUEST over the
    # candidate pool, which cost a fit on every call and made each
    # candidate's score depend on who else was in the request.
    engine = build_engine(vocabulary)

    application = FastAPI(
        title="Inertia AI Talent Matrix Engine",
        version=ENGINE_VERSION,
        description=(
            "Internal service. Every route except /healthz and the docs "
            "requires an HMAC-SHA256 signature; see docs/MATCHING.md."
        ),
    )

    application.state.settings = settings
    application.state.vocabulary = vocabulary
    application.state.engine = engine
    application.state.started_at = time.monotonic()

    # Added last => runs first. Order matters: the correlation id must be
    # bound before the auth gate so that rejected requests are logged and
    # answered with one too.
    application.add_middleware(HmacAuthMiddleware, settings=settings)
    application.add_middleware(RequestIdMiddleware)

    application.include_router(health.router)
    application.include_router(matching.router)

    if not settings.ai_engine_secret:
        logger.error(
            "AI_ENGINE_SECRET is not set: every signed route will return 401. "
            "Set it in the environment; no development fallback secret exists.",
            extra={"skill_concepts": len(vocabulary.canonical_names)},
        )
    else:
        logger.info(
            "ai-engine started",
            extra={
                "engine_version": ENGINE_VERSION,
                "skill_concepts": len(vocabulary.canonical_names),
                "skill_forms": len(vocabulary.forms),
                "skill_domains": len(vocabulary.domain_names),
                "multi_word_forms": phrase_count(list(vocabulary.forms)),
                "weights": engine.weights.as_dict(),
            },
        )

    return application


app = create_app()
