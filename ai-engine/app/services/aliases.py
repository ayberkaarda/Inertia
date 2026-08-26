"""The skill vocabulary: canonical concepts, their aliases, and how text is
turned into them.

This module is the replacement for the substring test that Faz 3A inherited
(`word in " ".join(user.skills)`). It answers exactly two questions:

  * `canonicalize("ReactJS")` -> `"react"` - what concept is this DECLARED
    skill name?
  * `extract("React ve Tailwind CSS ile panel")` -> `("react",
    "tailwind css")` - which concepts does this free-form TASK TEXT name?

Both go through the same normalisation, and both match on whole tokens or
whole multi-word phrases. Nothing here does partial matching, stemming or
fuzzy comparison: "java" cannot reach "javascript" because they are two
different keys in a dictionary, which is the entire point.

The data lives in `data/skill_aliases.yaml`; that file documents the format
and the reasoning behind the two escape hatches (`symbol_forms`,
`text_ambiguous`) and behind the partial `domains` table. Since Faz 3D it is
the ONLY taxonomy the service loads: the 11-row CSV that used to own skill
categories is gone, and its `category` column lives on as `domains`.

A malformed table raises `AliasError` at STARTUP - there is no longer a
second check to sit next to - for the same reason there always was: a
matcher that quietly recognises nothing looks healthy and answers nonsense.
"""

from __future__ import annotations

import re
from collections.abc import Iterable, Mapping, Sequence
from dataclasses import dataclass
from pathlib import Path
from typing import Any

import yaml

SUPPORTED_VERSION = 1

# Anything that is not a word character is a separator. Digits stay: "html5",
# "css3" and "k8s" are names, not typos.
_NON_WORD = re.compile(r"[^\w]+", re.UNICODE)


class AliasError(RuntimeError):
    """The alias table is missing, malformed, or internally contradictory."""


def _normalise_with(text: str, symbol_forms: Mapping[str, str]) -> str:
    """lowercase -> symbol substitutions -> punctuation to space -> collapse."""
    lowered = text.lower()
    for symbol, replacement in symbol_forms.items():
        if symbol in lowered:
            lowered = lowered.replace(symbol, f" {replacement} ")
    return " ".join(_NON_WORD.sub(" ", lowered).split())


@dataclass(frozen=True, slots=True)
class SkillVocabulary:
    """A loaded alias table, ready to canonicalise and to extract.

    `forms` maps every recognised surface form (canonical names included) to
    its canonical name. `text_forms` is the subset that may be read out of
    free-form prose - see `text_ambiguous` in the YAML.

    `domain_of` maps a canonical name to its field (frontend, backend, ...)
    for the concepts that have one; it is deliberately PARTIAL, and callers
    must treat a missing entry as "no domain token", never as an error. It
    replaces the `category` column of the CSV the service used to load.
    """

    canonical_names: tuple[str, ...]
    aliases_of: Mapping[str, tuple[str, ...]]
    forms: Mapping[str, str]
    text_forms: Mapping[str, str]
    symbol_forms: Mapping[str, str]
    max_phrase_words: int
    domain_of: Mapping[str, str]
    domain_names: tuple[str, ...]

    def normalise(self, text: str) -> str:
        """Normalised form of arbitrary text. Never raises, may return ''."""
        return _normalise_with(text, self.symbol_forms)

    def tokenize(self, text: str) -> list[str]:
        """Normalised text split into tokens. Stop words are NOT removed here.

        Stop-word removal belongs to the TF-IDF side. Removing them before
        phrase matching would silently break any future multi-word skill that
        contains a common word, and no skill name is a stop word anyway.
        """
        normalised = self.normalise(text)
        return normalised.split() if normalised else []

    def canonicalize(self, name: str) -> str:
        """Canonical concept for a DECLARED skill name.

        Unknown names fall back to their own normalised form rather than to
        nothing. That is deliberate: two candidates who both list "cobol"
        must still match a task that requires "cobol", even though the alias
        table has never heard of it. The old engine gave taxonomy-unknown
        skills a weight of zero, which is how a COBOL expert scored 0.0 on a
        COBOL task.
        """
        normalised = self.normalise(name)
        return self.forms.get(normalised, normalised)

    def _project(self, tokens: list[str]) -> list[tuple[str, bool]]:
        """Walk the token stream, replacing recognised forms with canonicals.

        Longest phrase wins and consumes its tokens: "tailwind css" is one
        concept, not "tailwind" plus a stray "css". Each entry is paired with
        whether it was a recognised form, so callers can tell a matched
        concept from a token that merely looks like one (`go` is a word here,
        not Golang - see `text_ambiguous`).
        """
        out: list[tuple[str, bool]] = []
        index = 0
        while index < len(tokens):
            width = min(self.max_phrase_words, len(tokens) - index)
            while width > 0:
                phrase = " ".join(tokens[index : index + width])
                canonical = self.text_forms.get(phrase)
                if canonical is not None:
                    out.append((canonical, True))
                    index += width
                    break
                width -= 1
            else:
                out.append((tokens[index], False))
                index += 1
        return out

    def extract(self, text: str) -> tuple[str, ...]:
        """Canonical concepts named by free-form text, in order of appearance.

        Forms listed as `text_ambiguous` are skipped here (they are ordinary
        words) but are still honoured by `canonicalize`, which reads declared
        data rather than prose.
        """
        found: list[str] = []
        seen: set[str] = set()
        for token, hit in self._project(self.tokenize(text)):
            if hit and token not in seen:
                seen.add(token)
                found.append(token)
        return tuple(found)

    def canonicalize_text(self, text: str) -> str:
        """The same text with every recognised form replaced by its canonical.

        This is what the TF-IDF side reads, so that similarity is computed in
        the same vocabulary as matching: "ReactJS ile panel" and "React ile
        panel" become the same document, and a candidate whose profile says
        "reactjs" cannot score differently from one whose profile says
        "react" purely because of how they typed it. Tokens the table does
        not recognise are left exactly as they are.
        """
        return " ".join(token for token, _ in self._project(self.tokenize(text)))

    def surface_forms(self, canonical: str) -> tuple[str, ...]:
        """The canonical name plus its aliases. Used to build the IDF corpus."""
        return (canonical, *self.aliases_of.get(canonical, ()))

    def domain(self, canonical: str) -> str | None:
        """Field this concept belongs to, or None when it has no domain.

        Missing is NORMAL, not an error: `domains` in the YAML is partial by
        design (see the comment there). A concept without a domain simply
        contributes no domain token to the TF-IDF corpus.
        """
        return self.domain_of.get(canonical)


