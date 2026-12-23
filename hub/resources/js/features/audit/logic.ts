/*
 * Registro de actividad legible (0.31.0, A8), lógica pura probada con Vitest. Los textos de cada acción, los tipos y
 * quién lo hizo llegan del hub en palabras (lang/es/audit.php): la SPA no traduce claves técnicas.
 */

export interface AuditFilters {
    /** `usr_…`, `ai`, `api`, `system` o vacío (todas las personas). */
    user: string;
    /** Un tipo de `meta.types` o vacío. */
    type: string;
    /** AAAA-MM-DD en la zona del negocio, o vacío. */
    from: string;
    to: string;
}

export const EMPTY_FILTERS: AuditFilters = { user: '', type: '', from: '', to: '' };

/** Los filtros en la URL, en español para quien la comparte: `?persona=&tipo=&desde=&hasta=`. */
const URL_KEYS: Record<keyof AuditFilters, string> = { user: 'persona', type: 'tipo', from: 'desde', to: 'hasta' };

const DAY = /^\d{4}-\d{2}-\d{2}$/;

export function filtersFromSearch(params: URLSearchParams): AuditFilters {
    const read = (k: keyof AuditFilters) => (params.get(URL_KEYS[k]) ?? '').trim();
    const day = (v: string) => (DAY.test(v) ? v : '');
    return { user: read('user'), type: read('type'), from: day(read('from')), to: day(read('to')) };
}

/** Los filtros sobre los parámetros que ya hay en la URL (sin tocar los demás). */
export function filtersToSearch(filters: AuditFilters, current: URLSearchParams = new URLSearchParams()): URLSearchParams {
    const next = new URLSearchParams(current);
    for (const k of Object.keys(URL_KEYS) as (keyof AuditFilters)[]) {
        if (filters[k] !== '') {
            next.set(URL_KEYS[k], filters[k]);
        } else {
            next.delete(URL_KEYS[k]);
        }
    }
    return next;
}

/** Los parámetros de la API (`user`, `type`, `from`, `to`, `cursor`), sin los vacíos. */
export function auditQuery(filters: AuditFilters, cursor: string | null): string {
    const params = new URLSearchParams();
    for (const k of ['user', 'type', 'from', 'to'] as const) {
        if (filters[k] !== '') {
            params.set(k, filters[k]);
        }
    }
    if (cursor !== null && cursor !== '') {
        params.set('cursor', cursor);
    }
    return params.toString();
}

export function hasFilters(filters: AuditFilters): boolean {
    return filters.user !== '' || filters.type !== '' || filters.from !== '' || filters.to !== '';
}

/** Cuántos filtros hay detrás de «Filtros» en el celular: el tipo va a la vista, así que no cuenta. */
export function hiddenFilters(filters: AuditFilters): number {
    return [filters.user, filters.from, filters.to].filter((v) => v !== '').length;
}

/** «Hasta» antes de «Desde»: el hub lo rechaza, así que no se pide. */
export function datesInvalid(filters: AuditFilters): boolean {
    return filters.from !== '' && filters.to !== '' && filters.to < filters.from;
}

/** Las páginas en una sola lista, sin repetir una entrada si llegó en dos páginas. */
export function flatEntries<T extends { id: number }>(pages: readonly { data: readonly T[] }[] | undefined): T[] {
    const seen = new Set<number>();
    const out: T[] = [];
    for (const page of pages ?? []) {
        for (const entry of page.data) {
            if (!seen.has(entry.id)) {
                seen.add(entry.id);
                out.push(entry);
            }
        }
    }
    return out;
}

export type ActorTone = 'person' | 'brand' | 'warning' | 'outline';

/** Cómo se pinta quién lo hizo: una persona del equipo sin insignia; la IA, el soporte y lo automático con una. */
export function actorTone(kind: string): ActorTone {
    switch (kind) {
        case 'ai':
            return 'brand';
        case 'agency_support':
        case 'platform_support':
        case 'impersonation':
            return 'warning';
        case 'api':
        case 'system':
            return 'outline';
        default:
            return 'person';
    }
}

/** «Moneda: COP → USD» (para el título y el lector de pantalla). */
export function changeText(change: { label: string; before: string; after: string }): string {
    return `${change.label}: ${change.before} → ${change.after}`;
}

/** El día (AAAA-MM-DD en la zona del negocio) para separar el registro por días. */
export function dayOf(iso: string | null, timeZone?: string): string {
    if (!iso) return '';
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? '' : new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(d);
}

/** Las entradas agrupadas por día en la zona del negocio, en el orden en que llegan (0.61.0: la línea de tiempo). */
export function dayGroups<T extends { created_at: string | null }>(rows: readonly T[], timeZone?: string): { day: string; first: string | null; entries: T[] }[] {
    const out: { day: string; first: string | null; entries: T[] }[] = [];
    for (const row of rows) {
        const day = dayOf(row.created_at, timeZone);
        const last = out[out.length - 1];
        if (last !== undefined && last.day === day) {
            last.entries.push(row);
        } else {
            out.push({ day, first: row.created_at, entries: [row] });
        }
    }
    return out;
}
