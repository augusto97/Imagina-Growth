import { itemVisible, navContext } from '@/components/layout/nav';
import type { Workspace } from '@/api/types';
import type { ChatEvent, ChatMessage, ConversationSummary, InboxAccount, QuickReply } from './types';

/* Lógica pura de la bandeja (probada con Vitest). */

/** Tiempo que le queda a la ventana de 24 h, en milisegundos (0 si está cerrada). */
export function windowLeft(expiresAt: string | null, now: Date = new Date()): number {
    if (!expiresAt) return 0;
    return Math.max(0, new Date(expiresAt).getTime() - now.getTime());
}

/**
 * Qué se puede escribir en la conversación según el canal y la ventana (M11):
 * - `free`: texto libre, productos, cupones y sugerencia de la IA.
 * - `human`: Messenger entre 24 h y 7 días: solo una persona escribe (sin la sugerencia de la IA).
 * - `template`: WhatsApp fuera de la ventana: solo plantillas aprobadas.
 * - `none`: Messenger pasados 7 días o Instagram pasadas 24 h: nada hasta que el cliente vuelva a escribir.
 */
export function composerMode(c: Pick<ConversationSummary, 'channel' | 'window_state' | 'window_expires_at'>, now: Date = new Date()): 'free' | 'human' | 'template' | 'none' {
    const state = c.window_state === 'open' && windowLeft(c.window_expires_at, now) <= 0 ? (c.channel === 'messenger' ? 'human_agent' : 'closed') : c.window_state;
    if (state === 'open') return 'free';
    if (state === 'human_agent') return 'human';
    return c.channel === 'whatsapp' ? 'template' : 'none';
}

/** «23 h 05 min», «12 min», «menos de 1 min». */
export function formatLeft(ms: number): { hours: number; minutes: number } {
    const minutes = Math.floor(ms / 60_000);
    return { hours: Math.floor(minutes / 60), minutes: minutes % 60 };
}

/** Segundos a «2 min», «1 h 30 min», «45 s». */
export function formatDuration(seconds: number | null | undefined): string {
    if (seconds === null || seconds === undefined) return '—';
    if (seconds < 60) return `${seconds} s`;
    const minutes = Math.round(seconds / 60);
    if (minutes < 60) return `${minutes} min`;
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    if (h < 48) return m === 0 ? `${h} h` : `${h} h ${m} min`;
    return `${Math.round(h / 24)} d`;
}

/** Si el texto termina en `/atajo`, las respuestas rápidas que coinciden. */
export function quickReplyQuery(text: string): string | null {
    const match = /(^|\s)\/([a-z0-9_-]*)$/.exec(text);
    return match ? (match[2] ?? '') : null;
}

export function matchQuickReplies(replies: QuickReply[], query: string): QuickReply[] {
    const q = query.toLowerCase();
    return replies.filter((r) => r.shortcut.startsWith(q) || r.title.toLowerCase().includes(q)).slice(0, 6);
}

/** Reemplaza el `/atajo` final por el cuerpo de la respuesta rápida. */
export function applyQuickReply(text: string, reply: QuickReply): string {
    return text.replace(/(^|\s)\/[a-z0-9_-]*$/, (_m, space: string) => `${space}${reply.body}`);
}

/** Etiquetas desde un texto separado por comas: sin vacías, sin repetidas, máximo 10. */
export function parseLabels(text: string): string[] {
    const out: string[] = [];
    for (const raw of text.split(',')) {
        const label = raw.trim().slice(0, 32);
        if (label !== '' && !out.includes(label)) out.push(label);
    }
    return out.slice(0, 10);
}

export function newClientId(): string {
    if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID();
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = (Math.random() * 16) | 0;
        return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
    });
}

/*
 * Borradores del editor por conversación, en memoria (no se guardan en el navegador: pueden tener datos personales).
 * En el celular, volver a la lista desmonta el chat: al regresar a la conversación el texto sigue ahí.
 */
const drafts = new Map<string, string>();

export function draftFor(conversationId: string): string {
    return drafts.get(conversationId) ?? '';
}

export function keepDraft(conversationId: string, text: string): void {
    if (text.trim() === '') drafts.delete(conversationId);
    else drafts.set(conversationId, text);
}

