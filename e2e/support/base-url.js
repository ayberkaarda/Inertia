// Single source of truth for the app's base URL, shared between
// playwright.config.js (`use.baseURL`) and the global warm-up setup so the
// two can never drift apart.
export const BASE_URL = 'http://localhost:8000';
