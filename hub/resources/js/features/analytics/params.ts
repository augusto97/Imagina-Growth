import { useCallback, useMemo, useState } from 'react';
import { useSearchParams } from 'react-router';
import type { CompareMode } from './api';

/*
 * Estado de los tableros en la URL (se puede compartir y sobrevive a recargas):
 * ?range=30d|7d|90d|12m|month|last_month|custom&from=&to=&compare=&site=&channel=&device=&city=
 *
 * Sin `range` en la URL, Resultados abre en el último periodo que la persona eligió en ese espacio de trabajo (guardado en
 * el navegador) o, si nunca eligió, en «Este mes» (0.29.0, R2): la misma cifra del mes que el Inicio.
 *
 * Sin `compare`, «Este mes» y «Mes pasado» se comparan con los mismos días del mes de antes, como el Inicio (0.76.0: la misma
 * cifra subía en el Inicio y bajaba aquí); los demás periodos, con el periodo anterior.
 */

export const RANGE_PRESETS = ['7d', '30d', '90d', '12m', 'month', 'last_month', 'custom'] as const;
export type RangePreset = (typeof RANGE_PRESETS)[number];
export const COMPARE_MODES: CompareMode[] = ['month', 'previous', 'year', 'none'];

/** Los «mismos días del mes pasado» solo existen si el periodo cabe en un mes (Period::MONTH_MAX_DAYS). */
const MONTH_MAX_DAYS = 31;

/** El periodo con el que abre Resultados si la persona nunca eligió otro: «Este mes», como el Inicio. */
export const DEFAULT_RANGE: Exclude<RangePreset, 'custom'> = 'month';

const savedKey = (workspaceId: string) => `igr:results:range:${workspaceId}`;

/** El último periodo que eligió la persona en ese espacio de trabajo (solo los fijos; un rango a mano vive en la URL). */
export function savedRange(workspaceId: string): Exclude<RangePreset, 'custom'> | null {
    try {
        const value = window.localStorage.getItem(savedKey(workspaceId));
        return value !== null && value !== 'custom' && (RANGE_PRESETS as readonly string[]).includes(value) ? (value as Exclude<RangePreset, 'custom'>) : null;
    } catch {
        return null;
    }
}

export function saveRange(workspaceId: string, range: RangePreset): void {
    if (range === 'custom') {
        return;
    }
    try {
        window.localStorage.setItem(savedKey(workspaceId), range);
    } catch {
        // Sin almacenamiento (modo privado): se queda en la URL.
    }
}
export const DEVICES = ['mobile', 'desktop', 'tablet'] as const;

/** Canales de inteligencia.md §2 (los mismos de ChannelClassifier). */
export const CHANNELS = [
    'organic_search',
    'paid_google',
    'paid_meta',
    'paid_tiktok',
    'paid_linkedin',
    'paid_other',
    'organic_social',
    'ai_assistants',
    'referral',
    'email',
    'whatsapp',
    'sms',
    'igr_email',
    'igr_whatsapp',
    'igr_sms',
    'affiliate',
    'referral_program',
    'direct',
    'unknown',
] as const;

export interface AnalyticsParams {
    range: RangePreset;
    from: string;
    to: string;
    compare: CompareMode;
    site: string;
    channel: string;
    device: string;
    city: string;
}

/** Fecha de hoy (Y-m-d) en la zona del espacio de trabajo. */
export function todayIn(timeZone: string, now: Date = new Date()): string {
    try {
        return new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(now);
    } catch {
        return now.toISOString().slice(0, 10);
    }
}

function shift(ymd: string, days: number): string {
    const d = new Date(`${ymd}T12:00:00Z`);
    d.setUTCDate(d.getUTCDate() + days);
    return d.toISOString().slice(0, 10);
}

/** Rango [from, to] (ambos incluidos) de un preset, en la zona del espacio de trabajo. */
export function presetRange(preset: Exclude<RangePreset, 'custom'>, timeZone: string, now: Date = new Date()): { from: string; to: string } {
    const today = todayIn(timeZone, now);
    switch (preset) {
        case '7d':
            return { from: shift(today, -6), to: today };
        case '90d':
            return { from: shift(today, -89), to: today };
        case '12m': {
            // Doce meses del calendario, contando el que va: así ninguna barra es un pedazo de mes (0.84.0).
            const start = new Date(`${today.slice(0, 7)}-01T12:00:00Z`);
            start.setUTCMonth(start.getUTCMonth() - 11);
            return { from: start.toISOString().slice(0, 10), to: today };
        }
        case 'month':
            return { from: `${today.slice(0, 8)}01`, to: today };
        case 'last_month': {
            const firstThis = `${today.slice(0, 8)}01`;
            const lastPrev = shift(firstThis, -1);
            return { from: `${lastPrev.slice(0, 8)}01`, to: lastPrev };
        }
        default:
            return { from: shift(today, -29), to: today };
    }
}

