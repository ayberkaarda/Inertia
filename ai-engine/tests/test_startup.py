"""Startup contract: what the service refuses to do, and what it reports.

Two failure modes are guarded here, and both are the same shape: a process
that looks healthy while answering from data that is not there.

The first is historical. An early implementation WROTE a hardcoded eleven-row
sample CSV to disk whenever the real taxonomy was missing, then served scores
from it. Faz 3C replaced that with a hard refusal to start.

Faz 3D removed the CSV outright. It had one column left that reached a score
(`category`), that column moved into the alias table as `domains`, and the
file itself had never been committed to the repository - so the service that
"refused to start without its dataset" could not start from a fresh clone at
all. The alias table is now the only thing `create_app` loads, and the
refusal-to-start contract moved onto it whole: a missing, unparseable, empty
or self-contradictory table stops the process rather than producing a matcher
that recognises nothing and reports itself fine.
"""

from __future__ import annotations

from pathlib import Path

import pytest

from app.core.config import Settings
from app.services.aliases import AliasError
from main import create_app
from tests.conftest import TEST_SECRET, UnsignedClient

SERVICE_ROOT = Path(__file__).resolve().parents[1]
SHIPPED_ALIASES = SERVICE_ROOT / "data" / "skill_aliases.yaml"

MINIMAL_TABLE = """version: 1
skills:
  react: [reactjs]
  laravel: []
domains:
  frontend: [react]
  backend: [laravel]
"""


def settings_with(aliases_path: Path, **overrides: object) -> Settings:
    """A Settings instance built explicitly, not from the ambient environment."""
    return Settings(
        ai_engine_secret=TEST_SECRET,
        skill_aliases_path=aliases_path,
        log_level="WARNING",
        **overrides,  # type: ignore[arg-type]
    )


def write_table(tmp_path: Path, body: str = MINIMAL_TABLE) -> Path:
    path = tmp_path / "aliases.yaml"
    path.write_text(body, encoding="utf-8")
    return path


def test_missing_alias_table_aborts_startup(tmp_path: Path) -> None:
    """No table -> the app refuses to be built. It must NOT generate one."""
    missing = tmp_path / "nope.yaml"

    with pytest.raises(AliasError) as excinfo:
        create_app(settings_with(missing))

    assert str(missing) in str(excinfo.value)
    # The whole point: nothing was written to fill the gap.
    assert not missing.exists()


def test_an_empty_vocabulary_aborts_startup(tmp_path: Path) -> None:
    """A table that parses but declares no skills is just as fatal.

    It would start, pass every health check, and match nothing forever.
    """
    empty = write_table(tmp_path, "version: 1\nskills: {}\n")

    with pytest.raises(AliasError, match="matches nothing"):
        create_app(settings_with(empty))


def test_unparseable_alias_table_aborts_startup(tmp_path: Path) -> None:
    """A corrupt file surfaces as AliasError, not a raw YAML traceback."""
    broken = write_table(tmp_path, "version: 1\nskills: [this is not a mapping\n")

    with pytest.raises(AliasError):
        create_app(settings_with(broken))


def test_a_domain_naming_an_unknown_skill_aborts_startup(tmp_path: Path) -> None:
    """A typo in `domains` fails OPEN, so it has to fail at startup.

    An unrecognised name would simply never be applied to anybody, which is
    indistinguishable from "this concept has no domain" and invisible in any
    test that does not already know to look for it.
    """
    typo = write_table(
        tmp_path,
        "version: 1\nskills:\n  react: []\ndomains:\n  frontend: [raect]\n",
    )

    with pytest.raises(AliasError, match="not a canonical skill"):
        create_app(settings_with(typo))


