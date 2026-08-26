import { describe, test, expect, vi, afterEach } from 'vitest';
import {
    browserTimeZone,
    formatDate,
    formatDateTime,
    formatRelativeTime,
    formatTime,
    isValidTimeZone,
    resolveTimeZone,
    toDate,
} from './datetime';

// The server always stores and sends UTC. 2026-08-26T10:30:00Z is 13:30 in
// Istanbul (UTC+3) and 06:30 in New York (UTC-4, DST), which makes the
// timezone offset visible in every assertion below.
const UTC_ISO = '2026-08-26T10:30:00.000000Z';

// Formatting is locale-sensitive, so every assertion pins an explicit locale
// instead of relying on whatever the test runner's default happens to be.
const LOCALE = 'en-GB';

const RealDateTimeFormat = Intl.DateTimeFormat;

/**
 * Pretends the browser resolves to `timeZone`. Only the zero-argument call
 * (the one browserTimeZone() makes) is faked; calls that pass an explicit
 * timeZone keep the real implementation, so IANA validation and formatting
 * still behave normally.
 */
function stubBrowserTimeZone(timeZone) {
    vi.spyOn(Intl, 'DateTimeFormat').mockImplementation(
        function DateTimeFormatMock(locale, options) {
            if (options?.timeZone) {
                return new RealDateTimeFormat(locale, options);
            }

            return { resolvedOptions: () => ({ timeZone }) };
        },
    );
}

afterEach(() => {
    vi.restoreAllMocks();
});

describe('isValidTimeZone', () => {
    test('accepts IANA identifiers', () => {
        expect(isValidTimeZone('Europe/Istanbul')).toBe(true);
        expect(isValidTimeZone('UTC')).toBe(true);
    });

    test('rejects junk, empty strings and non-strings', () => {
        expect(isValidTimeZone('Mars/Olympus_Mons')).toBe(false);
        expect(isValidTimeZone('')).toBe(false);
        expect(isValidTimeZone('   ')).toBe(false);
        expect(isValidTimeZone(null)).toBe(false);
        expect(isValidTimeZone(undefined)).toBe(false);
        expect(isValidTimeZone(42)).toBe(false);
    });
});

describe('resolveTimeZone', () => {
    test('uses the given timezone when it is valid', () => {
        expect(resolveTimeZone('Europe/Istanbul')).toBe('Europe/Istanbul');
    });

    test('falls back to the browser timezone when no preference is set', () => {
        stubBrowserTimeZone('Asia/Tokyo');

        expect(resolveTimeZone(null)).toBe('Asia/Tokyo');
        expect(resolveTimeZone(undefined)).toBe('Asia/Tokyo');
    });

    test('falls back to the browser timezone when the preference is invalid', () => {
        const browser = browserTimeZone();

        expect(resolveTimeZone('Mars/Olympus_Mons')).toBe(browser);
    });
});

describe('toDate', () => {
    test('parses ISO strings, epoch millis and Date instances', () => {
        expect(toDate(UTC_ISO)?.toISOString()).toBe('2026-08-26T10:30:00.000Z');
        expect(toDate(Date.UTC(2026, 7, 26, 10, 30))?.toISOString()).toBe(
            '2026-08-26T10:30:00.000Z',
        );
        expect(toDate(new Date(UTC_ISO))?.toISOString()).toBe('2026-08-26T10:30:00.000Z');
    });

    test('returns null for anything unparseable', () => {
        expect(toDate(null)).toBeNull();
        expect(toDate(undefined)).toBeNull();
        expect(toDate('')).toBeNull();
        expect(toDate('   ')).toBeNull();
        expect(toDate('not a date')).toBeNull();
        expect(toDate(new Date('nope'))).toBeNull();
        expect(toDate({})).toBeNull();
    });
});

