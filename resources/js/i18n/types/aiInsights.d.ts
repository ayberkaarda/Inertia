import 'i18next';
import type aiInsights from '../locales/en/aiInsights.json';

declare module 'i18next' {
    interface ResourceNamespaceMap {
        aiInsights: typeof aiInsights;
    }
}
