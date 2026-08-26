"""Reading and validating an exported ground-truth dataset.

The file this module loads is produced by `php artisan ai:export-eval-dataset`
on the Laravel side. Its shape is documented in `docs/MATCHING.md`; the parts
that matter here are the per-record leakage flag and the candidate snapshots.

LEAKAGE, IN ONE PARAGRAPH, because every number downstream depends on it.
When a user joins a task, `JoinTaskAction` grants them the skills that task's
sprint requires. So a skill on a user's profile may be a CONSEQUENCE of the
assignment rather than a cause of it. Scoring a recommender on a profile that
already contains the answer measures nothing. The exporter drops skills
acquired after the assignment where it can prove the ordering, and marks the
record `unknown` where it cannot. This module refuses to hand `unknown`
records to the metrics code unless the caller opts in explicitly and accepts
that the resulting numbers are contaminated.
"""

from __future__ import annotations

import json
from dataclasses import dataclass
from pathlib import Path
from typing import Any

# Values the exporter writes into `record.leakage`.
LEAKAGE_CLEAN = "clean"
LEAKAGE_UNKNOWN = "unknown"

# Values the exporter writes into `source`. Anything not `real` must be
# labelled as such everywhere it is reported.
SOURCE_REAL = "real"
SOURCE_SYNTHETIC = "synthetic"

SUPPORTED_SCHEMA_VERSION = 1


class DatasetError(RuntimeError):
    """The dataset file is missing, malformed, or of an unsupported version."""


@dataclass(frozen=True, slots=True)
class Skill:
    """One row of `user_skill`, as it stood at the assignment date."""

    id: int | None
    name: str
    proficiency_level: int | None
    expires_at: str | None
    tasks_completed: int


@dataclass(frozen=True, slots=True)
class Candidate:
    """A user, with the skill profile they had when the task was assigned."""

    id: int
    name: str
    skills: tuple[Skill, ...]
    badges: tuple[str, ...]

    @property
    def total_proficiency(self) -> int:
        """Sum of proficiency levels; the "most senior" baseline ranks on this."""
        return sum(skill.proficiency_level or 0 for skill in self.skills)


@dataclass(frozen=True, slots=True)
class RequiredSkillRow:
    """One row of `card_skill`: what the task asks for, at what level.

    `min_required_level` was parsed away before Faz 3C - the engine could not
    read it, so the harness dropped it. It is kept now because the scorer
    prefers it over the card's complexity when deciding what level a
    requirement asks for.
    """

    name: str
    min_required_level: int | None = None


@dataclass(frozen=True, slots=True)
class Record:
    """One historical assignment: a task, its candidate pool, and who got it."""

    card_id: int
    description: str
    complexity_level: int | None
    required_skills: tuple[RequiredSkillRow, ...]
    assigned_user_id: int
    assignment_date: str | None
    leakage: str
    leakage_reasons: tuple[str, ...]
    candidates: tuple[Candidate, ...]

    @property
    def is_clean(self) -> bool:
        return self.leakage == LEAKAGE_CLEAN


@dataclass(frozen=True, slots=True)
class Dataset:
    """A whole exported file, plus where it came from."""

    source: str
    origin: Path
    note: str
    records: tuple[Record, ...]

    @property
    def is_synthetic(self) -> bool:
        return self.source != SOURCE_REAL

    def clean_records(self) -> tuple[Record, ...]:
        return tuple(record for record in self.records if record.is_clean)

    def unknown_records(self) -> tuple[Record, ...]:
        return tuple(record for record in self.records if not record.is_clean)


def _require(mapping: dict[str, Any], key: str, origin: Path) -> Any:
    if key not in mapping:
        raise DatasetError(f"{origin}: required key {key!r} is missing.")
    return mapping[key]


def _parse_skill(raw: dict[str, Any]) -> Skill:
    return Skill(
        id=raw.get("id"),
        name=str(raw["name"]),
        proficiency_level=raw.get("proficiency_level"),
        expires_at=raw.get("expires_at"),
        tasks_completed=int(raw.get("tasks_completed") or 0),
    )


def _parse_candidate(raw: dict[str, Any]) -> Candidate:
    return Candidate(
        id=int(raw["id"]),
        name=str(raw["name"]),
        skills=tuple(_parse_skill(skill) for skill in raw.get("skills", [])),
        badges=tuple(str(badge["name"]) for badge in raw.get("badges", [])),
    )


def _parse_record(raw: dict[str, Any], origin: Path) -> Record:
    candidates = tuple(_parse_candidate(user) for user in _require(raw, "candidates", origin))
    assigned = int(_require(raw, "assigned_user_id", origin))

    if all(candidate.id != assigned for candidate in candidates):
        # Without the true assignee in the pool there is no rank to measure,
        # and silently scoring the record would quietly deflate every metric.
        raise DatasetError(
            f"{origin}: card {raw.get('card_id')} names user {assigned} as the assignee "
            "but that user is not in its candidate pool."
        )

    leakage = str(raw.get("leakage", LEAKAGE_UNKNOWN))
    if leakage not in (LEAKAGE_CLEAN, LEAKAGE_UNKNOWN):
        raise DatasetError(f"{origin}: unrecognised leakage flag {leakage!r}.")

    return Record(
        card_id=int(_require(raw, "card_id", origin)),
        description=str(raw.get("description") or ""),
        complexity_level=raw.get("complexity_level"),
        required_skills=tuple(
            RequiredSkillRow(
                name=str(skill["name"]),
                min_required_level=skill.get("min_required_level"),
            )
            for skill in raw.get("required_skills", [])
        ),
        assigned_user_id=assigned,
        assignment_date=raw.get("assignment_date"),
        leakage=leakage,
        leakage_reasons=tuple(str(reason) for reason in raw.get("leakage_reasons", [])),
        candidates=candidates,
    )


def load_dataset(path: Path) -> Dataset:
    """Read and validate an exported dataset, or raise `DatasetError`."""
    if not path.is_file():
        raise DatasetError(
            f"No dataset at {path!s}. Generate one with "
            "`docker compose exec -T app php artisan ai:export-eval-dataset`, "
            "or point --dataset at the synthetic fixture."
        )

    try:
        payload = json.loads(path.read_text(encoding="utf-8"))
    except json.JSONDecodeError as exc:
        raise DatasetError(f"{path!s} is not valid JSON: {exc}") from exc

    if not isinstance(payload, dict):
        raise DatasetError(f"{path!s}: expected a JSON object at the top level.")

    version = payload.get("schema_version")
    if version != SUPPORTED_SCHEMA_VERSION:
        raise DatasetError(
            f"{path!s}: schema_version {version!r} is not supported "
            f"(this harness reads version {SUPPORTED_SCHEMA_VERSION})."
        )

    source = str(_require(payload, "source", path))
    records = tuple(_parse_record(raw, path) for raw in payload.get("records", []))

    return Dataset(
        source=source,
        origin=path,
        note=str(payload.get("note", "")),
        records=records,
    )
