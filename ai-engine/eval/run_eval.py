"""Run every ranker over a ground-truth dataset and print the comparison.

    python eval/run_eval.py --dataset eval/fixtures/synthetic_ground_truth.json

Defaults to the real export at `eval/data/ground_truth.json` and fails with
an actionable message when it is not there, rather than quietly falling back
to the synthetic fixture - a metric table that does not say which dataset it
came from is worse than no table.

Leakage policy: only records the exporter could prove clean are scored. Pass
`--include-leakage-unknown` to score the rest as well; every line of output
is then stamped CONTAMINATED, because on those records a candidate's skill
profile may be a consequence of the assignment being measured. See
`docs/MATCHING.md`, section "Evaluation".
"""

from __future__ import annotations

import argparse
import json
import math
import sys
from pathlib import Path

SERVICE_ROOT = Path(__file__).resolve().parents[1]

# Run as a script (`python eval/run_eval.py`) Python puts `eval/` on the path,
# not the service root, so `import eval.dataset` fails. Prepend the root so the
# documented invocation works alongside `python -m eval.run_eval`.
if str(SERVICE_ROOT) not in sys.path:
    sys.path.insert(0, str(SERVICE_ROOT))

from eval.dataset import SOURCE_REAL, Dataset, DatasetError, Record, load_dataset  # noqa: E402
from eval.metrics import DEFAULT_K, Result, evaluate, result_as_dict  # noqa: E402
from eval.rankers import DEFAULT_RANDOM_SEED, build_rankers  # noqa: E402

DEFAULT_DATASET = SERVICE_ROOT / "eval" / "data" / "ground_truth.json"
DEFAULT_ALIASES = SERVICE_ROOT / "data" / "skill_aliases.yaml"

# Rankers whose output is an ordinal, not a 0-100 match score. Reporting a
# saturation rate for them would invite a comparison that does not exist.
ORDINAL_RANKERS = frozenset({"random", "most_senior"})


def _format(value: float) -> str:
    return "n/a" if math.isnan(value) else f"{value:.3f}"


def render_table(results: list[Result], k: int) -> str:
    header = f"{'ranker':<20}{'records':>9}{f'hit@{k}':>9}{'MRR':>8}{'sat.':>8}{'top-tie':>9}"
    lines = [header, "-" * len(header)]
    for result in results:
        saturation = "-" if result.name in ORDINAL_RANKERS else _format(result.saturated_rate)
        lines.append(
            f"{result.name:<20}{result.records:>9}{_format(result.hit_at_k):>9}"
            f"{_format(result.mrr):>8}{saturation:>8}{_format(result.top_tie_rate):>9}"
        )
    return "\n".join(lines)


def render_histograms(results: list[Result]) -> str:
    lines = ["", "score distribution (10 buckets over 0-100, engine rankers only)"]
    for result in results:
        if result.name in ORDINAL_RANKERS:
            continue
        total = sum(result.histogram) or 1
        cells = " ".join(f"{count:>4}" for count in result.histogram)
        top_share = result.histogram[-1] / total
        lines.append(f"  {result.name:<18} {cells}   (90-100 bucket: {top_share:.1%})")
    lines.append("  buckets:           " + " ".join(f"{i * 10:>4}" for i in range(10)))
    return "\n".join(lines)


def provenance_banner(dataset: Dataset, scored: int, contaminated: bool) -> list[str]:
    lines = [
        f"dataset:  {dataset.origin}",
        f"source:   {dataset.source}",
        f"records:  {len(dataset.records)} exported, {scored} scored",
    ]
    if dataset.source != SOURCE_REAL:
        lines.append(
            "WARNING:  this dataset is SYNTHETIC. The numbers below exercise the "
            "harness; they say nothing about real-world quality."
        )
    if contaminated:
        lines.append(
            "WARNING:  CONTAMINATED - records with unprovable leakage are included. "
            "Skill profiles may reflect the assignment being measured."
        )
    if dataset.note:
        lines.append(f"note:     {dataset.note}")
    return lines


def select_records(dataset: Dataset, include_unknown: bool) -> tuple[list[Record], bool]:
    """Records to score, and whether the selection is contaminated."""
    if include_unknown:
        return list(dataset.records), bool(dataset.unknown_records())
    return list(dataset.clean_records()), False


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--dataset", type=Path, default=DEFAULT_DATASET)
    parser.add_argument("--aliases", type=Path, default=DEFAULT_ALIASES)
    parser.add_argument("--k", type=int, default=DEFAULT_K, help="k for hit@k (default 3)")
    parser.add_argument("--seed", type=int, default=DEFAULT_RANDOM_SEED)
    parser.add_argument(
        "--include-leakage-unknown",
        action="store_true",
        help="also score records whose leakage could not be ruled out (contaminates the result)",
    )
    parser.add_argument("--json", type=Path, default=None, help="also write the report here")
    return parser


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)

    try:
        dataset = load_dataset(args.dataset)
    except DatasetError as exc:
        print(f"error: {exc}", file=sys.stderr)
        return 2

    records, contaminated = select_records(dataset, args.include_leakage_unknown)
    banner = provenance_banner(dataset, len(records), contaminated)
    print("\n".join(banner))
    print()

    if not records:
        unknown = len(dataset.unknown_records())
        print(
            "No scorable records. "
            f"{unknown} record(s) carry an unprovable leakage flag and were excluded.\n"
            "There is nothing to measure here; that is a finding about the data, "
            "not a metric. Do NOT substitute the synthetic fixture and report the "
            "result as real.",
            file=sys.stderr,
        )
        return 1

    rankers = build_rankers(args.aliases, seed=args.seed)
    results = [evaluate(name, ranker, records, k=args.k) for name, ranker in rankers.items()]

    print(render_table(results, args.k))
    print(render_histograms(results))

    if args.json is not None:
        report = {
            "aliases": str(args.aliases),
            "dataset": str(dataset.origin),
            "source": dataset.source,
            "synthetic": dataset.is_synthetic,
            "contaminated": contaminated,
            "records_exported": len(dataset.records),
            "records_scored": len(records),
            "k": args.k,
            "seed": args.seed,
            "results": [result_as_dict(result) for result in results],
        }
        args.json.parent.mkdir(parents=True, exist_ok=True)
        args.json.write_text(
            json.dumps(report, indent=2, sort_keys=True, ensure_ascii=False) + "\n",
            encoding="utf-8",
        )
        print(f"\nwrote {args.json}")

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