/** Clave de base64url a Uint8Array (llave pública VAPID para pushManager.subscribe). */
export function base64UrlToBytes(value: string): Uint8Array {
    const padded = (value + '='.repeat((4 - (value.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
    const raw = atob(padded);
    return Uint8Array.from(raw, (c) => c.charCodeAt(0));
}

/** ¿Vende en línea? (tienda o tienda y servicios): solo entonces el chat ofrece productos, carritos y cupones. */
export function sellsOnline(workspace: Pick<Workspace, 'abilities' | 'modules' | 'capabilities' | 'connections' | 'upgrade_plans' | 'business_type' | 'vertical'>): boolean {
    return itemVisible({ audience: 'store' }, navContext({ ...workspace, abilities: [] }));
}

/** Las cuentas que hay que revisar (desconectadas o con error), para el aviso de arriba de la bandeja. */
export function accountsNeedingAttention(accounts: readonly InboxAccount[] | undefined): InboxAccount[] {
    return (accounts ?? []).filter((a) => a.status === 'disconnected' || a.status === 'error');
}

/** Iniciales para el avatar («Luisa Ortiz» → «LO»; sin nombre, «?»). */
export function initials(name: string | null | undefined): string {
    const words = (name ?? '').trim().split(/\s+/).filter((w) => w !== '');
    if (words.length === 0) return '?';
    const first = words[0]?.[0] ?? '';
    const last = words.length > 1 ? (words[words.length - 1]?.[0] ?? '') : '';
    return (first + last).toUpperCase();
}

/** Día de un mensaje en la zona del negocio (AAAA-MM-DD), para separar el chat por días. */
export function dayKey(iso: string | null, timeZone?: string): string {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    return new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(d);
}

/**
 * Qué hace la IA en este chat, para la barra de arriba del chat (0.8.0):
 * - `handoff`: la IA lo pasó a una persona; `team`: tu equipo lo atiende y la IA está en pausa.
 * - `auto`: la IA responde; `assist`: te sugiere respuestas; `off`: no lo atiende; `agent_off`: el agente está apagado.
 */
export type AiChatState = 'handoff' | 'team' | 'auto' | 'assist' | 'off' | 'agent_off';

export function aiChatState(c: Pick<ConversationSummary, 'ai_mode' | 'ai_hold'>, agentOn: boolean): AiChatState {
    if (c.ai_hold === 'handoff') return 'handoff';
    if (c.ai_hold === 'team') return 'team';
    if (!agentOn) return 'agent_off';
    if (c.ai_mode === 'auto') return 'auto';
    if (c.ai_mode === 'assist') return 'assist';
    return 'off';
}

/** Motivos del traspaso que tienen texto propio (los demás se leen como «necesita a una persona»). */
const HANDOFF_REASONS = [
    'asked_for_person',
    'upset',
    'ready_to_buy',
    'booked',
    'needs_person',
    'sensitive',
    'keyword',
    'manual',
    'unverified_numbers',
    'ai_unavailable',
    'window_closed',
    'rate_limit',
    'qualified_owner',
    'qualified_seller',
    'intent:complaint',
] as const;

/** La clave del motivo de un traspaso (`intent:complaint` → `complaint`; uno desconocido → `other`). */
export function handoffReasonKey(reason: string | null | undefined): string {
    if (!reason) return 'other';
    if (!(HANDOFF_REASONS as readonly string[]).includes(reason)) return 'other';
    return reason.replace('intent:', '');
}

/**
 * Una línea de la historia del chat (0.8.0), como clave de traducción y sus valores: quién tomó el chat, cuándo la IA lo
 * pasó a una persona o se pausó, cuándo se cerró. null: no se muestra.
 */
export function eventLine(e: ChatEvent): { key: string; values: Record<string, string> } | null {
    const who = e.actor.kind === 'phone' ? 'phone' : (e.actor.name ?? '');
    switch (e.kind) {
        case 'handoff':
            return e.actor.kind === 'ai'
                ? { key: 'inbox.timeline.handoffAi', values: { reason: handoffReasonKey(e.data.reason) } }
                : { key: 'inbox.timeline.handoffUser', values: { name: who } };
        case 'ai_mode':
            if (e.data.reason === 'team') return { key: e.actor.kind === 'phone' ? 'inbox.timeline.pausedPhone' : 'inbox.timeline.paused', values: { name: who } };
            if (e.data.reason === 'resumed') return { key: 'inbox.timeline.resumed', values: {} };
            if (e.actor.kind !== 'user') return null;
            return { key: `inbox.timeline.mode_${e.data.mode === 'auto' || e.data.mode === 'assist' ? e.data.mode : 'off'}`, values: { name: who } };
        case 'assigned':
            if (!e.data.user) return null;
            return e.actor.kind === 'user' && e.actor.name === e.data.user
                ? { key: 'inbox.timeline.took', values: { name: e.data.user } }
                : { key: 'inbox.timeline.assigned', values: { name: e.data.user } };
        case 'unassigned':
            return { key: 'inbox.timeline.unassigned', values: {} };
        case 'status':
            if (e.data.to === 'closed') return { key: 'inbox.timeline.closed', values: { name: who } };
            if (e.data.to === 'pending') return { key: 'inbox.timeline.pending', values: { name: who } };
            return null;
        default:
            return null;
    }
}

export type TimelineItem = { type: 'message'; at: string; message: ChatMessage } | { type: 'event'; at: string; event: ChatEvent };

/**
 * Los mensajes y la historia del chat en orden. Con mensajes más viejos sin cargar, los eventos anteriores al primer
 * mensaje cargado no se muestran (quedarían fuera de lugar).
 */
export function timeline(messages: readonly ChatMessage[], events: readonly ChatEvent[] | undefined, hasMore = false): TimelineItem[] {
    const first = messages[0]?.at ?? null;
    const items: TimelineItem[] = messages.map((m) => ({ type: 'message', at: m.at ?? '', message: m }));
    for (const e of events ?? []) {
        if (hasMore && first !== null && e.at < first) continue;
        if (eventLine(e) === null) continue;
        items.push({ type: 'event', at: e.at, event: e });
    }
    return items
        .map((item, index) => ({ item, index, time: item.at ? new Date(item.at).getTime() : 0 }))
        .sort((a, b) => a.time - b.time || a.index - b.index)
        .map((x) => x.item);
}

/** Minutos que lleva el cliente esperando a una persona (null si no espera o si la IA lo está atendiendo). */
export function waitingMinutes(c: Pick<ConversationSummary, 'awaiting_since' | 'status' | 'ai_mode' | 'ai_hold'>, now: Date = new Date()): number | null {
    if (!c.awaiting_since || c.status === 'closed') return null;
    // La IA responde sola (y nadie la pausó): el cliente no espera a una persona. Con «te sugiere», sí espera.
    if (c.ai_mode === 'auto' && (c.ai_hold === null || c.ai_hold === undefined)) return null;
    return Math.max(0, Math.floor((now.getTime() - new Date(c.awaiting_since).getTime()) / 60_000));
}
