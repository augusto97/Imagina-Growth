/*
 * Formularios de WhatsApp en el chat (0.52.0, modulos.md M11): agendar, cotizar y calificar sin salir de WhatsApp. Tipos,
 * consultas y la lógica pura (qué se puede mandar, el envío y la línea de la historia). El hub publica el formulario en
 * Meta y lo manda (`SendChatForm`); la respuesta vuelve al chat como un resumen. Pruebas en `chatForms.test.tsx`.
 */
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { inboxKeys } from './api';
import type { ChatEvent } from './types';

export type ChatFormKind = 'booking' | 'quote' | 'qualify';

export const FORM_KINDS: readonly ChatFormKind[] = ['booking', 'quote', 'qualify'];

export interface ChatFormSource {
    id: string;
    name: string;
}

/** Por tipo: de qué se puede mandar o por qué no (`plan`: el plan no lo incluye; `empty`: no hay nada activo). */
export interface ChatFormKindOption {
    kind: ChatFormKind;
    reason: 'plan' | 'empty' | null;
    sources: ChatFormSource[];
}

/** `blocked`: `channel` (el número no manda formularios) o `window` (pasaron 24 h desde el último mensaje del cliente). */
export interface ChatFormOptions {
    blocked: 'channel' | 'window' | null;
    kinds: ChatFormKindOption[];
}

export interface ChatFormSent {
    status: 'queued' | 'duplicate' | 'deferred' | 'denied';
    send_id: string;
    message_id: string | null;
    until: string | null;
    reason: string | null;
}

export interface ChatFormBody {
    kind: ChatFormKind;
    source_id: string;
    client_id: string;
}

const formsKey = (ws: string, id: string) => ['ws', ws, 'inbox', 'conversation', id, 'forms'] as const;

export function useChatForms(ws: string, id: string, enabled: boolean) {
    return useQuery({
        queryKey: formsKey(ws, id),
        queryFn: ({ signal }) => api.get<{ data: ChatFormOptions }>(`${wsPath(ws)}/inbox/conversations/${id}/forms`, signal).then((r) => r.data),
        enabled,
        staleTime: 30_000,
    });
}

export function useSendChatForm(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: ChatFormBody) => api.post<{ data: ChatFormSent }>(`${wsPath(ws)}/inbox/conversations/${id}/forms`, body).then((r) => r.data),
        onSettled: () => void qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, id) }),
    });
}

/** Un tipo se puede mandar si el plan lo incluye y hay de qué. */
export function usable(option: ChatFormKindOption | undefined): boolean {
    return option !== undefined && option.reason === null && option.sources.length > 0;
}

/** El tipo con el que abre el diálogo: el primero que se puede mandar (o agendar si ninguno). */
export function firstUsable(options: ChatFormOptions | undefined): ChatFormKind {
    return options?.kinds.find((k) => usable(k))?.kind ?? 'booking';
}

/** Lo que se manda, o null si falta elegir. El `client_id` hace que tocar dos veces no mande dos formularios. */
export function chatFormBody(kind: ChatFormKind, sourceId: string, clientId: string): ChatFormBody | null {
    const source = sourceId.trim();
    return source === '' ? null : { kind, source_id: source, client_id: clientId };
}

/** La línea de la historia: quién mandó qué formulario o en qué quedó la respuesta. */
export function chatFormLine(e: Pick<ChatEvent, 'data' | 'actor'>): { key: string; values: Record<string, string> } | null {
    const kind = e.data.kind;
    if (kind !== 'booking' && kind !== 'quote' && kind !== 'qualify') return null;
    const values = { name: e.actor.name ?? '', form: e.data.name ?? '' };
    if (e.data.status === 'sent') return { key: `inbox.timeline.chatForm.sent.${kind}`, values };
    if (e.data.status === 'deferred') return { key: 'inbox.timeline.chatForm.deferred', values };
    if (e.data.status !== 'answered') return null;
    const known = ['booking', 'no_slot', 'quoted', 'qualified', 'invalid', 'no_lead'];
    return { key: `inbox.timeline.chatForm.answered.${known.includes(e.data.outcome ?? '') ? e.data.outcome : 'other'}`, values };
}
