import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { once } from '@/lib/attempts';
import { inboxKeys } from '../api';
import { type BulkSend, sendKeys, type SendPreview } from '../bulk/sends';
import type { InboxSettings } from '../types';

/*
 * «Muchos escriben por lo mismo» (0.93.0, docs/diseno/reglas-y-ritmo.md §4): el hub cuenta las personas y dice cuándo no es normal; aquí se ve, se
 * les responde a todos y se le dice al agente qué contestar (`IncidentController`).
 */

export interface Incident {
    id: string;
    /** «12 personas escriben porque el cupón NAVIDAD no funciona», ya escrito por el hub. */
    title: string;
    /** «el cupón NAVIDAD no funciona». */
    name: string;
    named: boolean;
    /** Algo falla; si no, muchos preguntan lo mismo. */
    failing: boolean;
    people: number;
    /** Cuántas personas escriben por eso un día cualquiera a esta hora. */
    usual: number;
    round: number;
    /** Los chats que puede abrir quien mira: a quien solo atiende, los suyos y los de su cola. */
    chats: number;
    started_at: string;
    /** «a las 10:40 a. m.» */
    started: string;
    ended_at: string | null;
    ended: string | null;
    /** «Ya lo sé», dicho por quien mira. */
    known: boolean;
    /** Lo que ya contesta el agente por esto. */
    moment: { id: string; text: string; until: string } | null;
    /** Lo que se propone decir. `agent` es null si no hay a quién contarle: está apagado o ya nadie escribe por esto. */
    say: { agent: string | null; people: string };
}

/** Letras de «Responderles a todos»: las del hub (`IncidentChats::TEXT_MAX`). */
export const ANSWER_MAX = 1000;

/** El hub los revisa cada cinco minutos: con preguntarle cada minuto basta. */
const POLL_MS = 60_000;

export function useIncidents(ws: string, enabled = true) {
    return useQuery({
        queryKey: inboxKeys.incidents(ws),
        queryFn: ({ signal }) => api.get<{ enabled: boolean; data: Incident[] }>(`${wsPath(ws)}/inbox/incidents`, signal),
        enabled,
        refetchInterval: POLL_MS,
        staleTime: 30_000,
    });
}

/** Uno, también si ya terminó (el enlace de un aviso). Si ya se ve en la bandeja, se muestra de una vez con eso. */
export function useIncident(ws: string, id: string) {
    const qc = useQueryClient();
    return useQuery({
        queryKey: inboxKeys.incident(ws, id),
        queryFn: ({ signal }) => api.get<{ data: Incident }>(`${wsPath(ws)}/inbox/incidents/${id}`, signal),
        initialData: () => {
            const seen = qc.getQueryData<{ data: Incident[] }>(inboxKeys.incidents(ws))?.data.find((i) => i.id === id);
            return seen ? { data: seen } : undefined;
        },
        initialDataUpdatedAt: () => qc.getQueryState(inboxKeys.incidents(ws))?.dataUpdatedAt,
        refetchInterval: POLL_MS,
        staleTime: 30_000,
    });
}

/** «Ya lo sé» y su «Deshacer»: es de cada quien. */
export function useKnowIncident(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, known }: { id: string; known: boolean }) => api.post<{ data: Incident }>(`${wsPath(ws)}/inbox/incidents/${id}/known`, { known }),
        onSuccess: (r) => {
            qc.setQueryData(inboxKeys.incident(ws, r.data.id), r);
            qc.setQueryData<{ enabled: boolean; data: Incident[] }>(inboxKeys.incidents(ws), (old) => (old ? { ...old, data: old.data.map((i) => (i.id === r.data.id ? r.data : i)) } : old));
        },
    });
}

/** Avisar o no, para todo el negocio. */
export function useSaveIncidents(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (enabled: boolean) => api.put<{ enabled: boolean }>(`${wsPath(ws)}/inbox/incidents`, { enabled }),
        onSuccess: ({ enabled }) => {
            qc.setQueryData<InboxSettings>(inboxKeys.settings(ws), (old) => (old ? { ...old, incidents: enabled } : old));
            void qc.invalidateQueries({ queryKey: inboxKeys.incidents(ws) });
        },
    });
}

/** A quién le llegaría ese mensaje. Preguntar no manda nada; `text` null mientras se escribe. */
export function useAnswerPreview(ws: string, incident: string, text: string | null) {
    const body = { incident, text };
    return useQuery({
        queryKey: ['ws', ws, 'inbox', 'bulk-preview', body],
        queryFn: () => api.post<SendPreview>(`${wsPath(ws)}/inbox/bulk-sends/preview`, body),
        enabled: text !== null,
        staleTime: Infinity,
        gcTime: 0,
        refetchOnWindowFocus: false,
    });
}

/** Por la misma fila de una respuesta rápida a varios chats: el avance queda al pie de la lista y se puede parar. Dos toques son un solo envío. */
export function useAnswerAll(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: { incident: string; text: string; version: string }) =>
            once(`bulk-send:${ws}`, body, ({ client_id: key, ...rest }) => api.post<{ send: BulkSend }>(`${wsPath(ws)}/inbox/bulk-sends`, { ...rest, key })),
        onSuccess: (r) => qc.setQueryData(sendKeys.last(ws), r),
    });
}
