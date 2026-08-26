/**
 * Ortak tarih/saat formatlama yardımcıları.
 *
 * Sunucu her zaman UTC saklar ve istemciye ham ISO 8601 damgası gönderir.
 * Görüntüleme tamamen burada yapılır: kullanıcının profilinde seçtiği IANA
 * saat dilimi varsa o kullanılır, yoksa tarayıcının kendi saat dilimine
 * düşülür. Böylece formatlama mantığı her sayfada kopyalanmak zorunda kalmaz.
 */

const FALLBACK_TIME_ZONE = 'UTC';

const TIME_OPTIONS = { hour: '2-digit', minute: '2-digit' };

const DATE_OPTIONS = { year: 'numeric', month: 'numeric', day: 'numeric' };

/**
 * Verilen değerin ortam tarafından tanınan bir IANA saat dilimi olup
 * olmadığını söyler.
 *
 * @param {unknown} timeZone
 * @returns {boolean}
 */
export function isValidTimeZone(timeZone) {
    if (typeof timeZone !== 'string' || timeZone.trim() === '') {
        return false;
    }

    try {
        new Intl.DateTimeFormat('en-US', { timeZone });

        return true;
    } catch {
        return false;
    }
}

/**
 * Tarayıcının çözümlediği saat dilimi. Ortam bunu veremezse UTC'ye düşer.
 *
 * @returns {string}
 */
export function browserTimeZone() {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || FALLBACK_TIME_ZONE;
    } catch {
        return FALLBACK_TIME_ZONE;
    }
}

/**
 * Kullanılacak saat dilimini seçer: kullanıcının tercihi geçerliyse o,
 * değilse tarayıcınınki.
 *
 * @param {unknown} timeZone Kullanıcının profilindeki `timezone` alanı.
 * @returns {string}
 */
export function resolveTimeZone(timeZone) {
    return isValidTimeZone(timeZone) ? timeZone : browserTimeZone();
}

/**
 * Gelen değeri geçerli bir Date'e çevirir; çevrilemiyorsa null döner.
 *
 * @param {unknown} value
 * @returns {Date|null}
 */
export function toDate(value) {
    if (value instanceof Date) {
        return Number.isNaN(value.getTime()) ? null : value;
    }

    if (typeof value !== 'string' && typeof value !== 'number') {
        return null;
    }

    if (typeof value === 'string' && value.trim() === '') {
        return null;
    }

    const date = new Date(value);

    return Number.isNaN(date.getTime()) ? null : date;
}

/**
 * @param {unknown} value
 * @param {unknown} timeZone
 * @param {{ locale?: string|string[] }} options
 * @param {Intl.DateTimeFormatOptions} defaults
 * @returns {string} Geçersiz girdide boş string.
 */
function formatWith(value, timeZone, options, defaults) {
    const date = toDate(value);

    if (!date) {
        return '';
    }

    const { locale, ...overrides } = options ?? {};

    try {
        return new Intl.DateTimeFormat(locale, {
            ...defaults,
            ...overrides,
            timeZone: resolveTimeZone(timeZone),
        }).format(date);
    } catch {
        return '';
    }
}

/**
 * Saat (varsayılan: saat:dakika).
 *
 * @param {unknown} value ISO 8601 damgası, Date veya epoch ms.
 * @param {unknown} timeZone
 * @param {{ locale?: string|string[] }} [options]
 * @returns {string}
 */
export function formatTime(value, timeZone, options) {
    return formatWith(value, timeZone, options, TIME_OPTIONS);
}

/**
 * Tarih (varsayılan: kısa sayısal tarih).
 *
 * @param {unknown} value
 * @param {unknown} timeZone
 * @param {{ locale?: string|string[] }} [options]
 * @returns {string}
 */
export function formatDate(value, timeZone, options) {
    return formatWith(value, timeZone, options, DATE_OPTIONS);
}

/**
 * Tarih + saat.
 *
 * @param {unknown} value
 * @param {unknown} timeZone
 * @param {{ locale?: string|string[] }} [options]
 * @returns {string}
 */
export function formatDateTime(value, timeZone, options) {
    return formatWith(value, timeZone, options, { ...DATE_OPTIONS, ...TIME_OPTIONS });
}

const RELATIVE_DIVISIONS = [
    { amount: 60, unit: 'second' },
    { amount: 60, unit: 'minute' },
    { amount: 24, unit: 'hour' },
    { amount: 7, unit: 'day' },
    { amount: 4.34524, unit: 'week' },
    { amount: 12, unit: 'month' },
    { amount: Number.POSITIVE_INFINITY, unit: 'year' },
];

/**
 * "5 minutes ago" tarzı göreli zaman. Göreli zaman saat diliminden bağımsızdır,
 * bu yüzden timeZone almaz.
 *
 * @param {unknown} value
 * @param {{ locale?: string|string[], now?: number|Date }} [options]
 * @returns {string} Geçersiz girdide boş string.
 */
export function formatRelativeTime(value, options) {
    const date = toDate(value);

    if (!date) {
        return '';
    }

    const { locale, now } = options ?? {};
    const reference = toDate(now) ?? new Date();

    let duration = (date.getTime() - reference.getTime()) / 1000;

    try {
        const formatter = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });

        for (const division of RELATIVE_DIVISIONS) {
            if (Math.abs(duration) < division.amount) {
                return formatter.format(Math.round(duration), division.unit);
            }

            duration /= division.amount;
        }

        return '';
    } catch {
        return '';
    }
}
