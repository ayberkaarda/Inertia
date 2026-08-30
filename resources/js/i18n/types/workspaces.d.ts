import 'i18next';
import type workspaces from '../locales/en/workspaces.json';

declare module 'i18next' {
    interface ResourceNamespaceMap {
        workspaces: typeof workspaces;
    }
}
