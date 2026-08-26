"""Grid search over the four scoring weights.

    python eval/tune_weights.py --dataset eval/fixtures/synthetic_ground_truth.json

This is how the numbers in `Weights` were chosen, and the reason they are
allowed to be called "tuned" rather than "magic": every candidate weight
vector in the grid is scored by the SAME harness that scores the baselines,
and the result is written into docs/MATCHING.md next to the runner-up.

WHAT THE GRID DELIBERATELY EXCLUDES

  Every weight is held at or above `MIN_WEIGHT`. A search allowed to hit
  zero would happily delete a whole component, and two of them are product
  requirements rather than free parameters: freshness at zero means an
  expired certification ranks level with a current one (there is a
  behavioural test that says it must not), and text_sim at zero means every
  candidate who covers the same skills is exactly tied, which the metric
  then punishes as an unranked pool. The measurement chooses INSIDE the
  constraints; it does not get to remove them.

READ THE WARNING THE REPORT PRINTS

  On a synthetic fixture of a handful of records, a grid search has far more
  degrees of freedom than the data can support. Anything it "finds" beyond a
  coarse ordering is noise. Treat the output as a sanity check that the
  weights are not obviously wrong, never as evidence that they are right.
"""

from __future__ import annotations

import argparse
import sys
from dataclasses import dataclass
from pathlib import Path

SERVICE_ROOT = Path(__file__).resolve().parents[1]

if str(SERVICE_ROOT) not in sys.path:
    sys.path.insert(0, str(SERVICE_ROOT))

from app.services.scoring import Weights  # noqa: E402
from eval.dataset import Dataset, DatasetError, load_dataset  # noqa: E402
from eval.metrics import DEFAULT_K, evaluate  # noqa: E402
from eval.rankers import build_engine_for_eval, current_ranker  # noqa: E402
from eval.run_eval import DEFAULT_ALIASES, DEFAULT_DATASET  # noqa: E402

# Weights move on a 0.05 lattice. Finer than that is false precision at any
# data volume this project has.
STEP = 0.05
MIN_WEIGHT = 0.05


@dataclass(frozen=True, slots=True)
class Trial:
    weights: Weights
    hit_at_k: float
    mrr: float
    saturated_rate: float


def grid(step: float = STEP, floor: float = MIN_WEIGHT) -> list[Weights]:
    """Every weight vector on the lattice that sums to 1 and clears the floor."""
    ticks = round(1.0 / step)
    low = round(floor / step)
    out: list[Weights] = []
    for coverage in range(low, ticks + 1):
        for proficiency in range(low, ticks + 1):
            for freshness in range(low, ticks + 1):
                text = ticks - coverage - proficiency - freshness
                if text < low:
                    continue
                out.append(
                    Weights(
                        coverage=round(coverage * step, 4),
                        proficiency_fit=round(proficiency * step, 4),
                        freshness=round(freshness * step, 4),
                        text_sim=round(text * step, 4),
                    )
                )
    return out


def run_grid(
    dataset: Dataset,
    aliases: Path,
    k: int = DEFAULT_K,
) -> list[Trial]:
    """Score every weight vector. Records are the clean ones, as everywhere else."""
    records = list(dataset.clean_records())
    trials: list[Trial] = []
    for weights in grid():
        engine = build_engine_for_eval(aliases, weights)
        result = evaluate("candidate", current_ranker(engine), records, k=k)
        trials.append(
            Trial(
                weights=weights,
                hit_at_k=result.hit_at_k,
                mrr=result.mrr,
                saturated_rate=result.saturated_rate,
            )
        )
    return trials


def rank_trials(trials: list[Trial]) -> list[Trial]:
    """Best first: MRR, then hit@k, then the LOWER saturation.

    Saturation breaks ties on purpose. Two weight vectors that rank the pool
    identically are not equally good if one of them presses more candidates
    against the top of the scale, because that is the failure 3C exists to
    fix and it is invisible to a ranking metric.
    """
    return sorted(trials, key=lambda t: (-t.mrr, -t.hit_at_k, t.saturated_rate))


def render(trials: list[Trial], k: int, top: int, default: Weights) -> str:
    ordered = rank_trials(trials)
    best = ordered[0]

    header = f"{'cov':>6}{'prof':>6}{'fresh':>7}{'text':>6}{f'  hit@{k}':>9}{'MRR':>8}{'sat.':>8}"
    lines = [
        f"{len(trials)} weight vectors on a {STEP} lattice, floor {MIN_WEIGHT}",
        "",
        header,
        "-" * len(header),
    ]
    for trial in ordered[:top]:
        weights = trial.weights
        lines.append(
            f"{weights.coverage:>6.2f}{weights.proficiency_fit:>6.2f}"
            f"{weights.freshness:>7.2f}{weights.text_sim:>6.2f}"
            f"{trial.hit_at_k:>9.3f}{trial.mrr:>8.3f}{trial.saturated_rate:>8.3f}"
        )

    ties = sum(1 for trial in trials if trial.mrr == best.mrr and trial.hit_at_k == best.hit_at_k)
    shipped = next(
        (trial for trial in trials if trial.weights == default),
        None,
    )

    lines.append("")
    lines.append(f"vectors tied on the best (hit@{k}, MRR): {ties} of {len(trials)}")
    if shipped is not None:
        lines.append(
            f"shipped default  cov {default.coverage:.2f} prof {default.proficiency_fit:.2f} "
            f"fresh {default.freshness:.2f} text {default.text_sim:.2f}  ->  "
            f"hit@{k} {shipped.hit_at_k:.3f}  MRR {shipped.mrr:.3f}  "
            f"sat. {shipped.saturated_rate:.3f}"
        )
    lines.append("")
    lines.append(
        "A large tie count means the fixture cannot separate these vectors: the "
        "ranking is being decided by something the weights do not control. Say so "
        "in the write-up instead of picking the top row and calling it optimal."
    )
    return "\n".join(lines)


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--dataset", type=Path, default=DEFAULT_DATASET)
    parser.add_argument("--aliases", type=Path, default=DEFAULT_ALIASES)
    parser.add_argument("--k", type=int, default=DEFAULT_K)
    parser.add_argument("--top", type=int, default=15, help="rows of the ranking to print")
    return parser


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)

    try:
        dataset = load_dataset(args.dataset)
    except DatasetError as exc:
        print(f"error: {exc}", file=sys.stderr)
        return 2

    print(f"dataset:  {dataset.origin}")
    print(f"source:   {dataset.source}")
    print(f"records:  {len(dataset.clean_records())} clean")
    if dataset.is_synthetic:
        print(
            "WARNING:  SYNTHETIC. A grid search on invented data finds the shape of "
            "the invention. These weights are a starting point, not a result."
        )
    print()

    trials = run_grid(dataset, args.aliases, k=args.k)
    print(render(trials, args.k, args.top, Weights()))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
