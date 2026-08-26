"""Startup contract: what the service refuses to do, and what it reports.

The previous implementation WROTE a hardcoded eleven-row sample CSV to disk
whenever the real taxonomy was missing, then served scores from it. That is
the failure mode these tests exist to prevent: a service that looks healthy
while answering from invented data.
"""

from __future__ import annotations

from pathlib import Path

import pytest

from app.core.config import Settings
from app.services.taxonomy import TaxonomyError, load_taxonomy
from main import create_app
from tests.conftest import TEST_SECRET, UnsignedClient


def settings_with(taxonomy_path: Path, **overrides: object) -> Settings:
    """A Settings instance built explicitly, not from the ambient environment."""
    return Settings(
        ai_engine_secret=TEST_SECRET,
        taxonomy_path=taxonomy_path,
        log_level="WARNING",
        **overrides,  # type: ignore[arg-type]
    )


def test_missing_taxonomy_aborts_startup(tmp_path: Path) -> None:
    """No CSV -> the app refuses to be built. It must NOT generate one."""
    missing = tmp_path / "nope.csv"

    with pytest.raises(TaxonomyError) as excinfo:
        create_app(settings_with(missing))

    assert str(missing) in str(excinfo.value)
    # The whole point: nothing was written to fill the gap.
    assert not missing.exists()


def test_taxonomy_missing_required_columns_aborts_startup(tmp_path: Path) -> None:
    """A CSV that parses but has the wrong columns is just as fatal.

    Every scoring lookup is guarded by `if "category" in columns`, so a
    wrong-schema file would silently degrade to "no skill ever matches"
    instead of failing.
    """
    wrong = tmp_path / "wrong.csv"
    wrong.write_text("name,cat,w\nreact,frontend,1.2\n", encoding="utf-8")

    with pytest.raises(TaxonomyError) as excinfo:
        create_app(settings_with(wrong))

    message = str(excinfo.value)
    assert "skill_name" in message and "category" in message and "weight" in message


def test_unparseable_taxonomy_aborts_startup(tmp_path: Path) -> None:
    """A corrupt file surfaces as TaxonomyError, not a raw pandas traceback."""
    broken = tmp_path / "broken.csv"
    broken.write_bytes(b"\x00\x01\x02 not a csv at all")

    with pytest.raises(TaxonomyError):
        create_app(settings_with(broken))


def test_valid_taxonomy_starts_and_reports_its_row_count(tmp_path: Path) -> None:
    """/healthz reports the real row count, so a truncated dataset is visible."""
    csv = tmp_path / "taxonomy.csv"
    csv.write_text(
        "skill_name,category,weight\nreact,frontend,1.2\nlaravel,backend,1.3\n",
        encoding="utf-8",
    )

    app = create_app(settings_with(csv))
    with UnsignedClient(app) as client:
        body = client.get("/healthz").json()

    assert body["status"] == "ok"
    assert body["taxonomy"]["rows"] == 2
    assert body["taxonomy"]["path"] == str(csv)
    assert body["signing_secret_configured"] is True
    assert body["uptime_seconds"] >= 0


def test_load_taxonomy_reads_the_checked_in_dataset() -> None:
    """The dataset committed to the repo must satisfy the loader's contract."""
    frame = load_taxonomy(Settings().taxonomy_path)

    assert len(frame) > 0
    assert {"skill_name", "category", "weight"} <= set(frame.columns)


def test_no_secret_still_boots_but_refuses_every_signed_route(tmp_path: Path) -> None:
    """Missing AI_ENGINE_SECRET must fail CLOSED, not fall back to a default.

    The service still starts - /healthz has to stay reachable so an operator
    can see WHY it is rejecting everything, and a crash-loop would just hide
    the reason in restart noise - but nothing signed gets through, and
    /healthz says the secret is missing.
    """
    csv = tmp_path / "taxonomy.csv"
    csv.write_text("skill_name,category,weight\nreact,frontend,1.2\n", encoding="utf-8")

    app = create_app(
        Settings(ai_engine_secret="", taxonomy_path=csv, log_level="CRITICAL"),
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
    for name in ("PORT", "LOG_LEVEL", "SIGNATURE_TOLERANCE_SECONDS", "TAXONOMY_PATH"):
        monkeypatch.delenv(name, raising=False)

    settings = Settings(ai_engine_secret="x")

    assert settings.signature_tolerance_seconds == 300
    assert settings.port == 5000
    assert settings.log_level == "INFO"
    assert settings.taxonomy_path.name == "extended_skill_task_assignment.csv"


def test_no_cors_middleware_is_installed(tmp_path: Path) -> None:
    """This service has no browser clients; a CORS layer would only add risk.

    The previous version shipped `allow_origins=["*"]` together with
    `allow_credentials=True`. Asserting on the absence keeps someone from
    "restoring" it as a fix for an unrelated client bug.
    """
    csv = tmp_path / "taxonomy.csv"
    csv.write_text("skill_name,category,weight\nreact,frontend,1.2\n", encoding="utf-8")

    app = create_app(settings_with(csv))

    installed: set[str] = {
        getattr(middleware.cls, "__name__", "") for middleware in app.user_middleware
    }
    assert "CORSMiddleware" not in installed

    with UnsignedClient(app) as client:
        response = client.get("/healthz", headers={"Origin": "https://evil.example"})

    assert "access-control-allow-origin" not in response.headers
