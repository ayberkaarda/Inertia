import 'i18next';
import type talent from '../locales/en/talent.json';

declare module 'i18next' {
    interface ResourceNamespaceMap {
        talent: typeof talent;
    }
}
