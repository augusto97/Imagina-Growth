import type { ConsentChannel, ContactFilters, ContactReach, ContactSort } from './api';

/* Filtros de la lista de contactos guardados en la URL (se pueden compartir y sobreviven al volver del perfil). */

export const DEFAULT_FILTERS: ContactFilters = {
    q: '',
    stage: '',
    city: '',
    rfm_segment: '',
    reach: '',
    consent: '',
    buyers: '',
    tag: '',
    segment: '',
    temperature: '',
    relationship: '',
    field: '',
    field_value: '',
    wrote_days: '',
    sort: 'last_seen',
    page: 1,
};

const SORTS: ContactSort[] = ['last_seen', 'last_order', 'revenue', 'orders', 'created', 'lead_score'];
const TEMPERATURES = ['hot', 'warm', 'cold'] as const;
const CHANNELS: ConsentChannel[] = ['email', 'whatsapp', 'sms'];
export const REACHES: ContactReach[] = ['whatsapp', 'email'];
/** «Escribió en los últimos…» (K13): las opciones del filtro, en días (el hub acepta de 1 a 365). */
export const WROTE_DAYS = ['1', '7', '30', '90'] as const;
const FIELD_KEY = /^[a-z][a-z0-9_]{0,39}$/;
const RELATIONSHIP_KEY = /^(customer|personal|team|supplier|c_[a-z0-9]{10})$/;

export function readFilters(params: URLSearchParams): ContactFilters {
    const text = (key: string, max: number) => (params.get(key) ?? '').slice(0, max);
    const sort = params.get('sort') as ContactSort | null;
    const consent = params.get('consent') as ConsentChannel | null;
    const reach = params.get('reach') as ContactReach | null;
    const buyers = params.get('buyers');
    const temperature = params.get('temperature');
    const page = Number.parseInt(params.get('page') ?? '1', 10);
    const relationship = params.get('relationship') ?? '';
    const field = params.get('field') ?? '';
    const wrote = Number.parseInt(params.get('wrote_days') ?? '', 10);
    return {
        q: text('q', 120),
        stage: text('stage', 16),
        city: text('city', 120),
        rfm_segment: text('rfm_segment', 32),
        reach: reach !== null && REACHES.includes(reach) ? reach : '',
        consent: consent !== null && CHANNELS.includes(consent) ? consent : '',
        buyers: buyers === '1' || buyers === '0' ? buyers : '',
        tag: text('tag', 40),
        segment: text('segment', 40),
        temperature: TEMPERATURES.find((x) => x === temperature) ?? '',
        relationship: RELATIONSHIP_KEY.test(relationship) ? relationship : '',
        field: FIELD_KEY.test(field) ? field : '',
        field_value: FIELD_KEY.test(field) ? text('field_value', 200) : '',
        wrote_days: Number.isInteger(wrote) && wrote >= 1 && wrote <= 365 ? String(wrote) : '',
        sort: sort !== null && SORTS.includes(sort) ? sort : 'last_seen',
        page: Number.isFinite(page) && page > 0 ? page : 1,
    };
}

/** Solo escribe lo que difiere del valor por defecto, para URLs cortas. */
export function writeFilters(filters: ContactFilters): URLSearchParams {
    const params = new URLSearchParams();
    for (const [key, value] of Object.entries(filters) as [keyof ContactFilters, string | number][]) {
        if (value !== DEFAULT_FILTERS[key] && value !== '') {
            params.set(key, String(value));
        }
    }
    return params;
}

/** Filtros que se eligen en «Filtros» (no la búsqueda). */
export const PANEL_FILTERS = ['segment', 'wrote_days', 'relationship', 'field', 'city', 'reach', 'consent', 'stage', 'rfm_segment', 'buyers', 'temperature', 'tag'] as const;
export type PanelFilter = (typeof PANEL_FILTERS)[number];

/** Lo que se quita junto con un filtro: el valor del campo va con el campo. */
export function clearFilter(key: PanelFilter): Partial<ContactFilters> {
    return key === 'field' ? { field: '', field_value: '' } : { [key]: '' };
}

/**
 * ¿Se pueden guardar los filtros como grupo (K13)? Hace falta al menos un filtro del panel: la búsqueda por nombre,
 * correo o teléfono no se guarda en un grupo (`search` dice si se va a quedar por fuera).
 */
export function groupFromFilters(filters: ContactFilters): { ok: boolean; search: boolean } {
    return { ok: activeFilterCount(filters) > 0, search: filters.q.trim() !== '' };
}

/** ¿Hay algún filtro activo (aparte del orden y la página)? */
export function hasActiveFilters(filters: ContactFilters): boolean {
    return (['q', ...PANEL_FILTERS] as const).some((k) => filters[k] !== '');
}

/** Cuántos filtros del panel están activos (el número del botón «Filtros»). */
export function activeFilterCount(filters: ContactFilters): number {
    return PANEL_FILTERS.filter((k) => filters[k] !== '').length;
}

/** Los filtros rápidos de la lista, un chip cada uno, según el tipo de negocio. */
export type QuickFilter = 'all' | 'buyers' | 'nonBuyers' | 'whatsapp' | 'atRisk' | 'hot' | 'warm' | 'email';

/**
 * «Con WhatsApp» y «Con correo» son quienes tienen ese canal (E17): un teléfono o una identidad de WhatsApp, o un correo.
 * Quién aceptó promociones es otro filtro del panel («Aceptó promociones por», `consent`).
 */
const QUICK: Record<Exclude<QuickFilter, 'all'>, Partial<ContactFilters>> = {
    buyers: { buyers: '1' },
    nonBuyers: { buyers: '0' },
    whatsapp: { reach: 'whatsapp' },
    email: { reach: 'email' },
    atRisk: { rfm_segment: 'at_risk' },
    hot: { temperature: 'hot' },
    warm: { temperature: 'warm' },
};

export function quickFilters(store: boolean, services: boolean): QuickFilter[] {
    if (services && !store) {
        return ['all', 'hot', 'warm', 'whatsapp', 'email'];
    }
    return ['all', 'buyers', 'nonBuyers', 'whatsapp', 'atRisk', ...(services ? (['hot'] as const) : [])];
}

/** ¿Está prendido el filtro rápido? «Todos» cuando no hay ningún filtro del panel. */
export function quickActive(filters: ContactFilters, quick: QuickFilter): boolean {
    if (quick === 'all') {
        return activeFilterCount(filters) === 0;
    }
    return Object.entries(QUICK[quick]).every(([k, v]) => filters[k as keyof ContactFilters] === v);
}

/** Aplica (o quita, si ya estaba) un filtro rápido; «Todos» limpia los filtros del panel y deja la búsqueda. */
export function toggleQuick(filters: ContactFilters, quick: QuickFilter): ContactFilters {
    if (quick === 'all') {
        return { ...DEFAULT_FILTERS, q: filters.q, sort: filters.sort };
    }
    const patch = QUICK[quick];
    if (quickActive(filters, quick)) {
        const cleared = Object.fromEntries(Object.keys(patch).map((k) => [k, ''])) as Partial<ContactFilters>;
        return { ...filters, ...cleared, page: 1 };
    }
    return { ...filters, ...patch, page: 1 };
}
