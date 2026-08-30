import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import { describe, expect, test } from 'vitest';

// This test guards the locale bundles against drift now that namespaces are
// written by many agents in parallel (see docs/I18N.md). It reads the JSON
// files straight off disk rather than importing them, so it is not fooled by
// anything `resources/js/i18n/index.ts` might do at build time and keeps
// working even if that loader changes.
const LOCALES_DIR = path.join(path.dirname(fileURLToPath(import.meta.url)), 'locales');

const PLURAL_SUFFIX_PATTERN = /_(one|other)$/;
const PLACEHOLDER_PATTERN = /\{\{\s*([\w.]+)\s*\}\}/g;

function listNamespaces(language) {
    return fs
        .readdirSync(path.join(LOCALES_DIR, language))
        .filter((file) => file.endsWith('.json'))
        .sort();
}

function loadBundle(language, namespaceFile) {
    const raw = fs.readFileSync(path.join(LOCALES_DIR, language, namespaceFile), 'utf8');

    return JSON.parse(raw);
}

/**
 * Flattens a nested translation object into `{ "section.item": "value" }`,
 * matching the `namespace:section.item` dotted-key convention from
 * docs/I18N.md §2. Non-string leaves are kept as-is so the blank-value test
 * below can call them out explicitly instead of throwing here.
 */
function flatten(value, prefix = '') {
    const result = {};

    for (const [key, child] of Object.entries(value)) {
        const flatKey = prefix ? `${prefix}.${key}` : key;

        if (child !== null && typeof child === 'object' && !Array.isArray(child)) {
            Object.assign(result, flatten(child, flatKey));
        } else {
            result[flatKey] = child;
        }
    }

    return result;
}

/**
 * Strips a trailing `_one`/`_other` plural suffix so that, e.g.,
 * `selectedCount_one` and `selectedCount_other` both normalize to
 * `selectedCount`. Non-plural keys are returned unchanged. Used to compare
 * key *shape* across locales even though Turkish (a language with a single
 * plural form) is only required to carry the `_other` half — see
 * docs/I18N.md §2's plural-form rule.
 */
function stripPluralSuffix(key) {
    return key.replace(PLURAL_SUFFIX_PATTERN, '');
}

function placeholdersIn(value) {
    if (typeof value !== 'string') {
        return new Set();
    }

    return new Set(Array.from(value.matchAll(PLACEHOLDER_PATTERN), (match) => match[1]));
}

function diffSets(a, b) {
    return {
        onlyInFirst: [...a].filter((item) => !b.has(item)),
        onlyInSecond: [...b].filter((item) => !a.has(item)),
    };
}

const enNamespaceFiles = listNamespaces('en');
const trNamespaceFiles = listNamespaces('tr');

