"""Metric definitions. The justification for each choice is in the docstrings.

WHY hit@3 AND MRR, AND NOT NDCG OR precision@k.

  Every record has exactly ONE relevant candidate: the person the task was
  actually given to. That single fact rules out most of the ranking-metric
  catalogue.

  * NDCG needs GRADED relevance - "user A was a 3/5 fit, user B a 1/5". We
    have no such labels and no way to produce them without inventing them.
    Fed binary relevance, NDCG collapses into a monotone function of the
    reciprocal rank and reports the same information as MRR while looking
    more rigorous than the data supports.
  * precision@k with one positive is capped at 1/k, so precision@3 can never
    exceed 0.333 and a perfect ranker looks like a failing one. It measures
    k, not the ranker.
  * recall@k with one positive is exactly hit@k, so we call it hit@k.

  hit@3 answers the product question ("if we show three suggested people, is
  the right one among them?"). MRR answers the ranking question ("how far
  down the list is the right one?") and, unlike hit@k, it keeps moving when a
  change shuffles the top of the list without crossing the k boundary.

WHY RANKS ARE PESSIMISTIC UNDER TIES.

  The current engine saturates: a decent match hits the 100.0 clamp almost
  immediately, so ties at the top are common and they are the whole problem.
  If ties were broken by input order, a true assignee who happens to be sent
  first would count as rank 1 and the metric would report the pool ordering
  as if it were engine skill. So a candidate's rank is
  `1 + (candidates scoring strictly higher) + (candidates tied with them)`,
  minus one for themselves: the worst position they could occupy. A ranker
  that separates candidates is rewarded; a ranker that declares everyone
  equal scores as badly as it deserves to.

WHY THE SATURATION RATE IS REPORTED AT ALL.

  It is not a quality metric, it is a diagnosis. `saturated_rate` is the
  share of scored (task, candidate) pairs that land exactly on the 100.0
  cap, and `top_tie_rate` is the share of records whose best score is shared
  by more than one candidate. Both are expected to be high today and both
  are expected to FALL in Faz 3C. A rewrite that improves hit@3 while leaving
  saturation untouched has probably not fixed the underlying problem.
"""

from __future__ import annotations

from collections.abc import Sequence
from dataclasses import dataclass, field
from typing import Any

from eval.dataset import Record
from eval.rankers import Ranker

DEFAULT_K = 3
MAX_SCORE = 100.0

# Ten equal buckets over [0, 100]. 100.0 itself lands in the last bucket.
HISTOGRAM_BUCKETS = 10


@dataclass(frozen=True, slots=True)
class Result:
    """Everything one ranker scored on one dataset."""

    name: str
    records: int
    hit_at_k: float
    mrr: float
    saturated_rate: float
    top_tie_rate: float
    mean_score: float
    histogram: tuple[int, ...]
    k: int = DEFAULT_K
    ranks: tuple[int, ...] = field(default=())


def pessimistic_rank(scores: dict[int, float], target: int) -> int:
    """Worst position `target` could occupy given the scores. 1-based.

    Ties count AGAINST the ranker: two candidates on the same score both get
    the lower of the two positions. See the module docstring for why.
    """
    if target not in scores:
        raise KeyError(f"user {target} was not scored")

    target_score = scores[target]
    strictly_better = sum(1 for score in scores.values() if score > target_score)
    tied = sum(1 for score in scores.values() if score == target_score)
    return strictly_better + tied


def score_histogram(values: Sequence[float], buckets: int = HISTOGRAM_BUCKETS) -> tuple[int, ...]:
    """Counts per equal-width bucket over [0, 100]; 100.0 joins the top one."""
    counts = [0] * buckets
    width = MAX_SCORE / buckets
    for value in values:
        index = min(buckets - 1, max(0, int(value / width)))
        counts[index] += 1
    return tuple(counts)


def evaluate(name: str, ranker: Ranker, records: Sequence[Record], k: int = DEFAULT_K) -> Result:
    """Run one ranker over one set of records and reduce it to a `Result`."""
    if not records:
        return Result(
            name=name,
            records=0,
            hit_at_k=float("nan"),
            mrr=float("nan"),
            saturated_rate=float("nan"),
            top_tie_rate=float("nan"),
            mean_score=float("nan"),
            histogram=tuple([0] * HISTOGRAM_BUCKETS),
            k=k,
        )

    ranks: list[int] = []
    all_scores: list[float] = []
    saturated = 0
    top_ties = 0

    for record in records:
        scores = ranker(record)
        ranks.append(pessimistic_rank(scores, record.assigned_user_id))

        values = list(scores.values())
        all_scores.extend(values)
        saturated += sum(1 for value in values if value >= MAX_SCORE)

        best = max(values)
        if sum(1 for value in values if value == best) > 1:
            top_ties += 1

    return Result(
        name=name,
        records=len(records),
        hit_at_k=sum(1 for rank in ranks if rank <= k) / len(ranks),
        mrr=sum(1.0 / rank for rank in ranks) / len(ranks),
        # Saturation is only meaningful for rankers that emit a 0-100 score.
        # The two non-engine baselines emit ordinals, so their figure is not
        # comparable and the report says so rather than hiding the column.
        saturated_rate=saturated / len(all_scores),
        top_tie_rate=top_ties / len(records),
        mean_score=sum(all_scores) / len(all_scores),
        histogram=score_histogram(all_scores),
        k=k,
        ranks=tuple(ranks),
    )


def result_as_dict(result: Result) -> dict[str, Any]:
    """`Result` in a shape that survives `json.dump`."""
    return {
        "ranker": result.name,
        "records": result.records,
        f"hit_at_{result.k}": result.hit_at_k,
        "mrr": result.mrr,
        "saturated_rate": result.saturated_rate,
        "top_tie_rate": result.top_tie_rate,
        "mean_score": result.mean_score,
        "histogram": list(result.histogram),
    }