def _as_mapping(value: Any, field: str, path: Path) -> dict[str, Any]:
    if value is None:
        return {}
    if not isinstance(value, dict):
        raise AliasError(f"{path}: '{field}' must be a mapping, got {type(value).__name__}.")
    return dict(value)


def _alias_list(value: Any, canonical: str, path: Path) -> list[str]:
    if value is None:
        return []
    if isinstance(value, str):
        raise AliasError(
            f"{path}: aliases for {canonical!r} must be a list, not a bare string. "
            f"Write '[{value}]'."
        )
    if not isinstance(value, list):
        raise AliasError(f"{path}: aliases for {canonical!r} must be a list.")
    return [str(item) for item in value]


def _register(
    forms: dict[str, str],
    form: str,
    canonical: str,
    path: Path,
) -> None:
    existing = forms.get(form)
    if existing is not None and existing != canonical:
        # Two concepts claiming one surface form is not a preference the
        # matcher can resolve at runtime; whichever won would depend on
        # dictionary order. It is a mistake in the table.
        raise AliasError(
            f"{path}: the form {form!r} is claimed by both {existing!r} and {canonical!r}. "
            "A surface form may map to exactly one canonical skill."
        )
    forms[form] = canonical


def load_vocabulary(path: Path) -> SkillVocabulary:
    """Read and validate the alias table, or raise `AliasError`."""
    if not path.is_file():
        raise AliasError(
            f"Skill alias table not found at {path!s}. The matcher cannot recognise a "
            "single skill without it, so the service refuses to start. Set "
            "SKILL_ALIASES_PATH or mount the file at that location."
        )

    try:
        raw = yaml.safe_load(path.read_text(encoding="utf-8"))
    except yaml.YAMLError as exc:
        raise AliasError(f"{path!s} is not valid YAML: {exc}") from exc

    if not isinstance(raw, dict):
        raise AliasError(f"{path!s}: expected a mapping at the top level.")

    version = raw.get("version")
    if version != SUPPORTED_VERSION:
        raise AliasError(
            f"{path!s}: version {version!r} is not supported "
            f"(this loader reads version {SUPPORTED_VERSION})."
        )

    symbol_raw = _as_mapping(raw.get("symbol_forms"), "symbol_forms", path)
    symbol_forms = {str(key).lower(): str(value) for key, value in symbol_raw.items()}

    skills_raw = _as_mapping(raw.get("skills"), "skills", path)
    if not skills_raw:
        raise AliasError(f"{path!s}: 'skills' is empty. An empty vocabulary matches nothing.")

    ambiguous_raw = raw.get("text_ambiguous") or []
    if not isinstance(ambiguous_raw, list):
        raise AliasError(f"{path!s}: 'text_ambiguous' must be a list.")
    text_ambiguous = {_normalise_with(str(item), symbol_forms) for item in ambiguous_raw} - {""}

    forms: dict[str, str] = {}
    aliases_of: dict[str, tuple[str, ...]] = {}

    for canonical_raw, alias_value in skills_raw.items():
        canonical = _normalise_with(str(canonical_raw), symbol_forms)
        if not canonical:
            raise AliasError(f"{path!s}: skill key {canonical_raw!r} normalises to nothing.")
        if canonical != str(canonical_raw).lower():
            # The canonical name is what the API reports back and what
            # `docs/MATCHING.md` documents; letting the file say "React.JS"
            # and the response say "react js" would make the two disagree.
            raise AliasError(
                f"{path!s}: skill key {canonical_raw!r} is not in normalised form "
                f"(expected {canonical!r}). Write canonical names already normalised."
            )
        if canonical in aliases_of:
            raise AliasError(f"{path!s}: duplicate canonical skill {canonical!r}.")

        aliases: list[str] = []
        for alias_raw in _alias_list(alias_value, canonical, path):
            alias = _normalise_with(alias_raw, symbol_forms)
            if not alias:
                raise AliasError(
                    f"{path!s}: alias {alias_raw!r} of {canonical!r} normalises to nothing."
                )
            aliases.append(alias)

        aliases_of[canonical] = tuple(aliases)
        _register(forms, canonical, canonical, path)
        for alias in aliases:
            _register(forms, alias, canonical, path)

    unknown_ambiguous = sorted(form for form in text_ambiguous if form not in forms)
    if unknown_ambiguous:
        # A typo here fails open - the form stays readable from prose - so it
        # has to be caught at load time rather than shrugged off.
        raise AliasError(
            f"{path!s}: text_ambiguous names {unknown_ambiguous} which are not "
            "surface forms of any skill."
        )

    text_forms = {
        form: canonical for form, canonical in forms.items() if form not in text_ambiguous
    }
    max_phrase_words = max(len(form.split()) for form in forms)
    domain_of, domain_names = _load_domains(raw, aliases_of, symbol_forms, path)

    return SkillVocabulary(
        canonical_names=tuple(sorted(aliases_of)),
        aliases_of=aliases_of,
        forms=forms,
        text_forms=text_forms,
        symbol_forms=symbol_forms,
        max_phrase_words=max_phrase_words,
        domain_of=domain_of,
        domain_names=domain_names,
    )