def test_valid_table_starts_and_reports_what_it_loaded(tmp_path: Path) -> None:
    """/healthz reports the live vocabulary, so a truncated table is visible."""
    app = create_app(settings_with(write_table(tmp_path)))

    with UnsignedClient(app) as client:
        body = client.get("/healthz").json()

    assert body["status"] == "ok"
    taxonomy = body["taxonomy"]
    assert taxonomy["loaded"] is True
    # Two canonical skills, three surface forms (both canonicals + `reactjs`),
    # two domains. Counted from the loaded vocabulary, not from the file.
    assert taxonomy["concepts"] == 2
    assert taxonomy["surface_forms"] == 3
    assert taxonomy["domains"] == 2
    assert taxonomy["path"] == str(tmp_path / "aliases.yaml")
    assert body["signing_secret_configured"] is True
    assert body["uptime_seconds"] >= 0


def test_healthz_reports_the_shipped_table() -> None:
    """The table committed to the repo must satisfy the loader's contract.

    Unlike its predecessor, this file IS in the repository, so this assertion
    means something on a fresh clone.
    """
    app = create_app(settings_with(SHIPPED_ALIASES))

    with UnsignedClient(app) as client:
        taxonomy = client.get("/healthz").json()["taxonomy"]

    assert taxonomy["concepts"] > 50
    assert taxonomy["surface_forms"] > taxonomy["concepts"]
    assert taxonomy["domains"] > 0


def test_no_secret_still_boots_but_refuses_every_signed_route(tmp_path: Path) -> None:
    """Missing AI_ENGINE_SECRET must fail CLOSED, not fall back to a default.

    The service still starts - /healthz has to stay reachable so an operator
    can see WHY it is rejecting everything, and a crash-loop would just hide
    the reason in restart noise - but nothing signed gets through, and
    /healthz says the secret is missing.
    """
    app = create_app(
        Settings(
            ai_engine_secret="",
            skill_aliases_path=write_table(tmp_path),
            log_level="CRITICAL",
        ),
    )

    with UnsignedClient(app) as client:
        health = client.get("/healthz")
        scored = client.post(
            "/api/recommend-user",
            json={"task_description": "react", "users": []},
        )

    assert health.status_code == 200
    assert health.json()["signing_secret_configured"] is False
    assert scored.status_code == 401


def test_settings_defaults_are_the_documented_ones(monkeypatch: pytest.MonkeyPatch) -> None:
    """The contract in docs/MATCHING.md names these values; pin them here.

    The environment is cleared first - conftest sets LOG_LEVEL for the test
    run, and a default test that reads the ambient environment tests nothing.
    """
    for name in ("PORT", "LOG_LEVEL", "SIGNATURE_TOLERANCE_SECONDS", "SKILL_ALIASES_PATH"):
        monkeypatch.delenv(name, raising=False)

    settings = Settings(ai_engine_secret="x")

    assert settings.signature_tolerance_seconds == 300
    assert settings.port == 5000
    assert settings.log_level == "INFO"
    assert settings.skill_aliases_path.name == "skill_aliases.yaml"


def test_taxonomy_path_is_gone(monkeypatch: pytest.MonkeyPatch) -> None:
    """Faz 3D removed the setting; setting it must not resurrect a second load.

    `Settings` ignores unknown environment variables (`extra="ignore"`), so a
    deployment that still exports TAXONOMY_PATH keeps working instead of
    crash-looping on an unknown field. This pins that it is ignored rather
    than honoured - a stale value must not send the service looking for a
    file that no longer has a loader.
    """
    monkeypatch.setenv("TAXONOMY_PATH", "/nonexistent/whatever.csv")

    settings = Settings(ai_engine_secret="x")

    assert not hasattr(settings, "taxonomy_path")
    create_app(settings_with(SHIPPED_ALIASES))


def test_no_cors_middleware_is_installed(tmp_path: Path) -> None:
    """This service has no browser clients; a CORS layer would only add risk.

    The previous version shipped `allow_origins=["*"]` together with
    `allow_credentials=True`. Asserting on the absence keeps someone from
    "restoring" it as a fix for an unrelated client bug.
    """
    app = create_app(settings_with(write_table(tmp_path)))

    installed: set[str] = {
        getattr(middleware.cls, "__name__", "") for middleware in app.user_middleware
    }
    assert "CORSMiddleware" not in installed

    with UnsignedClient(app) as client:
        response = client.get("/healthz", headers={"Origin": "https://evil.example"})

    assert "access-control-allow-origin" not in response.headers
