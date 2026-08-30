import js from '@eslint/js';
import react from 'eslint-plugin-react';
import reactHooks from 'eslint-plugin-react-hooks';
import globals from 'globals';
import tseslint from 'typescript-eslint';

export default [
    {
        ignores: ['node_modules', 'public/build', 'vendor', 'storage', 'bootstrap/cache'],
    },
    js.configs.recommended,
    {
        files: ['resources/js/**/*.{js,jsx}'],
        plugins: {
            react,
            'react-hooks': reactHooks,
        },
        languageOptions: {
            ecmaVersion: 'latest',
            sourceType: 'module',
            parserOptions: {
                ecmaFeatures: { jsx: true },
            },
            globals: {
                ...globals.browser,
                ...globals.node,
                route: 'readonly',
                Ziggy: 'readonly',
            },
        },
        settings: {
            react: { version: '18.2' },
        },
        rules: {
            ...react.configs.recommended.rules,
            ...reactHooks.configs.recommended[0].rules,

            // Vite uses the automatic JSX runtime, so React does not need to
            // be in scope for JSX to work.
            'react/react-in-jsx-scope': 'off',
            'react/prop-types': 'off',

            // The existing codebase (pre-dating this lint setup) has a large
            // number of violations of these rules. They are downgraded to
            // warnings so `npm run lint` can pass in CI without requiring an
            // upfront rewrite of components this task does not own. See the
            // task report for the rationale on each one.
            'no-unused-vars': 'warn',
            'no-empty': 'warn',
            'no-prototype-builtins': 'warn',
            'react/no-unescaped-entities': 'warn',
            'react-hooks/exhaustive-deps': 'warn',
        },
    },
    // TypeScript core slice (Faz 7). Only `resources/js/**/*.{ts,tsx}` is
    // matched, so the .js/.jsx block above — and its deliberately downgraded
    // rules — is left untouched.
    //
    // `recommended` and NOT `recommendedTypeChecked`: type-aware rules would
    // need a full program per lint run, and `npm run typecheck` (tsc) already
    // owns type correctness. ESLint here only covers what tsc does not.
    ...tseslint.config({
        files: ['resources/js/**/*.{ts,tsx}'],
        extends: [...tseslint.configs.recommended],
        languageOptions: {
            globals: {
                ...globals.browser,
                ...globals.node,
                route: 'readonly',
                Ziggy: 'readonly',
            },
        },
    }),
    {
        files: ['resources/js/**/*.test.{js,jsx,ts,tsx}', 'resources/js/test/**/*.{js,jsx,ts,tsx}'],
        languageOptions: {
            globals: {
                ...globals.browser,
                ...globals.node,
                ...globals.vitest,
            },
        },
    },
    {
        files: ['playwright.config.js', 'e2e/**/*.js'],
        languageOptions: {
            globals: { ...globals.node, ...globals.browser },
        },
    },
];
