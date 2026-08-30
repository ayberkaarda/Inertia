/**
 * Ortak tarih/saat formatlama yardımcıları.
 *
 * Sunucu her zaman UTC saklar ve istemciye ham ISO 8601 damgası gönderir.
 * Görüntüleme tamamen burada yapılır: kullanıcının profilinde seçtiği IANA
 * saat dilimi varsa o kullanılır, yoksa tarayıcının kendi saat dilimine
 * düşülür. Böylece formatlama mantığı her sayfada kopyalanmak zorunda kalmaz.
 */

/**
 * Locale plus any `Intl.DateTimeFormat` option. `timeZone` is intentionally
 * NOT overridable here: it is resolved from the user's preference by
 * `resolveTimeZone()` and set last, so a caller cannot accidentally render a
 * timestamp in the wrong zone.
 */
export type FormatOptions = Omit<Intl.DateTimeFormatOptions, 'timeZone'> & {
    locale?: string | string[];
};

/** Anything `toDate()` knows how to read: ISO string, epoch ms or a `Date`. */
export type DateInput = string | number | Date | null | undefined;

const FALLBACK_TIME_ZONE = 'UTC';

const TIME_OPTIONS: Intl.DateTimeFormatOptions = { hour: '2-digit', minute: '2-digit' };

const DATE_OPTIONS: Intl.DateTimeFormatOptions = {
    year: 'numeric',
    month: 'numeric',
    day: 'numeric',
};

/**
 * Verilen değerin ortam tarafından tanınan bir IANA saat dilimi olup
 * olmadığını söyler.
 *
 * The return type is a type predicate, so a successful check also narrows the
 * argument to `string` for the caller.
 */
export function isValidTimeZone(timeZone: unknown): timeZone is string {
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
 */
export function browserTimeZone(): string {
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
 * @param timeZone Kullanıcının profilindeki `timezone` alanı.
 */
export function resolveTimeZone(timeZone: unknown): string {
    return isValidTimeZone(timeZone) ? timeZone : browserTimeZone();
}

/**
 * Gelen değeri geçerli bir Date'e çevirir; çevrilemiyorsa null döner.
 *
 * Takes `unknown` rather than `DateInput` on purpose: the values it guards are
 * props straight off the wire, and rejecting them at the type level would only
 * move the runtime check to the caller.
 */
export function toDate(value: unknown): Date | null {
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
 * @returns Geçersiz girdide boş string.
 */
function formatWith(
    value: unknown,
    timeZone: unknown,
    options: FormatOptions | undefined,
    defaults: Intl.DateTimeFormatOptions,
): string {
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
 * @param value ISO 8601 damgası, Date veya epoch ms.
 */
export function formatTime(value: unknown, timeZone: unknown, options?: FormatOptions): string {
    return formatWith(value, timeZone, options, TIME_OPTIONS);
}

/**
 * Tarih (varsayılan: kısa sayısal tarih).
 */
export function formatDate(value: unknown, timeZone: unknown, options?: FormatOptions): string {
    return formatWith(value, timeZone, options, DATE_OPTIONS);
}

/**
 * Tarih + saat.
 */
export function formatDateTime(value: unknown, timeZone: unknown, options?: FormatOptions): string {
    return formatWith(value, timeZone, options, { ...DATE_OPTIONS, ...TIME_OPTIONS });
}

const RELATIVE_DIVISIONS: ReadonlyArray<{ amount: number; unit: Intl.RelativeTimeFormatUnit }> = [
    { amount: 60, unit: 'second' },
    { amount: 60, unit: 'minute' },
    { amount: 24, unit: 'hour' },
    { amount: 7, unit: 'day' },
    { amount: 4.34524, unit: 'week' },
    { amount: 12, unit: 'month' },
    { amount: Number.POSITIVE_INFINITY, unit: 'year' },
];

/** Options for `formatRelativeTime`. `now` accepts anything `toDate()` reads. */
export type RelativeTimeOptions = {
    locale?: string | string[];
    now?: DateInput;
};

/**
 * "5 minutes ago" tarzı göreli zaman. Göreli zaman saat diliminden bağımsızdır,
 * bu yüzden timeZone almaz.
 *
 * @returns Geçersiz girdide boş string.
 */
export function formatRelativeTime(value: unknown, options?: RelativeTimeOptions): string {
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
