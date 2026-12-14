/** Formatos según la moneda y la configuración regional del espacio de trabajo (hub/CLAUDE.md §14). */

import { dateTimeFormat, numberFormat, relativeTimeFormat } from './intlCache';

/**
 * Convierte una fecha de la API. Las fechas sin zona (p. ej. «2026-11-18 02:05:00»,
 * que salen tal cual de la base) están en UTC: el hub guarda todo en UTC.
 */
export function parseApiDate(value: string): Date {
    if (/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?$/.test(value)) {
        return new Date(`${value.replace(' ', 'T')}Z`);
    }
    if (/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return new Date(`${value}T12:00:00Z`);
    }
    return new Date(value);
}

const ZERO_DECIMAL = new Set(['COP', 'CLP', 'PYG', 'JPY', 'VES']);

/**
 * «$ 954.273» → «$954.273»: el símbolo pegado a la cifra, como se escribe en Colombia y como escribe el hub
 * (`Insights\Money::format`), así una tarjeta nunca mezcla los dos formatos (E21). Solo quita el espacio entre un
 * símbolo que termina en «$» y la cifra (también «-$ 5.000» y «US$ 0,15»); un código («COP 5.000») queda igual.
 */
export function tightCurrency(formatted: string): string {
    return formatted.replace(/\$[\s\u00a0\u202f]+(?=[\d-])/u, '$$');
}

export function formatMoney(value: string | number | null | undefined, currency: string, locale = 'es-CO'): string {
    const amount = typeof value === 'string' ? Number(value) : (value ?? 0);
    const digits = ZERO_DECIMAL.has(currency.toUpperCase()) ? 0 : 2;
    try {
        return tightCurrency(
            numberFormat(locale, {
                style: 'currency',
                currency,
                minimumFractionDigits: digits,
                maximumFractionDigits: digits,
            }).format(Number.isFinite(amount) ? amount : 0),
        );
    } catch {
        return `${currency} ${String(amount)}`;
    }
}

/**
 * Un estimado redondo (0.33.0, R13): dos cifras significativas y en corto, «$2,3 M» en lugar de «$2.345.678», para
 * que un impacto estimado no parezca exacto. La pantalla lo acompaña de «unos» (`common.about`).
 */
export function formatEstimate(value: string | number | null | undefined, currency: string, locale = 'es-CO'): string {
    const amount = typeof value === 'string' ? Number(value) : (value ?? 0);
    const safe = Number.isFinite(amount) ? amount : 0;
    const rounded = safe === 0 ? 0 : Number(safe.toPrecision(2));
    try {
        return tightCurrency(
            numberFormat(locale, { style: 'currency', currency, notation: 'compact', minimumFractionDigits: 0, maximumFractionDigits: 1 }).format(rounded),
        );
    } catch {
        return `${currency} ${String(rounded)}`;
    }
}

export function formatNumber(value: number | null | undefined, locale = 'es-CO'): string {
    return numberFormat(locale).format(value ?? 0);
}

export function formatPercent(ratio: number | null | undefined, locale = 'es-CO', digits = 0): string {
    return numberFormat(locale, { style: 'percent', maximumFractionDigits: digits }).format(ratio ?? 0);
}

export function formatDateTime(iso: string | null | undefined, locale = 'es-CO', timeZone?: string): string {
    if (!iso) {
        return '—';
    }
    const date = parseApiDate(iso);
    if (Number.isNaN(date.getTime())) {
        return '—';
    }
    return dateTimeFormat(locale, { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit', timeZone }).format(date);
}

export function formatDate(iso: string | null | undefined, locale = 'es-CO', timeZone?: string): string {
    if (!iso) {
        return '—';
    }
    const date = parseApiDate(iso);
    if (Number.isNaN(date.getTime())) {
        return '—';
    }
    return dateTimeFormat(locale, { day: 'numeric', month: 'short', year: 'numeric', timeZone }).format(date);
}

/**
 * «diciembre de 2026» para un periodo `AAAA-MM` (0.34.0, A13): la persona nunca lee «Periodo 2026-12». Si el texto no es
 * un mes, se devuelve tal cual.
 */
export function formatPeriod(period: string | null | undefined, locale = 'es-CO'): string {
    if (!period) {
        return '—';
    }
    const match = /^(\d{4})-(\d{2})$/.exec(period);
    if (match === null) {
        return period;
    }
    const month = Number(match[2]);
    if (month < 1 || month > 12) {
        return period;
    }
    return dateTimeFormat(locale, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(Date.UTC(Number(match[1]), month - 1, 1)));
}

/** «hace 5 minutos», «en 3 días». */
export function formatRelative(iso: string | null | undefined, locale = 'es-CO', now: Date = new Date()): string {
    if (!iso) {
        return '—';
    }
    const then = parseApiDate(iso).getTime();
    if (Number.isNaN(then)) {
        return '—';
    }
    const seconds = Math.round((then - now.getTime()) / 1000);
    const rtf = relativeTimeFormat(locale, { numeric: 'auto' });
    const abs = Math.abs(seconds);
    if (abs < 60) {
        return rtf.format(seconds, 'second');
    }
    if (abs < 3600) {
        return rtf.format(Math.round(seconds / 60), 'minute');
    }
    if (abs < 86400) {
        return rtf.format(Math.round(seconds / 3600), 'hour');
    }
    if (abs < 2592000) {
        return rtf.format(Math.round(seconds / 86400), 'day');
    }
    return rtf.format(Math.round(seconds / 2592000), 'month');
}
