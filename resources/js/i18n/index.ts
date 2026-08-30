import i18n from 'i18next';
import LanguageDetector from 'i18next-browser-languagedetector';
import { initReactI18next } from 'react-i18next';

/**
 * The languages the interface ships with. `en` is first because it is the
 * fallback: every key is guaranteed to exist there.
 */
export const SUPPORTED_LANGUAGES = ['en', 'tr'] as const;

export type SupportedLanguage = (typeof SUPPORTED_LANGUAGES)[number];

export const FALLBACK_LANGUAGE: SupportedLanguage = 'en';

/**
 * Namespace used when a key carries no `namespace:` prefix. Keys are always
 * written fully qualified (`t('layout:nav.dashboard')`), so this only matters
 * for i18next internals and for `useTranslation()` without arguments.
 */
export const DEFAULT_NAMESPACE = 'common';

/** localStorage key the detector reads from and writes the chosen language to. */
export const LANGUAGE_STORAGE_KEY = 'neurallink.language';

type TranslationBundle = Record<string, unknown>;

/**
 * Every locale file is pulled in eagerly at build time, so a new namespace is
 * picked up by dropping `locales/<lang>/<namespace>.json` into place — no edit
 * to this file. Eager (not lazy) on purpose: the bundles are a few kilobytes
 * of JSON, and loading them asynchronously would mean the first paint happens
 * before the translations exist, i.e. a flash of missing text on every visit.
 */
const localeModules = import.meta.glob<{ default: TranslationBundle }>('./locales/*/*.json', {
    eager: true,
});

const LOCALE_PATH_PATTERN = /\/locales\/([^/]+)\/([^/]+)\.json$/;

function buildResources(): Record<string, Record<string, TranslationBundle>> {
    const bundles: Record<string, Record<string, TranslationBundle>> = {};

    for (const [path, module] of Object.entries(localeModules)) {
        const match = LOCALE_PATH_PATTERN.exec(path);

        if (!match) {
            continue;
        }

        const language = match[1];
        const namespace = match[2];

        if (!bundles[language]) {
            bundles[language] = {};
        }

        bundles[language][namespace] = module.default;
    }

    return bundles;
}

/** `{ en: { common: {...}, layout: {...} }, tr: { ... } }` */
export const resources = buildResources();

/** Namespace list derived from the fallback language, which is the complete one. */
export const namespaces = Object.keys(resources[FALLBACK_LANGUAGE] ?? {}).sort();

/**
 * Keep `<html lang>` in step with the active language. Screen readers,
 * hyphenation and `:lang()` styling all key off this attribute.
 */
function syncDocumentLanguage(language: string): void {
    if (typeof document !== 'undefined') {
        document.documentElement.setAttribute('lang', language);
    }
}

// Registered before init() so the very first `initialized` event is caught.
i18n.on('initialized', () => syncDocumentLanguage(i18n.resolvedLanguage ?? FALLBACK_LANGUAGE));
i18n.on('languageChanged', syncDocumentLanguage);

void i18n
    .use(LanguageDetector)
    .use(initReactI18next)
    .init({
        resources,
        ns: namespaces,
        defaultNS: DEFAULT_NAMESPACE,
        fallbackLng: FALLBACK_LANGUAGE,
        supportedLngs: [...SUPPORTED_LANGUAGES],
        // A `tr-TR` browser must resolve to the `tr` bundle, not to a missing
        // `tr-TR` one.
        load: 'languageOnly',
        nonExplicitSupportedLngs: true,
        nsSeparator: ':',
        keySeparator: '.',
        detection: {
            // A previously stored choice wins over the browser; without a
            // stored choice a Turkish browser gets Turkish and everyone else
            // falls back to English.
            order: ['localStorage', 'navigator'],
            caches: ['localStorage'],
            lookupLocalStorage: LANGUAGE_STORAGE_KEY,
        },
        interpolation: {
            // React escapes everything it renders; escaping here as well would
            // double-encode `&`, `<` and quotes inside interpolated values.
            escapeValue: false,
        },
        react: {
            // Every bundle is compiled into the app, so there is never anything
            // to await and no <Suspense> boundary to hit.
            useSuspense: false,
        },
    });

syncDocumentLanguage(i18n.resolvedLanguage ?? FALLBACK_LANGUAGE);

export default i18n;
