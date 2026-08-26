"""Offline evaluation harness for the matching engine.

Nothing in here is imported by the running service. It exists so that the
question "is this recommender any good?" has a number attached to it, and so
that Faz 3C can show what its rewrite changed instead of asserting it.

Read `docs/MATCHING.md`, section "Evaluation", before trusting any figure
this package prints. The short version: the real database is empty, so the
only dataset that currently runs end to end is a hand-built SYNTHETIC one.
"""
