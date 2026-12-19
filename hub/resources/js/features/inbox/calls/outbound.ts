import type { FxMeta } from '@/components/ui/fx-note';
import type { DialTarget } from './calls';

/*
 * «Llamar» y «¿Te podemos llamar?» desde el chat (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): el tipo de
 * `GET inbox/conversations/{id}/calling` (`OutboundCallController::show`) y la lógica pura del diálogo, sin React ni la
 * API (pruebas en `outbound.test.ts`). Llama una persona, con el permiso del cliente; la IA nunca llama ni lo pide.
 */

export type PermissionStatus = 'none' | 'temporary' | 'permanent' | 'expired' | 'denied';

export interface CallPermissionState {
    status: PermissionStatus;
    /** `callback` (llamó hace poco), `request` (aceptó cuando se le pidió) o `profile` (lo dio desde su WhatsApp). */
    source: string | null;
    expires_at: string | null;
    /** Llamadas seguidas sin contestar: a las 4, Meta quita el permiso. */
    unanswered_streak: number;
    ended_reason: string | null;
}

export interface CallCostQuote {
    /** El estimado por minuto, en la moneda del negocio (o en dólares si no hay tasa). */
    per_minute: number;
    currency: string;
    usd_per_minute: number;
    country: string | null;
    /** La tabla de tarifas está confirmada con la fuente (si no, **[verificar]**). */
    verified: boolean;
    source: string;
    /** La tasa y la fuente si el precio se pasó de dólares a la moneda del negocio (revisión 2026-12). */
    fx?: FxMeta | null;
}

export interface CallPermissionRequestState {
    can: boolean;
    /** Dentro de la ventana de 24 h, el mensaje interactivo; fuera, una plantilla con el botón de permiso. */
    via: 'interactive' | 'template';
    reason: 'no_phone' | 'has_permission' | 'request_limit' | 'needs_template' | null;
    message: string | null;
    until: string | null;
    templates: { id: string; name: string; category: string }[];
    default_text: string;
    text_max: number;
}

export interface CallingState {
    /** El número del chat tiene las llamadas activadas (si no, lo demás no viene). */
    offered: boolean;
    can_call?: boolean;
    reason?: string | null;
    /** Por qué no se puede llamar, ya en palabras del hub. */
    message?: string | null;
    permission?: CallPermissionState;
    purpose?: 'service' | 'sales';
    policy?: { allowed: boolean; reason: string | null; label: string | null; until: string | null } | null;
    cost?: CallCostQuote | null;
    daily?: { used: number; max: number };
    live?: { id: string; status: string; direction: 'in' | 'out'; mine: boolean } | null;
    request?: CallPermissionRequestState;
}

/** Lo que responde `POST …/calls` (`PlaceCall`). */
export interface PlacedCall {
    id: string;
    status: string;
    direction: 'out';
    purpose: 'service' | 'sales';
    conversation_id: string;
    started_at: string;
    timeout_seconds: number;
}

/** La línea del permiso en el diálogo, con su texto en `inbox.dial.permission.*`. */
export function permissionLine(p: CallPermissionState | undefined): { key: string; values: Record<string, string> } {
    if (p === undefined) return { key: 'inbox.dial.permission.none', values: {} };
    switch (p.status) {
        case 'temporary':
            return p.expires_at
                ? { key: p.source === 'callback' ? 'inbox.dial.permission.callback' : 'inbox.dial.permission.temporary', values: { when: p.expires_at } }
                : { key: 'inbox.dial.permission.temporaryNoDate', values: {} };
        case 'permanent':
            return { key: 'inbox.dial.permission.permanent', values: {} };
        case 'expired':
            return { key: 'inbox.dial.permission.expired', values: {} };
        case 'denied':
            return { key: 'inbox.dial.permission.denied', values: {} };
        default:
            return p.ended_reason === 'unanswered' ? { key: 'inbox.dial.permission.unanswered', values: {} } : { key: 'inbox.dial.permission.none', values: {} };
    }
}

/** A cuántas llamadas sin contestar Meta quita el permiso (`igr-messaging.meta.calls.permission.unanswered_revoke`). */
export const UNANSWERED_REVOKE = 4;

/** Aviso cuando ya van 2 o más sin contestar: «Si no contesta 2 más, Meta quita el permiso». */
export function streakLeft(p: CallPermissionState | undefined): number | null {
    if (p === undefined || (p.status !== 'temporary' && p.status !== 'permanent')) return null;
    const left = UNANSWERED_REVOKE - p.unanswered_streak;
    return p.unanswered_streak >= 2 && left > 0 ? left : null;
}

/** ¿Se muestra «Llamar ahora»? Solo si el hub lo deja y esta pestaña no está en otra llamada. */
export function canDial(state: CallingState | undefined, talking: boolean): boolean {
    return state !== undefined && state.offered && state.can_call === true && !talking;
}

/** Por qué no se puede llamar ahora: el texto del hub y, si es por horario, desde cuándo. */
export function dialBlock(state: CallingState | undefined, talking: boolean): { message: string | null; until: string | null; talking: boolean } | null {
    if (state === undefined || !state.offered) return null;
    if (state.can_call === true) return talking ? { message: null, until: null, talking: true } : null;
    return { message: state.message ?? null, until: state.reason === 'later' ? (state.policy?.until ?? null) : null, talking: false };
}

/** ¿Se ofrece «¿Te podemos llamar?»? No si ya tiene el permiso (ni si no tiene número). */
export function showsRequest(state: CallingState | undefined): boolean {
    const r = state?.request;
    return state?.offered === true && r !== undefined && r.reason !== 'has_permission' && r.reason !== 'no_phone';
}

export interface RequestDraft {
    text: string;
    templateId: string;
}

/** Lo que se manda a `POST …/call-permission`: el texto (mensaje interactivo) o la plantilla. */
export function requestBody(r: CallPermissionRequestState, draft: RequestDraft): { text?: string; template_id?: string } {
    if (r.via === 'template') return draft.templateId !== '' ? { template_id: draft.templateId } : {};
    const text = draft.text.trim();
    return text !== '' && text !== r.default_text ? { text } : {};
}

/** Por qué no se puede mandar todavía el pedido (null si se puede). */
export function requestProblem(r: CallPermissionRequestState, draft: RequestDraft): 'too_long' | 'pick_template' | null {
    if (r.via === 'template') return draft.templateId === '' ? 'pick_template' : null;
    return draft.text.trim().length > r.text_max ? 'too_long' : null;
}

/** La primera plantilla con el botón de permiso, para que el pedido salga con un toque. */
export function firstTemplate(r: CallPermissionRequestState | undefined): string {
    return r?.templates[0]?.id ?? '';
}

/** El objetivo del marcador a partir del chat abierto. */
export function dialTarget(conversationId: string, name: string | null | undefined, fallback: string): DialTarget {
    return { conversationId, name: name && name.trim() !== '' ? name : fallback };
}
