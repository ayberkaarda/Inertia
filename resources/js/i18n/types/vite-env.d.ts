/// <reference types="vite/client" />

// Pulls in Vite's ambient types so `import.meta.glob` (used by
// `resources/js/i18n/index.ts` to collect the locale bundles) and
// `import.meta.env` are known to `tsc`. It lives here because
// `resources/js/i18n` is the first TypeScript module in the project to use a
// Vite-specific `import.meta` API.
