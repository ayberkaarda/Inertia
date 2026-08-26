"""Tests for the evaluation harness itself.

A measuring instrument that has never been checked against a known quantity
is not a measuring instrument. Faz 3C is going to point at numbers this code
produces and say "the rewrite improved things"; before that claim can carry
any weight, the metric code has to be shown to compute what it says it does
on inputs whose answers are worked out by hand here.

The synthetic fixture is what makes this file runnable at all. The production
database holds zero completed assignments, so there is no real dataset to
test against - see `docs/MATCHING.md`. Everything below that touches
`eval/fixtures/synthetic_ground_truth.json` is testing the HARNESS, never the
recommender's quality, and no number produced here should ever be quoted as
evidence about real-world matching.
"""

from __future__ import annotations

import json
from pathlib import Path
from typing import Any

import pandas as pd
import pytest

from app.services.aliases import load_vocabulary
from app.services.scoring import ScoringUser as LiveScoringUser
from app.services.scoring import build_engine
from eval.dataset import LEAKAGE_CLEAN, SOURCE_SYNTHETIC, DatasetError, load_dataset
from eval.frozen.scoring_3a import ScoringUser as FrozenScoringUser
from eval.frozen.scoring_3a import recommend as frozen_recommend
from eval.metrics import evaluate, pessimistic_rank, score_histogram
from eval.rankers import build_rankers, most_senior_ranker, random_ranker
from eval.run_eval import main

SERVICE_ROOT = Path(__file__).resolve().parents[1]
FIXTURE = SERVICE_ROOT / "eval" / "fixtures" / "synthetic_ground_truth.json"
# The frozen 3A baseline still reads a taxonomy DataFrame - it is a
# vendored copy of an engine that took one. See eval/fixtures/README.md.
FROZEN_TAXONOMY = SERVICE_ROOT / "eval" / "fixtures" / "taxonomy_3a.csv"
ALIASES = SERVICE_ROOT / "data" / "skill_aliases.yaml"


# ---------------------------------------------------------------------------
# Ranks and ties
# ---------------------------------------------------------------------------


def test_a_unique_top_score_is_rank_one() -> None:
    assert pessimistic_rank({1: 90.0, 2: 50.0, 3: 10.0}, 1) == 1


def test_ties_are_counted_against_the_ranker() -> None:
    """Three-way tie at the top means rank 3, not rank 1.

    This is the single most consequential decision in the harness. The current
    engine saturates at 100.0, so ties at the top are the normal case; if a tie
    resolved optimistically, a ranker that gave every candidate 100.0 would
    score a perfect hit@3 while having ranked nothing at all.
    """
    tied = {1: 100.0, 2: 100.0, 3: 100.0}

    assert [pessimistic_rank(tied, user) for user in tied] == [3, 3, 3]


def test_a_tie_below_the_leader_still_counts_the_leader() -> None:
    assert pessimistic_rank({1: 100.0, 2: 50.0, 3: 50.0}, 3) == 3


def test_ranking_an_unscored_user_is_an_error_not_a_default() -> None:
    """Silently defaulting would deflate every metric without saying so."""
    with pytest.raises(KeyError):
        pessimistic_rank({1: 10.0}, 2)


# ---------------------------------------------------------------------------
# Histogram
# ---------------------------------------------------------------------------


def test_the_score_cap_lands_in_the_top_bucket() -> None:
    """100.0 must not fall off the end of a [0, 100) bucketing.

    The saturation figure is the whole reason the histogram exists, so an
    off-by-one that dropped the cap would hide exactly what it is meant to show.
    """
    assert score_histogram([100.0])[-1] == 1


def test_histogram_buckets_are_ten_wide() -> None:
    assert score_histogram([0.0, 9.9, 10.0, 99.9]) == (2, 1, 0, 0, 0, 0, 0, 0, 0, 1)


# ---------------------------------------------------------------------------
# Metrics on a hand-worked example
# ---------------------------------------------------------------------------


def test_metrics_match_a_hand_computed_example() -> None:
    """Two records, ranks 1 and 4, checked against arithmetic done on paper."""
    dataset = load_dataset(FIXTURE)
    records = dataset.clean_records()[:2]

    placements = {records[0].card_id: 1, records[1].card_id: 4}

    def staged(record: Any) -> dict[int, float]:
        # Put the true assignee at the wanted position, everyone else above it.
        target = placements[record.card_id]
        scores: dict[int, float] = {}
        position = 1
        for candidate in record.candidates:
            if candidate.id == record.assigned_user_id:
                continue
            scores[candidate.id] = 100.0 - (position if position < target else position + 1)
            position += 1
        scores[record.assigned_user_id] = 100.0 - target
        return scores

    result = evaluate("staged", staged, records, k=3)

    assert result.ranks == (1, 4)
    assert result.hit_at_k == pytest.approx(0.5)  # rank 1 hits, rank 4 does not
    assert result.mrr == pytest.approx((1 / 1 + 1 / 4) / 2)


