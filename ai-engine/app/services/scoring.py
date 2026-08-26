"""The matching engine.

VERBATIM PORT. Every arithmetic step, threshold, magic number, ordering rule
and fallback below was moved unchanged out of the pre-refactor single-file
`main.py`. Faz 3A is a structural refactor: the observable output for a given
(request, taxonomy) pair is byte-identical to the previous implementation,
and a golden-response test in `tests/test_golden_parity.py` holds that line.

Known-coarse behavior deliberately preserved rather than fixed here:

  * The `*1.5*100` boost plus `+25.0` per direct-hit word plus `weight*2` per
    taxonomy skill makes a decent match saturate at the 100.0 clamp almost
    immediately, so the top of the range carries no information.
  * `word in user_skill_string` is a SUBSTRING test over the joined skill
    text, so "java" hits a user whose only skill is "javascript".
  * Skills the taxonomy does not know contribute no weight at all.

Those are scoring decisions and belong to Faz 3C, after Faz 3B puts a way to
measure a change in place. Nothing in this module may be "improved" before
then - an unmeasured improvement is indistinguishable from a regression.
"""

from __future__ import annotations

import re
from collections.abc import Sequence
from dataclasses import dataclass
from typing import Any

import pandas as pd
from sklearn.feature_extraction.text import ENGLISH_STOP_WORDS, TfidfVectorizer
from sklearn.metrics.pairwise import cosine_similarity

from app.core.constants import ENGINE_NAME

# Turkish filler words and this project's own jargon. Ported unchanged; the
# engine's stop-word list is part of its measured behavior.
TURKISH_STOP_WORDS = {
    "acaba",
    "ama",
    "aslında",
    "az",
    "bazı",
    "belki",
    "biri",
    "birkaç",
    "birşey",
    "biz",
    "bu",
    "çok",
    "çünkü",
    "da",
    "daha",
    "de",
    "defa",
    "diye",
    "eğer",
    "en",
    "gibi",
    "hem",
    "hep",
    "hepsi",
    "her",
    "hiç",
    "için",
    "ile",
    "ise",
    "kez",
    "ki",
    "kim",
    "mı",
    "mu",
    "mü",
    "nasıl",
    "ne",
    "neden",
    "nerde",
    "nerede",
    "nereye",
    "niçin",
    "niye",
    "o",
    "sanki",
    "şey",
    "siz",
    "şu",
    "tüm",
    "ve",
    "veya",
    "ya",
    "yani",
    "bir",
    "yapılacak",
    "edilecek",
    "kullanılarak",
    "kullanılacak",
    "kullanarak",
    "olarak",
    "olan",
    "olacak",
    "gelişmiş",
    "proje",
    "projede",
    "kısmında",
    "tarafında",
    "metotları",
    "tasarlanacak",
    "yapılması",
    "gerekir",
    "istiyoruz",
    "gerekmektedir",
    "kapsamında",
    "içinde",
    "yapı",
    "sistem",
}

ALL_STOP_WORDS = list(ENGLISH_STOP_WORDS.union(TURKISH_STOP_WORDS))

# --- ported magic numbers, named but NOT retuned ---------------------------
_COSINE_BOOST = 1.5  # "make short-text cosine scores less shy"
_DIRECT_HIT_POINTS = 25.0  # per task word found inside the skill text
_MIN_DIRECT_HIT_WORD_LENGTH = 3  # `len(word) > 2` in the original
_TAXONOMY_WEIGHT_MULTIPLIER = 2.0
_MAX_SCORE = 100.0


@dataclass(frozen=True, slots=True)
class ScoringUser:
    """A candidate flattened to exactly what the engine consumes.

    `skills` is a plain list of strings in the order the caller sent them and
    with the caller's original casing: it is echoed back verbatim as
    `matched_skills`, so normalizing it here would change the response.
    """

    id: int
    name: str
    skills: list[str]


def recommend(
    task_description: str,
    users: Sequence[ScoringUser],
    taxonomy: pd.DataFrame,
) -> dict[str, Any]:
    """Score every candidate against the task text. Pure: no I/O, no globals.

    Returns the response envelope as a plain dict, key order included.
    """
    # 1. Strip punctuation and special characters.
    clean_task_text = re.sub(r"[^\w\s]", " ", task_description.lower())

    user_texts: list[str] = []
    user_profiles: list[ScoringUser] = []

    for user in users:
        enriched_skills: list[str] = []
        for skill in user.skills:
            skill_lower = skill.lower()
            enriched_skills.append(skill_lower)

            # Append the taxonomy category to strengthen the match.
            matched = taxonomy[taxonomy["skill_name"] == skill_lower]
            if not matched.empty and "category" in taxonomy.columns:
                category = matched.iloc[0]["category"]
                enriched_skills.append(str(category))

        user_texts.append(" ".join(enriched_skills))
        user_profiles.append(user)

    if not user_texts:
        # Note the asymmetric envelope: no `task`, no `engine`. Pre-existing
        # observable behavior, pinned by a test. Do not "fix" incidentally.
        return {"recommendations": []}

    # 2. TF-IDF over [task] + [each user's skill text].
    vectorizer = TfidfVectorizer(stop_words=ALL_STOP_WORDS)
    all_texts = [clean_task_text] + user_texts

    cosine_similarities: Any
    try:
        tfidf_matrix = vectorizer.fit_transform(all_texts)
        cosine_similarities = cosine_similarity(tfidf_matrix[0:1], tfidf_matrix[1:]).flatten()
    except ValueError:
        # Whole corpus reduced to stop words -> sklearn raises "empty
        # vocabulary". Score everyone 0 instead of 500-ing.
        cosine_similarities = [0.0] * len(user_profiles)

    recommendations: list[dict[str, Any]] = []
    task_words = set(re.findall(r"\w+", clean_task_text))

    for idx, user in enumerate(user_profiles):
        raw_score = cosine_similarities[idx]

        # 3. Boost: cosine over short documents is small; scale it up.
        match_percentage = round((raw_score * _COSINE_BOOST) * 100, 1)

        if match_percentage < 0:
            match_percentage = 0.0

        # 4. Direct hit: substring search of each task word in the skill text.
        user_skill_string = " ".join(user.skills).lower()

        hit_count = 0
        for word in task_words:
            if len(word) >= _MIN_DIRECT_HIT_WORD_LENGTH and word in user_skill_string:
                hit_count += 1

        if hit_count > 0:
            match_percentage += hit_count * _DIRECT_HIT_POINTS

        # 5. Taxonomy weights.
        for skill in user.skills:
            weight_match = taxonomy[taxonomy["skill_name"] == skill.lower()]
            if not weight_match.empty and "weight" in taxonomy.columns:
                weight = float(weight_match.iloc[0]["weight"])
                match_percentage += weight * _TAXONOMY_WEIGHT_MULTIPLIER

        match_percentage = min(_MAX_SCORE, round(match_percentage, 1))

        recommendations.append(
            {
                "user_id": user.id,
                "name": user.name,
                "match_score": match_percentage,
                "matched_skills": user.skills,
            }
        )

    # `list.sort` is stable, so ties keep their input order.
    recommendations.sort(key=lambda item: item["match_score"], reverse=True)

    return {
        "task": task_description,
        "engine": ENGINE_NAME,
        "recommendations": recommendations,
    }
