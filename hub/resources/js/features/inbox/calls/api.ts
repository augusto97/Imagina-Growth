import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { pollInterval } from '@/lib/realtime';
import type { InboxCall } from './calls';
import type { CallingState, PlacedCall } from './outbound';

/* Llamadas de WhatsApp en la bandeja (0.35.0): rutas en hub/routes/api/calls.php. */

export const callKeys = {
    list: (ws: string) => ['ws', ws, 'inbox-calls'] as const,
    stats: (ws: string, days: number) => ['ws', ws, 'inbox-calls', 'stats', days] as const,
    calling: (ws: string, conversation: string) => ['ws', ws, 'inbox-calls', 'calling', conversation] as const,
};

/**
 * Lo que me suena y lo que estoy atendiendo. Con tiempo real se vuelve a pedir con cada señal (`call.*`); sin él, cada
 * 4 s, porque una llamada suena solo unos 45 s.
 */
export function useCalls(ws: string, enabled: boolean) {
    return useQuery({
        queryKey: callKeys.list(ws),
        queryFn: ({ signal }) => api.get<{ data: InboxCall[] }>(`${wsPath(ws)}/inbox/calls`, signal),
        enabled,
        // Función: se lee en cada vuelta, así al conectar (o caer) Reverb cambia el ritmo sin volver a montar.
        refetchInterval: () => pollInterval(4_000, 30_000),
        refetchIntervalInBackground: true,
        retry: false,
    });
}

/** El detalle con la oferta SDP de Meta (solo mientras suena y si la puedo contestar). */
export function fetchCall(ws: string, id: string): Promise<{ data: InboxCall }> {
    return api.get<{ data: InboxCall }>(`${wsPath(ws)}/inbox/calls/${encodeURIComponent(id)}`);
}

export function answerCall(ws: string, id: string, sdp: string): Promise<{ data: InboxCall }> {
    return api.post<{ data: InboxCall }>(`${wsPath(ws)}/inbox/calls/${encodeURIComponent(id)}/answer`, { sdp });
}

export function rejectCall(ws: string, id: string): Promise<{ data: InboxCall }> {
    return api.post<{ data: InboxCall }>(`${wsPath(ws)}/inbox/calls/${encodeURIComponent(id)}/reject`, {});
}

export function hangupCall(ws: string, id: string): Promise<{ data: InboxCall }> {
    return api.post<{ data: InboxCall }>(`${wsPath(ws)}/inbox/calls/${encodeURIComponent(id)}/hangup`, {});
}

/* 0.36.0: llamar desde el chat y «¿Te podemos llamar?» (`OutboundCallController`). */

function chatPath(ws: string, conversation: string): string {
    return `${wsPath(ws)}/inbox/conversations/${encodeURIComponent(conversation)}`;
}

/** Si se puede llamar desde ese chat: permiso, horario, costo estimado, tope diario y cómo pedir el permiso. */
export function useCalling(ws: string, conversation: string, enabled: boolean) {
    return useQuery({
        queryKey: callKeys.calling(ws, conversation),
        queryFn: ({ signal }) => api.get<{ data: CallingState }>(`${chatPath(ws, conversation)}/calling`, signal),
        enabled,
        select: (r) => r.data,
        staleTime: 15_000,
    });
}

/** Llama con la oferta SDP del navegador; la respuesta de Meta llega por el webhook. */
export function placeCall(ws: string, conversation: string, sdp: string): Promise<{ data: PlacedCall }> {
    return api.post<{ data: PlacedCall }>(`${chatPath(ws, conversation)}/calls`, { sdp });
}

/** «¿Te podemos llamar?»: el mensaje interactivo (con la ventana abierta) o la plantilla con el botón de permiso. */
export function useRequestCallPermission(ws: string, conversation: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: { text?: string; template_id?: string }) => api.post<{ data: { via: string; message_id: string | null; sent_at: string } }>(`${chatPath(ws, conversation)}/call-permission`, body),
        onSettled: () => {
            void qc.invalidateQueries({ queryKey: callKeys.calling(ws, conversation) });
            // La historia del chat suma «Le preguntaste si se le puede llamar» (la misma clave que `inboxKeys.detail`).
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'inbox', 'conversation', conversation] });
        },
    });
}

export type { CallStats } from './stats';