describe('i18n locale bundles', () => {
    test('en and tr expose exactly the same namespace files', () => {
        const enSet = new Set(enNamespaceFiles);
        const trSet = new Set(trNamespaceFiles);
        const { onlyInFirst, onlyInSecond } = diffSets(enSet, trSet);

        expect(
            onlyInFirst,
            `Namespaces present in en/ but missing from tr/: ${JSON.stringify(onlyInFirst)}`,
        ).toEqual([]);
        expect(
            onlyInSecond,
            `Namespaces present in tr/ but missing from en/: ${JSON.stringify(onlyInSecond)}`,
        ).toEqual([]);
    });

    // Namespaces discovered from disk, not hand-listed, so a namespace added
    // after this test was written is still covered automatically. Namespace
    // parity is asserted separately above; here we only iterate the ones
    // common to both locales so a per-namespace failure doesn't cascade into
    // a spurious "file not found" for a namespace already reported missing.
    const namespaces = enNamespaceFiles.filter((file) => trNamespaceFiles.includes(file));

    describe.each(namespaces)('namespace: %s', (namespaceFile) => {
        const namespace = namespaceFile.replace(/\.json$/, '');
        const enBundle = loadBundle('en', namespaceFile);
        const trBundle = loadBundle('tr', namespaceFile);
        const enFlat = flatten(enBundle);
        const trFlat = flatten(trBundle);
        const enKeys = Object.keys(enFlat);
        const trKeys = Object.keys(trFlat);

        test(`${namespace}: key structure matches between en and tr (plural suffixes normalized)`, () => {
            // Plural keys are normalized before comparison because Turkish
            // legitimately carries only the `_other` half of a pair that
            // English writes as `_one` + `_other` (docs/I18N.md §2). Exact
            // suffix-level correctness for those keys is checked by the
            // dedicated plural-sanity test below.
            const enNormalized = new Set(enKeys.map(stripPluralSuffix));
            const trNormalized = new Set(trKeys.map(stripPluralSuffix));
            const { onlyInFirst, onlyInSecond } = diffSets(enNormalized, trNormalized);

            expect(
                onlyInFirst,
                `[${namespace}] keys present in en but missing from tr: ${JSON.stringify(onlyInFirst)}`,
            ).toEqual([]);
            expect(
                onlyInSecond,
                `[${namespace}] keys present in tr but missing from en: ${JSON.stringify(onlyInSecond)}`,
            ).toEqual([]);
        });

        test(`${namespace}: no empty or whitespace-only values`, () => {
            const blankInEn = enKeys.filter(
                (key) => typeof enFlat[key] !== 'string' || enFlat[key].trim() === '',
            );
            const blankInTr = trKeys.filter(
                (key) => typeof trFlat[key] !== 'string' || trFlat[key].trim() === '',
            );

            expect(
                blankInEn,
                `[${namespace}] en keys with an empty/whitespace-only value: ${JSON.stringify(blankInEn)}`,
            ).toEqual([]);
            expect(
                blankInTr,
                `[${namespace}] tr keys with an empty/whitespace-only value: ${JSON.stringify(blankInTr)}`,
            ).toEqual([]);
        });

        test(`${namespace}: interpolation placeholders match for every shared key`, () => {
            const sharedKeys = enKeys.filter((key) => trKeys.includes(key));
            const mismatches = [];

            for (const key of sharedKeys) {
                const enPlaceholders = placeholdersIn(enFlat[key]);
                const trPlaceholders = placeholdersIn(trFlat[key]);
                const { onlyInFirst, onlyInSecond } = diffSets(enPlaceholders, trPlaceholders);

                if (onlyInFirst.length > 0 || onlyInSecond.length > 0) {
                    mismatches.push({
                        key,
                        en: enFlat[key],
                        tr: trFlat[key],
                        missingInTr: onlyInFirst,
                        extraInTr: onlyInSecond,
                    });
                }
            }

            expect(
                mismatches,
                `[${namespace}] interpolation placeholder mismatches:\n${JSON.stringify(mismatches, null, 2)}`,
            ).toEqual([]);
        });

        test(`${namespace}: plural forms follow the en (_one + _other) / tr (_other only) convention`, () => {
            // docs/I18N.md §2: English needs both `_one` and `_other`;
            // Turkish has a single plural form, so only `_other` is required
            // there and i18next never looks up a Turkish `_one`.
            const pluralBasesInEn = new Set(
                enKeys.filter((key) => PLURAL_SUFFIX_PATTERN.test(key)).map(stripPluralSuffix),
            );
            const problems = [];

            for (const base of pluralBasesInEn) {
                const missingEnForms = ['_one', '_other']
                    .map((suffix) => `${base}${suffix}`)
                    .filter((key) => !enKeys.includes(key));

                if (missingEnForms.length > 0) {
                    problems.push(`[en] ${base} is missing form(s): ${missingEnForms.join(', ')}`);
                }

                const trOtherKey = `${base}_other`;

                if (!trKeys.includes(trOtherKey)) {
                    problems.push(`[tr] ${trOtherKey} is missing (Turkish plurals require _other)`);
                }
            }

            expect(
                problems,
                `[${namespace}] plural-form problems:\n${problems.join('\n')}`,
            ).toEqual([]);
        });
    });
});
