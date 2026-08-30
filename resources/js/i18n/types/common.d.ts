import 'i18next';
import type common from '../locales/en/common.json';

// The `en` bundle is the source of truth for which keys exist: it is the
// fallback language, so it is the only one guaranteed to be complete.
declare module 'i18next' {
    interface ResourceNamespaceMap {
        common: typeof common;
    }
}