def test_an_empty_record_set_reports_nan_not_zero() -> None:
    """Zero is a measurement. No data is not, and must not read like one."""
    result = evaluate("nothing", lambda record: {}, [])

    assert result.records == 0
    assert result.hit_at_k != result.hit_at_k  # NaN


# ---------------------------------------------------------------------------
# Baselines
# ---------------------------------------------------------------------------


def test_the_random_baseline_is_reproducible_across_runs() -> None:
    """Same seed, same ranking - otherwise the floor moves under every result."""
    records = load_dataset(FIXTURE).clean_records()

    first = [random_ranker(1337)(record) for record in records]
    second = [random_ranker(1337)(record) for record in records]

    assert first == second


def test_the_random_baseline_actually_depends_on_the_seed() -> None:
    records = load_dataset(FIXTURE).clean_records()

    assert [random_ranker(1)(r) for r in records] != [random_ranker(2)(r) for r in records]


def test_a_records_random_ranking_does_not_depend_on_the_records_before_it() -> None:
    """Seeding is per card id, so filtering the dataset cannot move the floor.

    If the shuffle were driven by one generator walked across the whole run,
    excluding leakage-unknown records would silently change the random baseline
    for every record after the first exclusion, and the floor would be a
    function of the filter rather than of chance.
    """
    records = load_dataset(FIXTURE).clean_records()
    ranker = random_ranker(1337)

    whole_run = [ranker(record) for record in records]
    just_the_last = ranker(records[-1])

    assert whole_run[-1] == just_the_last


def test_the_seniority_baseline_ranks_by_summed_proficiency() -> None:
    record = load_dataset(FIXTURE).clean_records()[0]
    scores = most_senior_ranker(record)

    expected = {
        candidate.id: float(sum(skill.proficiency_level or 0 for skill in candidate.skills))
        for candidate in record.candidates
    }

    assert scores == expected


def test_the_seniority_baseline_ignores_the_task_text() -> None:
    """Same pool, different task, same ranking. That is the point of it."""
    records = load_dataset(FIXTURE).clean_records()

    assert most_senior_ranker(records[0]) == most_senior_ranker(records[1])


# ---------------------------------------------------------------------------
# The frozen engine
# ---------------------------------------------------------------------------


def test_the_frozen_engine_no_longer_matches_the_live_one() -> None:
    """The 3A copy and the live scorer have diverged. That divergence IS Faz 3C.

    Until 3C landed this test asserted the opposite - the two agreed exactly,
    which is what made `frozen_3a` a trustworthy baseline rather than a
    second implementation of the same idea. It was written with the note
    "expect this to go red during Faz 3C, and do not resynchronise the frozen
    file when it does".

    It went red. The assertion is inverted rather than deleted, because the
    thing worth protecting now is that `eval/frozen/scoring_3a.py` STAYS
    frozen: if someone "helpfully" updates it to match the live engine, the
    eval table starts comparing 3C against itself and every improvement
    claim in docs/MATCHING.md quietly becomes unfalsifiable.
    """
    taxonomy = pd.read_csv(FROZEN_TAXONOMY)
    engine = build_engine(load_vocabulary(ALIASES))
    task = "React ve Laravel ile yonetim paneli gelistirilecek"
    profiles = [
        (1, "ada", ["react", "javascript"]),
        (2, "bora", ["laravel", "php", "mysql"]),
        (3, "ceren", ["python"]),
    ]

    live = engine.score_from_text(
        task, [LiveScoringUser.from_names(*profile) for profile in profiles]
    )
    frozen = frozen_recommend(task, [FrozenScoringUser(*profile) for profile in profiles], taxonomy)

    assert live["recommendations"] != frozen["recommendations"]

    # And the frozen side still reports the 3A arithmetic it was vendored
    # for. `ceren` holds only `python`, which this task does not ask for and
    # does not mention, yet 3A pays her 2.8 - the taxonomy weight bonus of
    # 1.4 * 2 that the old step 5 handed out for owning ANY known skill.
    # The live engine gives her nothing, because nothing she has was asked
    # for.
    frozen_scores = {item["user_id"]: item["match_score"] for item in frozen["recommendations"]}
    live_scores = {item["user_id"]: item["match_score"] for item in live["recommendations"]}
    assert frozen_scores[3] != live_scores[3]