/** Cuántos días tiene un rango, con los dos extremos. */
function days(from: string, to: string): number {
    return Math.round((Date.parse(`${to}T12:00:00Z`) - Date.parse(`${from}T12:00:00Z`)) / 86_400_000) + 1;
}

/** Con qué se compara un periodo si la persona no elige otra cosa. */
export function defaultCompare(range: RangePreset): CompareMode {
    return range === 'month' || range === 'last_month' ? 'month' : 'previous';
}

/** Las comparaciones que aplican al periodo, en el orden del desplegable. */
export function compareOptions(p: Pick<AnalyticsParams, 'from' | 'to'>): CompareMode[] {
    return days(p.from, p.to) <= MONTH_MAX_DAYS ? COMPARE_MODES : COMPARE_MODES.filter((c) => c !== 'month');
}

const isYmd = (v: string | null): v is string => v !== null && /^\d{4}-\d{2}-\d{2}$/.test(v);

export function readParams(search: URLSearchParams, timeZone: string, now: Date = new Date(), fallback: Exclude<RangePreset, 'custom'> = DEFAULT_RANGE): AnalyticsParams {
    const rawRange = search.get('range');
    const from = search.get('from');
    const to = search.get('to');
    const custom = isYmd(from) && isYmd(to) && from <= to;
    const range: RangePreset =
        rawRange === 'custom' ? (custom ? 'custom' : fallback) : (RANGE_PRESETS as readonly string[]).includes(rawRange ?? '') ? (rawRange as RangePreset) : custom ? 'custom' : fallback;
    const dates = range === 'custom' && custom ? { from, to } : presetRange(range === 'custom' ? fallback : range, timeZone, now);
    const asked = search.get('compare') as CompareMode | null;
    const compare = asked !== null && COMPARE_MODES.includes(asked) ? asked : defaultCompare(range);
    return {
        range,
        ...dates,
        compare: compareOptions(dates).includes(compare) ? compare : 'previous',
        site: search.get('site') ?? '',
        channel: search.get('channel') ?? '',
        device: (DEVICES as readonly string[]).includes(search.get('device') ?? '') ? (search.get('device') ?? '') : '',
        city: search.get('city') ?? '',
    };
}

/** Query string que entiende la API (AnalyticsController::period y Filters::fromRequest). */
export function apiQuery(p: AnalyticsParams): string {
    const q = new URLSearchParams({ from: p.from, to: p.to, compare: p.compare });
    for (const key of ['site', 'channel', 'device', 'city'] as const) {
        if (p[key] !== '') {
            q.set(key, p[key]);
        }
    }
    return q.toString();
}

export function activeFilterCount(p: AnalyticsParams): number {
    return (['site', 'channel', 'device', 'city'] as const).filter((k) => p[k] !== '').length;
}

/**
 * «Personalizado» empieza en el periodo y la comparación que se están viendo (0.84.0): sin fechas en la dirección, el rango a
 * mano no existe y el selector volvía a «Este mes». Nada cambia en la pantalla hasta que la persona mueva una fecha.
 */
export function startCustom(seen: AnalyticsParams, patch: Partial<AnalyticsParams>): Partial<AnalyticsParams> {
    return { from: seen.from, to: seen.to, compare: seen.compare, ...patch };
}

export function useAnalyticsParams(timeZone: string, workspaceId?: string) {
    const [search, setSearch] = useSearchParams();
    const [fallback, setFallback] = useState(() => (workspaceId !== undefined ? savedRange(workspaceId) : null) ?? DEFAULT_RANGE);
    const params = useMemo(() => readParams(search, timeZone, new Date(), fallback), [search, timeZone, fallback]);
    const update = useCallback(
        (patch: Partial<AnalyticsParams>) => {
            if (patch.range !== undefined && patch.range !== 'custom') {
                setFallback(patch.range);
                if (workspaceId !== undefined) {
                    saveRange(workspaceId, patch.range);
                }
            }
            setSearch(
                (prev) => {
                    const next = new URLSearchParams(prev);
                    for (const [key, value] of Object.entries(patch.range === 'custom' ? startCustom(readParams(prev, timeZone, new Date(), fallback), patch) : patch) as [string, string | undefined][]) {
                        if (value === '' || value === undefined) {
                            next.delete(key);
                        } else {
                            next.set(key, value);
                        }
                    }
                    if (patch.range !== undefined && patch.range !== 'custom') {
                        next.delete('from');
                        next.delete('to');
                    }
                    const range = patch.range ?? readParams(next, timeZone, new Date(), fallback).range;
                    if (next.get('range') === DEFAULT_RANGE) {
                        next.delete('range');
                    }
                    if (next.get('compare') === defaultCompare(range)) {
                        next.delete('compare');
                    }
                    return next;
                },
                { replace: true },
            );
        },
        [setSearch, workspaceId, timeZone, fallback],
    );
    return { params, update, query: apiQuery(params), search: search.toString() };
}