def _load_domains(
    raw: dict[str, Any],
    aliases_of: Mapping[str, tuple[str, ...]],
    symbol_forms: Mapping[str, str],
    path: Path,
) -> tuple[dict[str, str], tuple[str, ...]]:
    """Parse and validate the `domains` block.

    Absent or empty is allowed - the block is partial by design and a table
    with no domains at all still matches perfectly well; it just contributes
    no domain tokens to the TF-IDF corpus.

    Two things are NOT allowed, and both are caught here rather than at
    scoring time. A name that is not a canonical skill is almost always a
    typo, and a typo would otherwise fail silently: the domain would simply
    never be applied to anybody, which looks exactly like "this concept has
    no domain" and is invisible in every test that does not know to look. A
    concept claimed by two domains is the same problem as one surface form
    claimed by two skills - whichever won would depend on dictionary order,
    and that is not a policy.
    """
    domains_raw = _as_mapping(raw.get("domains"), "domains", path)

    domain_of: dict[str, str] = {}
    names: list[str] = []

    for domain_raw, members in domains_raw.items():
        domain = _normalise_with(str(domain_raw), symbol_forms)
        if not domain:
            raise AliasError(f"{path!s}: domain key {domain_raw!r} normalises to nothing.")
        if members is None:
            members = []
        if isinstance(members, str) or not isinstance(members, list):
            raise AliasError(
                f"{path!s}: members of domain {domain!r} must be a list of canonical skills."
            )
        names.append(domain)
        for member_raw in members:
            member = _normalise_with(str(member_raw), symbol_forms)
            if member not in aliases_of:
                raise AliasError(
                    f"{path!s}: domain {domain!r} lists {member_raw!r}, which is not a "
                    "canonical skill. Domains may only name skills declared above."
                )
            existing = domain_of.get(member)
            if existing is not None and existing != domain:
                raise AliasError(
                    f"{path!s}: {member!r} is claimed by both domain {existing!r} and "
                    f"{domain!r}. A skill belongs to exactly one domain."
                )
            domain_of[member] = domain

    return domain_of, tuple(sorted(set(names)))


def canonical_set(vocabulary: SkillVocabulary, names: Iterable[str]) -> list[str]:
    """Canonicalise a sequence of declared names, keeping order, dropping blanks."""
    out: list[str] = []
    seen: set[str] = set()
    for name in names:
        canonical = vocabulary.canonicalize(name)
        if canonical and canonical not in seen:
            seen.add(canonical)
            out.append(canonical)
    return out


def phrase_count(forms: Sequence[str]) -> int:
    """Number of multi-word forms. Reported by the startup log, nothing else."""
    return sum(1 for form in forms if " " in form)
