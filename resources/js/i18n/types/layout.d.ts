import 'i18next';
import type layout from '../locales/en/layout.json';

declare module 'i18next' {
    interface ResourceNamespaceMap {
        layout: typeof layout;
    }
}
