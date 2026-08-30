import '@testing-library/jest-dom';

// jsdom does not implement layout/scrolling APIs. Several pages (e.g. the
// chat Room) call scrollIntoView() in a useEffect; without a stub that throws
// during render and fails otherwise-unrelated tests.
if (typeof Element !== 'undefined' && !Element.prototype.scrollIntoView) {
    Element.prototype.scrollIntoView = () => {};
}

// Node ships an experimental `localStorage` global that shadows jsdom's inside
// the Vitest worker and prints an ExperimentalWarning on every single access.
// i18next's language detector reads it during init, so without a real
// implementation in place the run is buried in warnings. An in-memory stub is
// enough here: nothing in the suite asserts on persistence.
function createMemoryStorage() {
    const store = new Map();

    return {
        get length() {
            return store.size;
        },
        key: (index) => Array.from(store.keys())[index] ?? null,
        getItem: (key) => (store.has(String(key)) ? store.get(String(key)) : null),
        setItem: (key, value) => void store.set(String(key), String(value)),
        removeItem: (key) => void store.delete(String(key)),
        clear: () => store.clear(),
    };
}

for (const target of new Set([globalThis, globalThis.window].filter(Boolean))) {
    Object.defineProperty(target, 'localStorage', {
        configurable: true,
        writable: true,
        value: createMemoryStorage(),
    });
}

// i18n is initialised for real (not mocked) so every component that calls t()
// renders the same copy the browser would. Imported dynamically because a
// static import is hoisted above the localStorage stub above, and i18next runs
// language detection at import time.
const { default: i18n } = await import('@/i18n');

// The language is pinned to the fallback `en` bundle, which by convention
// holds the literal English strings the UI shipped with — that is what keeps
// existing assertions on English text valid, and what makes a missing or
// renamed key fail a test instead of silently resolving to something else.
// Without the pin the detector would read the environment's navigator and the
// language could differ between machines. Mocking `react-i18next` per test
// file would give neither property.
if (i18n.language !== 'en') {
    await i18n.changeLanguage('en');
}
