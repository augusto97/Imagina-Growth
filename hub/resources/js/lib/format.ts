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

let businessZone: string | undefined;

/**
 * La zona horaria del negocio abierto (0.84.0, R29): la de toda fecha que no pida otra. Antes, unas sesenta fechas salían en la del
 * equipo de quien miraba: desde otro país, el mismo cobro tenía una hora en una pantalla y otra en la de al lado. La pone quien abre
 * el negocio (`WorkspaceGuard`, `OnboardingShell`), antes de pintar sus pantallas; sin negocio abierto, la del equipo.
 */
export function setBusinessTimeZone(timeZone: string | null | undefined): void {
    businessZone = timeZone || undefined;
}

const ZERO_DECIMAL = new Set(['COP', 'CLP', 'PYG', 'JPY', 'VES']);

/** Con cuántos decimales se ve un monto en esa moneda; en pesos colombianos, ninguno. */
export function moneyDigits(currency: string): number {
    return ZERO_DECIMAL.has(currency.toUpperCase()) ? 0 : 2;
}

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
    const digits = moneyDigits(currency);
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

/** Una cifra de dinero corta para el celular: «$2,19 M», «$850 k». */
export function compactMoney(value: string | number, currency: string, locale: string): string {
    const amount = Number(value);
    try {
        return tightCurrency(numberFormat(locale, { style: 'currency', currency, notation: 'compact', minimumFractionDigits: 0, maximumFractionDigits: 2 }).format(Number.isFinite(amount) ? amount : 0));
    } catch {
        return `${currency} ${formatNumber(amount, locale)}`;
    }
}

export function formatNumber(value: number | null | undefined, locale = 'es-CO'): string {
    return numberFormat(locale).format(value ?? 0);
}

export function formatPercent(ratio: number | null | undefined, locale = 'es-CO', digits = 0): string {
    return numberFormat(locale, { style: 'percent', maximumFractionDigits: digits }).format(ratio ?? 0);
}

/** El signo de un cambio con el valor sin signo: el menos es el de verdad («−»), y lo que se redondea a cero no lleva. */
function signed(value: number, digits: number, write: (absolute: number) => string): string {
    const rounded = Number(value.toFixed(digits));
    return `${rounded > 0 ? '+' : rounded < 0 ? '−' : ''}${write(Math.abs(rounded))}`;
}

/** Un cambio relativo con su signo: «+12%», «−42%» (`ratio`: −0,42). Igual en todas las pantallas (0.84.0, R36). */
export function formatChange(ratio: number, locale = 'es-CO', digits = 0): string {
    return signed(ratio * 100, digits, (v) => formatPercent(v / 100, locale, digits));
}

/**
 * El cambio de una tasa, en puntos y con su signo («−23,8»): de 57,1% a 33,3% baja 23,8 puntos; decir que «bajó 42%» es
 * el porcentaje de un porcentaje. `points` ya viene en puntos; la pantalla lo escribe con `common.changePoints`.
 */
export function formatPoints(points: number, locale = 'es-CO', digits = 1): string {
    return signed(points, digits, (v) => numberFormat(locale, { maximumFractionDigits: digits }).format(v));
}

export function formatDateTime(iso: string | null | undefined, locale = 'es-CO', timeZone: string | undefined = businessZone): string {
    if (!iso) {
        return '—';
    }
    const date = parseApiDate(iso);
    if (Number.isNaN(date.getTime())) {
        return '—';
    }
    return dateTimeFormat(locale, { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit', timeZone }).format(date);
}

export function formatDate(iso: string | null | undefined, locale = 'es-CO', timeZone: string | undefined = businessZone): string {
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

/**
 * Dos días seguidos en palabras, sin repetir el mes ni el año («14» y «20 de diciembre de 2026»), para «Semana del {{from}} al {{to}}»
 * (0.84.0). Son días del calendario (AAAA-MM-DD), sin zona horaria.
 */
export function daySpan(from: string, to: string, locale = 'es-CO'): { from: string; to: string } {
    const [a, b] = [parseApiDate(from), parseApiDate(to)];
    if (Number.isNaN(a.getTime()) || Number.isNaN(b.getTime())) {
        return { from, to };
    }
    const sameYear = a.getUTCFullYear() === b.getUTCFullYear();
    const write = (date: Date, month: boolean, year: boolean) =>
        dateTimeFormat(locale, { day: 'numeric', ...(month ? { month: 'long' } : {}), ...(year ? { year: 'numeric' } : {}), timeZone: 'UTC' }).format(date);
    return { from: write(a, !sameYear || a.getUTCMonth() !== b.getUTCMonth(), !sameYear), to: write(b, true, true) };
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
