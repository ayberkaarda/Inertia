"""Process configuration, read once from the environment at startup.

Everything the service needs to run is declared here and nowhere else, so
that a misconfigured deployment fails at a single, obvious place instead of
halfway through a request.

Deliberate non-decision: `ai_engine_secret` has an empty default rather than
a hardcoded development secret. A baked-in fallback secret is worse than no
secret at all - it silently authenticates anybody who read the source. When
it is empty the service still starts (so /healthz and /docs stay reachable
and the container does not crash-loop), but it logs a startup error and
every signature-protected request is rejected with 401. Fail closed, loudly.
"""

from __future__ import annotations

from pathlib import Path

from pydantic import Field
from pydantic_settings import BaseSettings, SettingsConfigDict

# .../ai-engine/app/core/config.py -> .../ai-engine
_SERVICE_ROOT = Path(__file__).resolve().parents[2]

DEFAULT_SKILL_ALIASES_PATH = _SERVICE_ROOT / "data" / "skill_aliases.yaml"


class Settings(BaseSettings):
    """Environment-backed settings. Field name == env var name, case-insensitive."""

    model_config = SettingsConfigDict(
        env_file=None,
        case_sensitive=False,
        extra="ignore",
    )

    ai_engine_secret: str = Field(
        default="",
        description="Shared secret for HMAC request signing. Empty => every signed route 401s.",
    )
    port: int = Field(default=5000, ge=1, le=65535)
    skill_aliases_path: Path = Field(
        default=DEFAULT_SKILL_ALIASES_PATH,
        description=(
            "The taxonomy: canonical skills, their surface forms and their "
            "domains. Missing => the service refuses to start. Since Faz 3D "
            "this is the ONLY data file the service loads; TAXONOMY_PATH and "
            "the CSV it pointed at are gone."
        ),
    )
    log_level: str = Field(default="INFO")
    signature_tolerance_seconds: int = Field(default=300, ge=1)


def get_settings() -> Settings:
    """Build a Settings instance from the current environment.

    Not cached on purpose: tests build apps with different environments in
    the same process, and an lru_cache here would leak the first one.
    """
    return Settings()
