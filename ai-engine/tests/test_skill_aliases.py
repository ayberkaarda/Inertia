"""The alias table: what it recognises, and what it refuses to load.

Two halves. The first asserts the matching RULES on the shipped table - the
things that were wrong before Faz 3C and now have to stay right. The second
asserts that a broken table stops the service at startup instead of quietly
degrading it. Since Faz 3D this is the ONLY taxonomy the service loads, so
this file carries the whole refuse-to-start contract: a matcher that
recognises nothing looks perfectly healthy from the outside.
"""

from __future__ import annotations

from pathlib import Path

import pytest

from app.services.aliases import AliasError, SkillVocabulary, load_vocabulary

SERVICE_ROOT = Path(__file__).resolve().parents[1]
ALIASES = SERVICE_ROOT / "data" / "skill_aliases.yaml"

# Small tables used by the refuse-to-load half. Written out in full rather
# than assembled from fragments: a malformed-input test whose input is
# itself hard to read is a test nobody will trust when it goes red.
TABLE_WITH_UNKNOWN_DOMAIN_MEMBER = """
version: 1
skills:
  react: []
domains:
  frontend: [raect]
"""

TABLE_WITH_A_SKILL_IN_TWO_DOMAINS = """
version: 1
skills:
  react: []
domains:
  frontend: [react]
  backend: [react]
"""

TABLE_WITH_NO_DOMAINS = """
version: 1
skills:
  react: [reactjs]
"""


@pytest.fixture(scope="module")
def vocabulary() -> SkillVocabulary:
    return load_vocabulary(ALIASES)


# ---------------------------------------------------------------------------
# The shipped table
# ---------------------------------------------------------------------------


def test_every_domain_member_is_a_known_concept(vocabulary: SkillVocabulary) -> None:
    """A domain may only name a skill declared in the same file.

    Before Faz 3D these were two files - a CSV owning categories and weights,
    the YAML owning names - and a skill present in one but not the other was
    a skill that could be scored against and never matched. Now there is one
    file and the loader enforces the relationship, so the class of bug is
    gone rather than merely tested for. This pins that the loader is
    actually doing it on the SHIPPED table.
    """
    known = set(vocabulary.canonical_names)
    unknown = [name for name in vocabulary.domain_of if name not in known]

    assert unknown == []


def test_the_domains_carried_over_from_the_retired_csv_are_intact(
    vocabulary: SkillVocabulary,
) -> None:
    """The eleven `category` rows of the retired CSV, byte for byte.

    Retiring that file had to be a no-op on every score, and this is the
    assertion that says so in the taxonomy rather than in the golden records.
    If someone completes the domain table - a good idea, measured in Faz 3D
    at up to 1.2 points of score movement and zero ranking movement - this
    test is the one that should make them notice they are changing numbers.
    """
    assert dict(vocabulary.domain_of) == {
        "react": "frontend",
        "vue": "frontend",
        "angular": "frontend",
        "javascript": "frontend",
        "tailwind css": "frontend",
        "laravel": "backend",
        "php": "backend",
        "python": "data science",
        "mysql": "database",
        "redis": "database",
        "docker": "devops",
    }


def test_a_concept_with_no_domain_is_normal_not_an_error(
    vocabulary: SkillVocabulary,
) -> None:
    """`domains` is partial by design; the accessor must say None, not raise."""
    assert vocabulary.domain("react") == "frontend"
    assert vocabulary.domain("postgresql") is None
    assert vocabulary.domain("cobol") is None


def test_java_and_javascript_are_different_concepts(vocabulary: SkillVocabulary) -> None:
    """The bug that motivated the whole file, stated as a lookup."""
    assert vocabulary.canonicalize("java") == "java"
    assert vocabulary.canonicalize("javascript") == "javascript"
    assert vocabulary.extract("Java ile backend") == ("java",)
    assert "javascript" not in vocabulary.extract("Java ile backend")


def test_common_aliases_resolve_to_one_canonical(vocabulary: SkillVocabulary) -> None:
    assert vocabulary.canonicalize("ReactJS") == "react"
    assert vocabulary.canonicalize("React.js") == "react"
    assert vocabulary.canonicalize("JS") == "javascript"
    assert vocabulary.canonicalize("k8s") == "kubernetes"
    assert vocabulary.canonicalize("Postgres") == "postgresql"


def test_multi_word_names_are_matched_whole(vocabulary: SkillVocabulary) -> None:
    """Longest phrase wins, and it consumes its tokens.

    "tailwind css" must not decompose into a "tailwind" match plus a loose
    "css" match, or a Tailwind task would credit anyone who knows CSS.
    """
    assert vocabulary.extract("Tailwind CSS ile arayuz") == ("tailwind css",)
    assert vocabulary.extract("CSS ile arayuz") == ("css",)
    assert vocabulary.canonicalize("tailwindcss") == "tailwind css"


def test_punctuation_bearing_names_survive_normalisation(vocabulary: SkillVocabulary) -> None:
    """`symbol_forms`: the handful of names where the punctuation IS the name."""
    assert vocabulary.canonicalize("C#") == "csharp"
    assert vocabulary.canonicalize("C++") == "cpp"
    assert vocabulary.canonicalize(".NET") == "dotnet"
    assert vocabulary.extract("CI/CD hatti kurulacak") == ("cicd",)


