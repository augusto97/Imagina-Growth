import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { TFunction } from 'i18next';
import { wsPath } from '@/api/queries';
import { inboxKeys } from '@/features/inbox/api';
import { api } from '@/lib/api';

/*
 * Avisos del momento (0.93.0, docs/diseno/reglas-y-ritmo.md §4): lo que el agente tiene que saber ahora y deja de valer solo a su hora
 * (`AgentMomentController`). Todas las respuestas traen la lista al día.
 */

export interface Moment {
    id: string;
    text: string;
    ends_at: string;
    /** La misma hora en el reloj del negocio («2026-12-24T15:00»), para el campo de fecha. */
    local: string;
    /** «hoy a las 3:00 p. m.» */
    until: string;
    by: string | null;
    created_at: string;
    /** El problema por el que se puso, si salió de «Muchos escriben por lo mismo». */
    incident: { id: string; name: string } | null;
    can_change: boolean;
}

export type MomentPreset = 'in_1h' | 'in_3h' | 'closing' | 'today' | 'tomorrow';

export interface MomentsResponse {
    max: number;
    max_days: number;
    /** Letras de cada uno. */
    length: number;
    /** Quien administra. Quien atiende puede poner uno solo desde un problema por el que muchos escriben. */
    can_add: boolean;
    agent_on: boolean;
    /** Las horas que se ofrecen ahora: «Hasta que cierren hoy» no sale si ya cerraron. */
    presets: { key: MomentPreset; at: string; local: string }[];
    data: Moment[];
}

export type MomentWhen = { until: MomentPreset } | { at: string };

export const momentsKey = (ws: string) => ['ws', ws, 'agent-moments'] as const;

export function useMoments(ws: string, enabled = true) {
    return useQuery({
        queryKey: momentsKey(ws),
        queryFn: ({ signal }) => api.get<MomentsResponse>(`${wsPath(ws)}/agent/moments`, signal),
        enabled,
        // Uno puede vencer, o ponerlo otra persona, con la pantalla abierta.
        refetchInterval: 60_000,
        staleTime: 30_000,
    });
}

function useMomentChange<T>(ws: string, send: (input: T) => Promise<MomentsResponse>) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: send,
        onSuccess: (r) => {
            qc.setQueryData(momentsKey(ws), r);
            // El problema por el que se puso dice qué está contestando el agente.
            void qc.invalidateQueries({ queryKey: inboxKeys.incidents(ws) });
        },
    });
}

/** Sin `id` pone uno nuevo; con él, cambia ese. `when` null: la hora queda como estaba. */
export function useSaveMoment(ws: string) {
    return useMomentChange(ws, ({ id, text, when, incident }: { id: string | null; text: string; when: MomentWhen | null; incident?: string | null }) =>
        id === null
            ? api.post<MomentsResponse>(`${wsPath(ws)}/agent/moments`, { text, ...when, ...(incident ? { incident } : {}) })
            : api.patch<MomentsResponse>(`${wsPath(ws)}/agent/moments/${id}`, { text, ...when }),
    );
}

export function useRemoveMoment(ws: string) {
    return useMomentChange(ws, (id: string) => api.delete<MomentsResponse>(`${wsPath(ws)}/agent/moments/${id}`));
}

/** Los que valen a esta hora: uno que vence con la pantalla abierta sale solo, sin esperar al hub. */
export function liveMoments(moments: Moment[], now: Date): Moment[] {
    return moments.filter((m) => Date.parse(m.ends_at) > now.getTime());
}

/** «quedan 40 minutos»: con menos de una hora, los minutos; con menos de dos días, las horas. */
export function leftText(endsAt: string, now: Date, t: TFunction): string {
    const minutes = Math.max(1, Math.ceil((Date.parse(endsAt) - now.getTime()) / 60_000));
    if (minutes < 60) return t('agentMoments.left.minutes', { count: minutes });
    const hours = Math.round(minutes / 60);
    return hours < 48 ? t('agentMoments.left.hours', { count: hours }) : t('agentMoments.left.days', { count: Math.round(hours / 24) });
}
