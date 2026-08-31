import '../css/app.css';
import './bootstrap';
// Side-effect import: initialises i18next (language detection, resource
// bundles, <html lang> sync) before the first component renders.
import './i18n';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.jsx`,
            // Excludes `*.test.jsx` — otherwise it also matches test files and
            // `npm run build` publishes them (with @testing-library) as dead
            // static chunks. Negative globs need their own key: Vite's
            // `import.meta.glob` only applies exclusions listed alongside the
            // positive pattern, not applied after the fact.
            import.meta.glob(['./Pages/**/*.jsx', '!./Pages/**/*.test.jsx']),
        ),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(<App {...props} />);
    },
    progress: {
        color: '#4B5563',
    },
});