def test_the_turkish_apostrophe_suffix_falls_away(vocabulary: SkillVocabulary) -> None:
    """ "Laravel'de", "React'i", "API'si" - the normal way to write these in Turkish.

    Apostrophes are punctuation, so they split; the suffix becomes a token of
    its own and the skill name is left whole. Suffixes written WITHOUT the
    apostrophe are NOT handled - that is a known limit of a dictionary
    matcher against an agglutinative language, and it is documented in the
    YAML rather than papered over with a stemmer.
    """
    assert vocabulary.extract("Laravel'de bir servis") == ("laravel",)
    assert vocabulary.extract("React'i kullanarak") == ("react",)


def test_ambiguous_words_are_read_from_data_but_not_from_prose(
    vocabulary: SkillVocabulary,
) -> None:
    """`go`, `rust`, `swift`, `dart` are ordinary words as well as languages."""
    assert vocabulary.canonicalize("Go") == "go"
    assert vocabulary.extract("we need to go faster") == ()
    assert vocabulary.extract("Golang ile servis") == ("go",)


def test_an_unknown_skill_is_still_a_concept(vocabulary: SkillVocabulary) -> None:
    """Unknown names fall back to themselves instead of vanishing.

    Before 3C a skill the taxonomy had never heard of contributed nothing at
    all, so a COBOL specialist scored zero on a COBOL task. Now two people
    who both write "cobol" match each other and match a task that asks for
    it; the alias table simply has no extra forms to offer.
    """
    assert vocabulary.canonicalize("COBOL") == "cobol"
    assert vocabulary.canonicalize("  Weird   Internal Tool ") == "weird internal tool"
    assert vocabulary.canonicalize("cobol") == vocabulary.canonicalize("COBOL")


def test_canonicalising_text_rewrites_only_recognised_forms(
    vocabulary: SkillVocabulary,
) -> None:
    """What the TF-IDF side reads: same vocabulary as the matching side."""
    assert vocabulary.canonicalize_text("ReactJS ile panel") == "react ile panel"
    assert vocabulary.canonicalize_text("React ile panel") == "react ile panel"


# ---------------------------------------------------------------------------
# Refusing to load
# ---------------------------------------------------------------------------


def test_a_missing_table_says_what_to_do_about_it(tmp_path: Path) -> None:
    with pytest.raises(AliasError, match="SKILL_ALIASES_PATH"):
        load_vocabulary(tmp_path / "nope.yaml")


def test_an_unsupported_version_is_refused(tmp_path: Path) -> None:
    path = tmp_path / "future.yaml"
    path.write_text("version: 99\nskills:\n  react: []\n", encoding="utf-8")

    with pytest.raises(AliasError, match="version"):
        load_vocabulary(path)


def test_two_concepts_claiming_one_alias_is_refused(tmp_path: Path) -> None:
    """Whichever won would depend on dictionary order. That is not a policy."""
    path = tmp_path / "collide.yaml"
    path.write_text(
        "version: 1\nskills:\n  react: [ui]\n  vue: [ui]\n",
        encoding="utf-8",
    )

    with pytest.raises(AliasError, match="claimed by both"):
        load_vocabulary(path)


def test_a_canonical_name_that_is_not_normalised_is_refused(tmp_path: Path) -> None:
    """The canonical name is what the API reports; the file may not disagree."""
    path = tmp_path / "raw.yaml"
    path.write_text("version: 1\nskills:\n  React.JS: []\n", encoding="utf-8")

    with pytest.raises(AliasError, match="normalised form"):
        load_vocabulary(path)


def test_an_empty_table_is_refused(tmp_path: Path) -> None:
    path = tmp_path / "empty.yaml"
    path.write_text("version: 1\nskills: {}\n", encoding="utf-8")

    with pytest.raises(AliasError, match="matches nothing"):
        load_vocabulary(path)


def test_a_domain_naming_an_unknown_skill_is_refused(tmp_path: Path) -> None:
    """A typo in `domains` fails OPEN: the domain is silently never applied."""
    path = tmp_path / "typo_domain.yaml"
    path.write_text(
        TABLE_WITH_UNKNOWN_DOMAIN_MEMBER,
        encoding="utf-8",
    )

    with pytest.raises(AliasError, match="not a canonical skill"):
        load_vocabulary(path)


def test_a_skill_claimed_by_two_domains_is_refused(tmp_path: Path) -> None:
    """Same problem as one form claimed by two skills: dictionary order decides."""
    path = tmp_path / "two_domains.yaml"
    path.write_text(TABLE_WITH_A_SKILL_IN_TWO_DOMAINS, encoding="utf-8")

    with pytest.raises(AliasError, match="exactly one domain"):
        load_vocabulary(path)


def test_a_table_with_no_domains_at_all_still_loads(tmp_path: Path) -> None:
    """`domains` is optional. No domains means no domain tokens, not a failure."""
    path = tmp_path / "no_domains.yaml"
    path.write_text(TABLE_WITH_NO_DOMAINS, encoding="utf-8")

    loaded = load_vocabulary(path)

    assert loaded.domain_of == {}
    assert loaded.domain_names == ()
    assert loaded.canonicalize("ReactJS") == "react"


def test_an_ambiguous_form_that_names_nothing_is_refused(tmp_path: Path) -> None:
    """A typo in `text_ambiguous` fails OPEN, so it has to fail at load time."""
    path = tmp_path / "typo.yaml"
    path.write_text(
        "version: 1\ntext_ambiguous: [gooo]\nskills:\n  go: [golang]\n",
        encoding="utf-8",
    )

    with pytest.raises(AliasError, match="not\\s+surface forms|are not"):
        load_vocabulary(path)
