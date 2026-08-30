import 'i18next';
import type vault from '../locales/en/vault.json';

declare module 'i18next' {
    interface ResourceNamespaceMap {
        vault: typeof vault;
    }
}
