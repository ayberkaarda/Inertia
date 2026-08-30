import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const dirname = path.dirname(fileURLToPath(import.meta.url));

export default defineConfig({
    plugins: [react()],
    resolve: {
        alias: {
            // Keep in sync with the "@/*" path mapping in tsconfig.json.
            '@': path.resolve(dirname, 'resources/js'),
        },
    },
    test: {
        environment: 'jsdom',
        globals: true,
        setupFiles: ['resources/js/test/setup.js'],
        include: ['resources/js/**/*.test.{js,jsx,ts,tsx}'],
        coverage: {
            provider: 'v8',
            reporter: ['text', 'html'],
            include: ['resources/js/**/*.{js,jsx,ts,tsx}'],
            exclude: [
                'resources/js/test/**',
                'resources/js/**/*.test.{js,jsx,ts,tsx}',
                // Type-only modules: erased at build time, so they carry no
                // statements for v8 to attribute coverage to.
                'resources/js/types/**',
            ],
        },
    },
});
