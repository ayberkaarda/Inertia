# Evaluation fixtures

Frozen inputs. Nothing here is live configuration, and nothing here is read
by the running service.

| File | What it is |
|---|---|
| `synthetic_ground_truth.json` | A hand-built dataset for testing the **harness**, never the recommender's quality. The production database holds zero completed assignments, so there is no real dataset to test against. |
| `taxonomy_3a.csv` | The 11-row skill taxonomy the Faz 3A engine was written against, byte for byte. |

## Why `taxonomy_3a.csv` still exists

Faz 3D retired this file as *live* taxonomy: the service no longer loads it,
and the one column that still reached a score (`category`) moved into
`data/skill_aliases.yaml` as `domains`. But `eval/frozen/scoring_3a.py` is a
vendored copy of the 3A engine, kept so that "3C beat 3A" is a measurement
rather than a claim, and that engine reads a taxonomy `DataFrame` with both
`category` and `weight`. Reproducing 3A's numbers requires 3A's inputs.

So it is frozen here, next to the frozen engine, rather than deleted or left
at the service root pretending to be configuration. **Do not edit it.**
Changing it would silently move the baseline that every "we improved things"
number in `docs/MATCHING.md` is measured against.
