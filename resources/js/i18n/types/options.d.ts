import 'i18next';

// Scalar i18next type options. Must match `init()` in
// `resources/js/i18n/index.ts`; they tell TypeScript how a key string is
// parsed (`layout:nav.dashboard` = namespace `layout`, path `nav.dashboard`)
// and that a lookup never yields `null`.
//
// Namespace *contents* are declared one file per namespace next to this one
// (`common.d.ts`, `layout.d.ts`, ...) through i18next's `ResourceNamespaceMap`
// registry, so adding a namespace never means editing a shared file.
declare module 'i18next' {
    interface CustomTypeOptions {
        defaultNS: 'common';
        nsSeparator: ':';
        keySeparator: '.';
        returnNull: false;
    }
}
