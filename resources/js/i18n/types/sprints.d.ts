import 'i18next';
import type sprints from '../locales/en/sprints.json';

declare module 'i18next' {
    interface ResourceNamespaceMap {
        sprints: typeof sprints;
    }
}