describe('formatTime', () => {
    test('renders the same UTC instant as a different wall clock per timezone', () => {
        expect(formatTime(UTC_ISO, 'UTC', { locale: LOCALE })).toBe('10:30');
        expect(formatTime(UTC_ISO, 'Europe/Istanbul', { locale: LOCALE })).toBe('13:30');
        expect(formatTime(UTC_ISO, 'America/New_York', { locale: LOCALE })).toBe('06:30');
        expect(formatTime(UTC_ISO, 'Asia/Tokyo', { locale: LOCALE })).toBe('19:30');
    });

    test('falls back to the browser timezone when the preference is missing or invalid', () => {
        stubBrowserTimeZone('Europe/Istanbul');

        // resolveTimeZone must consult the browser, not silently use UTC.
        expect(resolveTimeZone(undefined)).toBe('Europe/Istanbul');
        expect(resolveTimeZone('Mars/Olympus_Mons')).toBe('Europe/Istanbul');
        expect(formatTime(UTC_ISO, undefined, { locale: LOCALE })).toBe('13:30');
    });

    test('honours Intl option overrides', () => {
        expect(formatTime(UTC_ISO, 'Europe/Istanbul', { locale: LOCALE, second: '2-digit' })).toBe(
            '13:30:00',
        );
    });

    test('returns an empty string instead of throwing on invalid input', () => {
        expect(formatTime(null, 'Europe/Istanbul')).toBe('');
        expect(formatTime(undefined, 'Europe/Istanbul')).toBe('');
        expect(formatTime('not a date', 'Europe/Istanbul')).toBe('');
    });
});

describe('formatDate', () => {
    test('rolls the calendar date over when the timezone crosses midnight', () => {
        // 22:30 UTC is still 26 August in London but already 27 August in Istanbul.
        const lateNight = '2026-08-26T22:30:00.000000Z';

        expect(formatDate(lateNight, 'Europe/London', { locale: LOCALE })).toBe('26/08/2026');
        expect(formatDate(lateNight, 'Europe/Istanbul', { locale: LOCALE })).toBe('27/08/2026');
    });

    test('returns an empty string for invalid input', () => {
        expect(formatDate('', 'UTC')).toBe('');
    });
});

describe('formatDateTime', () => {
    test('combines date and time in the target timezone', () => {
        expect(formatDateTime(UTC_ISO, 'Europe/Istanbul', { locale: LOCALE })).toBe(
            '26/08/2026, 13:30',
        );
        expect(formatDateTime(UTC_ISO, 'UTC', { locale: LOCALE })).toBe('26/08/2026, 10:30');
    });

    test('returns an empty string for invalid input', () => {
        expect(formatDateTime(undefined, 'UTC')).toBe('');
    });
});

describe('formatRelativeTime', () => {
    const now = '2026-08-26T12:00:00.000Z';

    test('describes past instants relative to the reference point', () => {
        expect(formatRelativeTime('2026-08-26T11:30:00.000Z', { locale: 'en', now })).toBe(
            '30 minutes ago',
        );
        expect(formatRelativeTime('2026-08-26T09:00:00.000Z', { locale: 'en', now })).toBe(
            '3 hours ago',
        );
        expect(formatRelativeTime('2026-08-23T12:00:00.000Z', { locale: 'en', now })).toBe(
            '3 days ago',
        );
        expect(formatRelativeTime('2025-02-26T12:00:00.000Z', { locale: 'en', now })).toBe(
            'last year',
        );
        expect(formatRelativeTime('2024-08-26T12:00:00.000Z', { locale: 'en', now })).toBe(
            '2 years ago',
        );
    });

    test('is independent of the viewer timezone', () => {
        const value = '2026-08-26T11:00:00.000Z';

        expect(formatRelativeTime(value, { locale: 'en', now })).toBe('1 hour ago');
    });

    test('returns an empty string for invalid input', () => {
        expect(formatRelativeTime(null)).toBe('');
        expect(formatRelativeTime('not a date')).toBe('');
    });
});
