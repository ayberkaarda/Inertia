"""Loading of the skill taxonomy CSV (skill_name, category, weight).

Fail-fast on purpose. The previous implementation WROTE a small hardcoded
sample CSV to disk when the real file was missing. That is three problems in
one: it crashes on a read-only filesystem, it races when more than one
worker boots at the same time, and - worst - it lets the service come up
happily scoring against eleven made-up rows while looking healthy. A missing
dataset is a deployment fault; the only safe response is to refuse to start.
"""

from __future__ import annotations

from pathlib import Path

import pandas as pd

REQUIRED_COLUMNS = ("skill_name", "category", "weight")


class TaxonomyError(RuntimeError):
    """The taxonomy could not be loaded. Raised during startup, never per-request."""


def load_taxonomy(path: Path) -> pd.DataFrame:
    """Read the taxonomy CSV, or raise `TaxonomyError` with an actionable message."""
    if not path.is_file():
        raise TaxonomyError(
            f"Skill taxonomy CSV not found at {path!s}. "
            "The service will not start without it: set TAXONOMY_PATH to the "
            "dataset, or mount it at that location. No sample data is generated."
        )

    try:
        frame = pd.read_csv(path)
    except Exception as exc:  # noqa: BLE001 - re-raised as a typed startup error
        raise TaxonomyError(f"Skill taxonomy CSV at {path!s} could not be parsed: {exc}") from exc

    missing = [column for column in REQUIRED_COLUMNS if column not in frame.columns]
    if missing:
        raise TaxonomyError(
            f"Skill taxonomy CSV at {path!s} is missing required column(s): {', '.join(missing)}."
        )

    return frame
