import { dateTimeFormat } from '@/lib/intlCache';
import { BOOKING_KINDS, TODAY_KINDS, type ReachMode, type TodayItem, type TodayKind, type TodayLastMessage } from './types';

/* Lógica pura de «Hoy» (probada en today.test.ts). */

/** Cuántos ítems se piden sugeridos al abrir la pantalla; el resto, con el botón. */
export const AUTO_SUGGEST = 8;

/** Ítems que se ven por grupo antes de «Ver más» (con un motivo elegido, el doble). */
export const GROUP_PAGE = 5;

/** Hasta cuántos de un solo motivo se piden de una vez (`TodayList::MAX`). */
export const MOST = 200;

/** Un motivo en pantalla: lo que se ve, cuántos hay de verdad y cuántos se pueden abrir todavía. */
export interface TodayGroup {
    kind: TodayKind;
    rows: TodayItem[];
    total: number;
    limit: number;
    /** Se pidieron más de los que han llegado. */
    loading: boolean;
}

/** Los motivos que muestran más de lo que trajo la lista del día (los primeros de cada uno): se piden aparte (0.84.0). */
export function missingKinds(items: readonly TodayItem[], counts: Partial<Record<TodayKind, number>>, limits: Record<TodayKind, number>): { kind: TodayKind; limit: number }[] {
    return TODAY_KINDS.flatMap((kind) => {
        const here = items.filter((i) => i.kind === kind).length;
        const limit = Math.min(limits[kind], MOST);
        return limit > here && (counts[kind] ?? 0) > here ? [{ kind, limit }] : [];
    });
}

/** Agrupa en el orden de urgencia (respuestas, calientes, tareas, próximos pasos, quietos), con lo pedido aparte. */
export function groupByKind(
    items: readonly TodayItem[],
    more: Partial<Record<TodayKind, readonly TodayItem[]>>,
    counts: Partial<Record<TodayKind, number>>,
    limits: Record<TodayKind, number>,
): TodayGroup[] {
    return TODAY_KINDS.flatMap((kind) => {
        const total = counts[kind] ?? 0;
        const limit = Math.min(limits[kind], MOST);
        const rows = (more[kind] ?? items.filter((i) => i.kind === kind)).slice(0, limit);
        return total > 0 ? [{ kind, rows, total, limit, loading: rows.length < Math.min(limit, total) }] : [];
    });
}

/** ¿Se puede enviar? Sin texto o sin canal, no. */
export function canSend(text: string, mode: ReachMode | undefined): boolean {
    return text.trim().length > 0 && text.length <= 1000 && mode !== undefined && mode !== 'none';
}

/** Total de ítems, para el título. */
export function totalItems(counts: Partial<Record<TodayKind, number>> | undefined): number {
    return counts ? TODAY_KINDS.reduce((sum, k) => sum + (counts[k] ?? 0), 0) : 0;
}

/** La clave del nombre de cada grupo: los de la agenda (0.27.0) tienen sus textos en `today.chat.kinds`. */
export function kindLabelKey(kind: TodayKind): string {
    return BOOKING_KINDS.includes(kind) ? `today.chat.kinds.${kind}` : `today.kinds.${kind}`;
}

/** «Abrir chat» (contrato con la bandeja: abre la conversación de la persona o la crea). */
export function chatLink(ws: string, contactId: string): string {
    return `/w/${ws}/bandeja?contacto=${encodeURIComponent(contactId)}`;
}

/** «Llamar»: solo con un teléfono que se pueda marcar (dígitos y un «+» al inicio). */
export function telLink(phone: string | null | undefined): string | null {
    const clean = (phone ?? '').replace(/[^\d+]/g, '');
    return /^\+?\d{7,15}$/.test(clean) ? `tel:${clean}` : null;
}

/** Qué decir del último mensaje: su texto, o qué mandó si fue un archivo (la clave de `today.chat.media`). */
export function lastMessageLine(message: TodayLastMessage | null | undefined): { text: string } | { media: string } | null {
    if (!message) return null;
    if (message.text) return { text: message.text };
    const known = ['image', 'audio', 'voice', 'video', 'document', 'sticker', 'location', 'contacts'];
    return { media: known.includes(message.type) ? (message.type === 'voice' ? 'audio' : message.type) : 'file' };
}

/** La hora de una cita en la zona del negocio («3:00 p. m.»). */
export function timeOf(iso: string, locale: string, timeZone?: string): string {
    const date = new Date(iso);
    return Number.isNaN(date.getTime()) ? '—' : dateTimeFormat(locale, { hour: 'numeric', minute: '2-digit', timeZone }).format(date);
}

/** Filas por grupo en la lista compacta del plan del día (escritorio ancho, 0.61.0) antes de «Ver más». */
export const PLAN_PAGE = 8;

/** El ítem abierto en el panel del plan del día: el elegido si sigue en la lista; si no, el primero (o ninguno). */
export function pickKey(items: readonly { key: string }[], selected: string | null): string | null {
    if (selected !== null && items.some((i) => i.key === selected)) {
        return selected;
    }
    return items[0]?.key ?? null;
}

/**
 * Al resolver un ítem (enviado, hecho o pospuesto) el panel pasa solo al siguiente: el de abajo o, si era el último, el
 * de arriba. null si no queda ninguno.
 */
export function nextKey(items: readonly { key: string }[], current: string): string | null {
    const index = items.findIndex((i) => i.key === current);
    if (index === -1) {
        return items[0]?.key ?? null;
    }
    return items[index + 1]?.key ?? items[index - 1]?.key ?? null;
}

/** El anterior y el siguiente de la lista (para moverse con los botones o con las flechas). */
export function neighbors(items: readonly { key: string }[], current: string | null): { prev: string | null; next: string | null } {
    const index = current === null ? -1 : items.findIndex((i) => i.key === current);
    return { prev: index > 0 ? (items[index - 1]?.key ?? null) : null, next: index >= 0 ? (items[index + 1]?.key ?? null) : null };
}

/** En qué lugar va el abierto entre todos los pendientes (0.84.0): cuenta también lo que está plegado en los motivos de arriba. */
export function placeOf(groups: readonly TodayGroup[], key: string | null): number {
    let before = 0;
    for (const group of groups) {
        const index = group.rows.findIndex((row) => row.key === key);
        if (index >= 0) return before + index + 1;
        before += group.total;
    }
    return 0;
}

/** «3 de diciembre», con el año solo si no es este, en la zona del negocio. */
export function whenShort(iso: string | null, locale: string, timeZone: string | undefined, now: Date): string {
    if (iso === null) return '';
    const date = new Date(iso);
    const year = (d: Date) => new Intl.DateTimeFormat('en', { year: 'numeric', timeZone }).format(d);
    return new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'long', year: year(date) === year(now) ? undefined : 'numeric', timeZone }).format(date);
}

/** ¿Es del mismo día del negocio que ahora? */
export function isToday(iso: string | null, timeZone: string | undefined, now: Date): boolean {
    if (iso === null) return false;
    const day = (d: Date) => new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', timeZone }).format(d);
    return day(new Date(iso)) === day(now);
}
