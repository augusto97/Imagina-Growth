import { BOOKING_KINDS, TODAY_KINDS, type ReachMode, type TodayItem, type TodayKind, type TodayLastMessage } from './types';

/* Lógica pura de «Hoy» (probada en today.test.ts). */

/** Cuántos ítems se piden sugeridos al abrir la pantalla; el resto, con el botón. */
export const AUTO_SUGGEST = 8;

/** Ítems que se ven por grupo antes de «Ver más» (con un motivo elegido, el doble). */
export const GROUP_PAGE = 5;

/** Agrupa en el orden de urgencia (respuestas, calientes, tareas, próximos pasos, quietos). */
export function groupByKind(items: TodayItem[]): { kind: TodayKind; items: TodayItem[] }[] {
    return TODAY_KINDS.map((kind) => ({ kind, items: items.filter((i) => i.kind === kind) })).filter((g) => g.items.length > 0);
}

/** ¿Se puede enviar? Sin texto o sin canal, no. */
export function canSend(text: string, mode: ReachMode | undefined): boolean {
    return text.trim().length > 0 && text.length <= 1000 && mode !== undefined && mode !== 'none';
}

/** Horas enteras desde una fecha (para «te escribió hace 4 h»). */
export function hoursSince(iso: string | null, now: Date = new Date()): number | null {
    if (!iso) return null;
    const then = Date.parse(iso);
    if (Number.isNaN(then)) return null;
    return Math.max(0, Math.floor((now.getTime() - then) / 3_600_000));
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
    return Number.isNaN(date.getTime()) ? '—' : new Intl.DateTimeFormat(locale, { hour: 'numeric', minute: '2-digit', timeZone }).format(date);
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
export function neighbors(items: readonly { key: string }[], current: string | null): { prev: string | null; next: string | null; position: number } {
    const index = current === null ? -1 : items.findIndex((i) => i.key === current);
    return { prev: index > 0 ? (items[index - 1]?.key ?? null) : null, next: index >= 0 ? (items[index + 1]?.key ?? null) : null, position: index + 1 };
}
