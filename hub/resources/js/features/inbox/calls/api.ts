import { useQuery } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { pollInterval } from '@/lib/realtime';
import type { InboxCall } from './calls';

/* Llamadas de WhatsApp en la bandeja (0.35.0): rutas en hub/routes/api/calls.php. */

export const callKeys = {
    list: (ws: string) => ['ws', ws, 'inbox-calls'] as const,
    stats: (ws: string, days: number) => ['ws', ws, 'inbox-calls', 'stats', days] as const,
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
        refetchInterval: pollInterval(4_000, 30_000),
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

/** Las cifras de llamadas de Métricas (`GET inbox/calls/stats`): null si las llamadas no se ofrecen. */
export interface CallStats {
    received: number;
    answered: number;
    missed: number;
    missed_rate: number | null;
    answer_seconds: number | null;
    duration_seconds: number | null;
    talk_seconds: number;
    by_person: { id: string; name: string; answered: number; rejected: number; answer_seconds: number | null; duration_seconds: number | null; talk_seconds: number }[];
    by_day: { date: string; received: number; answered: number; missed: number }[];
}
