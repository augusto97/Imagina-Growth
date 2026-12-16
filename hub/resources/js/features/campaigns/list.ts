import type { CampaignChannel, CampaignListRow, CampaignStatus, ListAudience, ListDelivery } from './types';

/*
 * La lista de campañas de la 0.61.0 (modulos.md M10): filtros por estado y canal con sus conteos, las tasas de cada
 * envío y la comparación con el mismo tramo del mes anterior. Lógica pura con pruebas (list.test.ts).
 */

/** Los grupos de estado de la lista: lo que está saliendo o por salir, los borradores, las enviadas y las canceladas. */
export type StatusGroup = 'all' | 'active' | 'draft' | 'sent' | 'cancelled';
export const STATUS_GROUPS: readonly StatusGroup[] = ['all', 'active', 'draft', 'sent', 'cancelled'];

const GROUP_OF: Record<CampaignStatus, Exclude<StatusGroup, 'all'>> = {
    sending: 'active',
    scheduled: 'active',
    awaiting_meta: 'active',
    paused: 'active',
    draft: 'draft',
    sent: 'sent',
    cancelled: 'cancelled',
};

export function statusGroup(status: CampaignStatus): Exclude<StatusGroup, 'all'> {
    return GROUP_OF[status];
}

export interface ListFilters {
    group: StatusGroup;
    channel: CampaignChannel | 'all';
    q: string;
}

function normalize(text: string): string {
    return text
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLocaleLowerCase('es');
}

/** Las filas que pasan los filtros (el texto busca en el nombre, el mensaje y los segmentos, sin tildes). */
export function filterCampaigns<T extends Pick<CampaignListRow, 'name' | 'status' | 'channel' | 'message' | 'audience'>>(rows: readonly T[], f: ListFilters): T[] {
    const q = normalize(f.q.trim());
    return rows.filter((r) => {
        if (f.group !== 'all' && statusGroup(r.status) !== f.group) return false;
        if (f.channel !== 'all' && r.channel !== f.channel) return false;
        if (q === '') return true;
        const haystack = [r.name, r.message?.name ?? '', r.message?.subject ?? '', ...(r.audience?.segments ?? [])].join(' ');
        return normalize(haystack).includes(q);
    });
}

/** Cuántas hay en cada grupo de estado (para los chips), con el canal ya filtrado. */
export function groupCounts(rows: readonly Pick<CampaignListRow, 'status' | 'channel'>[], channel: CampaignChannel | 'all' = 'all'): Record<StatusGroup, number> {
    const out: Record<StatusGroup, number> = { all: 0, active: 0, draft: 0, sent: 0, cancelled: 0 };
    for (const r of rows) {
        if (channel !== 'all' && r.channel !== channel) continue;
        out.all += 1;
        out[statusGroup(r.status)] += 1;
    }
    return out;
}

/** Los canales que aparecen en la lista, en el orden de siempre (el filtro de canal solo sale con más de uno). */
export function channelsIn(rows: readonly Pick<CampaignListRow, 'channel'>[]): CampaignChannel[] {
    return (['whatsapp', 'email', 'sms'] as const).filter((c) => rows.some((r) => r.channel === c));
}

export interface Rates {
    /** Correo: aperturas reales; WhatsApp: leídos; SMS: no hay. Fracción de los entregados (o de los enviados). */
    engaged: number | null;
    engagedKind: 'opened' | 'read' | null;
    clicked: number | null;
    delivered: number | null;
}

/**
 * Las tasas de un envío. La base es lo entregado (lo que el cliente pudo ver); si el canal no informa entregas, lo
 * enviado. Sin envíos no hay tasas (null: se muestra «—», nunca un 0 % que no dice nada).
 */
export function deliveryRates(d: ListDelivery | null | undefined, channel: CampaignChannel): Rates {
    if (!d || d.sent <= 0) return { engaged: null, engagedKind: null, clicked: null, delivered: null };
    const base = d.delivered > 0 ? d.delivered : d.sent;
    const engagedKind = channel === 'email' ? 'opened' : channel === 'whatsapp' ? 'read' : null;
    const engagedCount = engagedKind === 'opened' ? d.opened : engagedKind === 'read' ? d.read : 0;
    return {
        engaged: engagedKind === null ? null : Math.min(1, engagedCount / base),
        engagedKind,
        clicked: Math.min(1, d.clicked / base),
        delivered: Math.min(1, d.delivered / d.sent),
    };
}

/** La variación entre dos cifras como fracción (0,12 = +12 %); null si no hay con qué comparar. */
export function relativeChange(current: number, previous: number | null | undefined): number | null {
    if (previous === null || previous === undefined || !Number.isFinite(previous) || !Number.isFinite(current)) return null;
    if (previous === 0) return current === 0 ? 0 : null;
    return (current - previous) / previous;
}

/** «Clientes VIP, Suscritos y 1 más» o «Todos los contactos»: a quién va, en palabras (los textos los pone quien llama). */
export function audienceParts(a: ListAudience | null | undefined): { kind: 'all' | 'segments' | 'none'; names: string[]; more: number; excluded: number } {
    if (!a) return { kind: 'none', names: [], more: 0, excluded: 0 };
    if (a.all) return { kind: 'all', names: [], more: 0, excluded: a.excluded };
    if (a.segments.length === 0) return { kind: 'none', names: [], more: 0, excluded: a.excluded };
    return { kind: 'segments', names: a.segments, more: a.more, excluded: a.excluded };
}

/** La fecha que importa de cada campaña: cuándo empezó, cuándo sale o, en borrador, cuándo se tocó por última vez. */
export function relevantDate(c: Pick<CampaignListRow, 'status' | 'started_at' | 'send_at' | 'finished_at' | 'updated_at'>): { kind: 'sent' | 'sending' | 'scheduled' | 'edited'; at: string } | null {
    if (c.status === 'sent' && (c.finished_at ?? c.started_at)) return { kind: 'sent', at: (c.finished_at ?? c.started_at) as string };
    if ((c.status === 'sending' || c.status === 'paused') && c.started_at) return { kind: 'sending', at: c.started_at };
    if (c.send_at && (c.status === 'scheduled' || c.status === 'awaiting_meta' || c.status === 'draft')) return { kind: 'scheduled', at: c.send_at };
    return c.updated_at ? { kind: 'edited', at: c.updated_at } : null;
}