def test_the_frozen_engine_still_reports_its_own_engine_name() -> None:
    """A second guard on the same file: the vendored copy is self-contained.

    `eval/frozen/scoring_3a.py` carries a literal engine name rather than
    importing `ENGINE_NAME`, precisely so that renaming the live engine (3C
    did) cannot reach in and change what the baseline reports.
    """
    taxonomy = pd.read_csv(FROZEN_TAXONOMY)
    frozen = frozen_recommend("React", [FrozenScoringUser(1, "ada", ["react"])], taxonomy)

    assert frozen["engine"] == "Advanced NLP TF-IDF + Direct Hit Booster"


# ---------------------------------------------------------------------------
# Dataset validation
# ---------------------------------------------------------------------------


def test_the_fixture_is_labelled_synthetic() -> None:
    """The label is load-bearing: `run_eval.py` prints a warning off it."""
    dataset = load_dataset(FIXTURE)

    assert dataset.source == SOURCE_SYNTHETIC
    assert dataset.is_synthetic
    assert "SYNTHETIC" in dataset.note


def test_the_fixture_splits_into_clean_and_leakage_unknown() -> None:
    """Both branches of the leakage filter have to be exercised by something."""
    dataset = load_dataset(FIXTURE)

    assert len(dataset.clean_records()) == 8
    assert len(dataset.unknown_records()) == 1
    assert all(record.leakage == LEAKAGE_CLEAN for record in dataset.clean_records())


def test_a_missing_dataset_says_how_to_produce_one(tmp_path: Path) -> None:
    with pytest.raises(DatasetError, match="ai:export-eval-dataset"):
        load_dataset(tmp_path / "nope.json")


def test_an_unsupported_schema_version_is_refused(tmp_path: Path) -> None:
    path = tmp_path / "future.json"
    path.write_text(json.dumps({"schema_version": 99, "source": "real"}), encoding="utf-8")

    with pytest.raises(DatasetError, match="schema_version"):
        load_dataset(path)


def test_a_record_without_its_assignee_in_the_pool_is_refused(tmp_path: Path) -> None:
    """An unrankable record would quietly deflate every metric it appeared in."""
    path = tmp_path / "orphan.json"
    path.write_text(
        json.dumps(
            {
                "schema_version": 1,
                "source": "real",
                "records": [
                    {
                        "card_id": 1,
                        "assigned_user_id": 42,
                        "leakage": "clean",
                        "candidates": [{"id": 1, "name": "someone else", "skills": []}],
                    }
                ],
            }
        ),
        encoding="utf-8",
    )

    with pytest.raises(DatasetError, match="not in its candidate pool"):
        load_dataset(path)


# ---------------------------------------------------------------------------
# End to end
# ---------------------------------------------------------------------------


def test_the_runner_produces_a_table_for_every_ranker(capsys: pytest.CaptureFixture[str]) -> None:
    exit_code = main(["--dataset", str(FIXTURE)])
    output = capsys.readouterr().out

    assert exit_code == 0
    for ranker in build_rankers(ALIASES):
        assert ranker in output
    assert "hit@3" in output
    assert "MRR" in output


def test_the_runner_shouts_when_the_dataset_is_synthetic(
    capsys: pytest.CaptureFixture[str],
) -> None:
    """A metric table that does not say where it came from is a liability."""
    main(["--dataset", str(FIXTURE)])

    assert "SYNTHETIC" in capsys.readouterr().out


def test_leakage_unknown_records_are_excluded_by_default(
    capsys: pytest.CaptureFixture[str],
) -> None:
    main(["--dataset", str(FIXTURE)])
    default_run = capsys.readouterr().out

    main(["--dataset", str(FIXTURE), "--include-leakage-unknown"])
    opted_in = capsys.readouterr().out

    assert "8 scored" in default_run
    assert "CONTAMINATED" not in default_run
    assert "9 scored" in opted_in
    assert "CONTAMINATED" in opted_in


def test_an_empty_dataset_fails_instead_of_reporting_zeroes(
    tmp_path: Path, capsys: pytest.CaptureFixture[str]
) -> None:
    """The empty real database must not come out looking like a measurement."""
    path = tmp_path / "empty.json"
    path.write_text(json.dumps({"schema_version": 1, "source": "real", "records": []}), "utf-8")

    exit_code = main(["--dataset", str(path)])

    assert exit_code == 1
    assert "No scorable records" in capsys.readouterr().err


def test_the_json_report_records_its_own_provenance(tmp_path: Path) -> None:
    """Whoever reads the report file must be able to see it is synthetic."""
    report = tmp_path / "report.json"

    main(["--dataset", str(FIXTURE), "--json", str(report)])
    payload = json.loads(report.read_text(encoding="utf-8"))

    assert payload["synthetic"] is True
    assert payload["contaminated"] is False
    assert payload["records_scored"] == 8
    assert {result["ranker"] for result in payload["results"]} == {
        "random",
        "most_senior",
        "frozen_3a",
        "current",
        "current_desc_only",
    }
