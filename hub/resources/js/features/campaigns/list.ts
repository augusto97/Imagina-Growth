import { isWaiting } from './labels';
import type { CampaignChannel, CampaignListRow, CampaignStatus, ListAudience, ListDelivery } from './types';

/*
 * La lista de campañas de la 0.61.0 (modulos.md M10): los grupos de estado, las tasas de cada envío y la comparación con
 * el mismo tramo del mes anterior. Los filtros y sus conteos los hace el servidor (0.84.0). Lógica pura con pruebas
 * (list.test.ts).
 */

/** Los grupos de la lista: lo que está saliendo o por salir, los borradores, las enviadas, las canceladas y, aparte, las archivadas (0.84.0). */
export type StatusGroup = 'all' | 'active' | 'draft' | 'sent' | 'cancelled' | 'archived';
export const STATUS_GROUPS: readonly StatusGroup[] = ['all', 'active', 'draft', 'sent', 'cancelled', 'archived'];

const GROUP_OF: Record<CampaignStatus, Exclude<StatusGroup, 'all' | 'archived'>> = {
    sending: 'active',
    scheduled: 'active',
    preparing: 'active',
    awaiting_meta: 'active',
    paused: 'active',
    draft: 'draft',
    sent: 'sent',
    cancelled: 'cancelled',
};

export function statusGroup(status: CampaignStatus): Exclude<StatusGroup, 'all' | 'archived'> {
    return GROUP_OF[status];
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

/**
 * La fecha que importa de cada campaña: cuándo empezó, cuándo sale o, en borrador, cuándo se tocó por última vez. Una que espera el
 * horario legal todavía no envía nada: dice cuándo sale el primero, no «Enviando desde…» (0.84.0, revisión M23).
 */
export function relevantDate(c: Pick<CampaignListRow, 'status' | 'started_at' | 'send_at' | 'finished_at' | 'updated_at' | 'progress'>): { kind: 'sent' | 'sending' | 'scheduled' | 'edited'; at: string } | null {
    if (c.status === 'sent' && (c.finished_at ?? c.started_at)) return { kind: 'sent', at: (c.finished_at ?? c.started_at) as string };
    if (isWaiting(c.status, c.progress) && c.progress?.next_at) return { kind: 'scheduled', at: c.progress.next_at };
    if ((c.status === 'sending' || c.status === 'paused') && c.started_at) return { kind: 'sending', at: c.started_at };
    if (c.send_at && (c.status === 'scheduled' || c.status === 'awaiting_meta' || c.status === 'draft')) return { kind: 'scheduled', at: c.send_at };
    // «Preparando…» dura segundos: «Editada hace un momento» diría otra cosa.
    if (c.status === 'preparing') return c.send_at ? { kind: 'scheduled', at: c.send_at } : null;
    return c.updated_at ? { kind: 'edited', at: c.updated_at } : null;
}
