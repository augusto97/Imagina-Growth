import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { TFunction } from 'i18next';
import { wsPath } from '@/api/queries';
import { api, isApiError } from '@/lib/api';
import { once } from '@/lib/attempts';
import type { QuickReplyPlace, ReplyDoes } from '../types';
import { type Picks, picksBody } from './picks';

/*
 * Una respuesta rápida con mensaje a varios chats (0.88.0, docs/diseno/equipo-en-orden.md §2.3): verla antes, enviarla, seguirla y pararla
 * (`InboxBulkSendController`). Salen de a uno por segundo en el hub: aquí se mira cómo va. Lo que es lógica pura va con pruebas en
 * `sends.test.ts`.
 */

/** Los que no la reciben por un mismo motivo. `text` se dice después de «3 no: ». */
export interface SendGroup {
    reason: string;
    text: string;
    count: number;
    /** `id` null: quien la mandó ya no ve ese chat. */
    people: { id: string | null; name: string }[];
}

export interface SendPreview {
    to: number;
    total: number;
    /** Lo que tarda en salir. */
    seconds: number;
    skipped: SendGroup[];
    /** Cómo le queda al primero, con sus datos. */
    first: { name: string; text: string; file: { name: string; kind: string } | null; location: QuickReplyPlace | null; messages: number } | null;
    /** A cuántos les falta un dato que usa el texto (`contacto.nombre`). */
    gaps: { field: string; count: number }[];
    does: ReplyDoes[];
    version: string;
}

export interface BulkSend {
    id: string;
    status: 'running' | 'done' | 'stopped';
    title: string;
    /** Los chats elegidos y, de esos, a los que se les podía escribir al empezar. */
    total: number;
    to: number;
    sent: number;
    waiting: number;
    not: SendGroup[];
    /** Lo que no se pudo de «Y además». */
    missing: { text: string; count: number }[];
    created_at: string | null;
    /** null mientras sale; parado, hasta que termina el que iba saliendo. */
    finished_at: string | null;
}

export type StripState = 'running' | 'stopping' | 'missed';

/** Lo que se ve al pie de la lista, o null. Al terminar, solo si algo no salió y todavía no se ha visto (`seen`: el último que se vio). */
export function stripOf(send: BulkSend | null | undefined, seen: string | null): StripState | null {
    if (!send) return null;
    if (send.finished_at === null) return send.status === 'stopped' ? 'stopping' : 'running';
    return send.id !== seen && !endedWell(send) ? 'missed' : null;
}

export const endedWell = (send: BulkSend) => send.sent >= send.to && send.missing.length === 0;

export function progressOf(send: BulkSend): { done: number; to: number } {
    return { done: Math.max(0, send.to - send.waiting), to: send.to };
}

/** Cada cuánto se pregunta cómo va. Al terminar, un minuto más: el canal puede rechazar un mensaje después de recibirlo. */
export function pollEvery(send: BulkSend | null | undefined, now: number): number | false {
    if (!send) return false;
    if (send.finished_at === null) return 2000;
    return now - Date.parse(send.finished_at) < 60_000 ? 10_000 : false;
}

/** Cómo terminó, en una línea. */
export function endText(send: BulkSend, t: TFunction): { title: string; ok: boolean } {
    const { sent, to, status } = send;
    const say = (key: string, values: Record<string, number> = {}) => ({ title: t(`inboxBulk.send.end.${key}`, values), ok: key === 'all' });
    if (sent >= to && to > 0) return say(send.missing.length > 0 ? 'missing' : 'all', { count: sent });
    if (status === 'stopped') return sent === 0 ? say('stoppedNone') : say('stopped', { sent, to });
    return sent === 0 ? say('none') : say('some', { sent, to });
}

/** «unos 20 segundos»: sin ponerse exacto. */
export function sendTime(seconds: number, t: TFunction): string {
    if (seconds <= 10) return t('inboxBulk.use.time.moment');
    if (seconds <= 50) return t('inboxBulk.use.time.seconds', { seconds: Math.ceil(seconds / 10) * 10 });
    return t('inboxBulk.use.time.minutes', { count: Math.ceil(seconds / 60) });
}

/** Por qué el hub no lo empezó (`BulkSendRefused`): `busy`, `changed`, `nobody` o `text`; null si falló por otra cosa. */
export function refusalOf(error: unknown): string | null {
    const body = isApiError(error) ? (error.body as { reason?: string } | null) : null;
    return body?.reason ?? null;
}

/** El último envío que ya se vio o se quitó en este aparato: no vuelve al recargar. */
const seenKey = (ws: string) => `igr:inbox:bulk-send:${ws}`;
export function readSeen(ws: string): string | null {
    try {
        return localStorage.getItem(seenKey(ws));
    } catch {
        return null;
    }
}
export function markSeen(ws: string, id: string): void {
    try {
        localStorage.setItem(seenKey(ws), id);
    } catch {
        // Sin almacenamiento (navegación privada estricta): se esconde hasta recargar.
    }
}

export const sendKeys = {
    last: (ws: string) => ['ws', ws, 'inbox', 'bulk-send'] as const,
    one: (ws: string, id: string) => ['ws', ws, 'inbox', 'bulk-send', id] as const,
};

/** Preguntar no manda nada. Se pide al elegir la respuesta; lo que cambie después lo mira el hub antes de cada mensaje. */
export function useSendPreview(ws: string, replyId: string, picks: Picks) {
    const body = { quick_reply_id: replyId, ...picksBody(picks) };
    return useQuery({
        queryKey: ['ws', ws, 'inbox', 'bulk-preview', body],
        queryFn: () => api.post<SendPreview>(`${wsPath(ws)}/inbox/bulk-sends/preview`, body),
        staleTime: Infinity,
        gcTime: 0,
        refetchOnWindowFocus: false,
    });
}

/** Mientras sale, se vuelve a preguntar solo; al volver a la bandeja (o desde otro aparato) sigue a la vista. */
export function useLastSend(ws: string) {
    return useQuery({
        queryKey: sendKeys.last(ws),
        queryFn: ({ signal }) => api.get<{ send: BulkSend | null }>(`${wsPath(ws)}/inbox/bulk-sends`, signal),
        refetchInterval: (q) => pollEvery(q.state.data?.send, Date.now()),
        staleTime: 30_000,
    }).data?.send;
}

/** Uno suyo, por su ID: el de «Ver» (que ya se tiene) o el del enlace de un aviso. */
export function useOneSend(ws: string, id: string | null) {
    const qc = useQueryClient();
    return useQuery({
        queryKey: sendKeys.one(ws, id ?? ''),
        enabled: id !== null,
        queryFn: ({ signal }) => api.get<{ send: BulkSend }>(`${wsPath(ws)}/inbox/bulk-sends/${id ?? ''}`, signal),
        initialData: () => {
            const last = qc.getQueryData<{ send: BulkSend | null }>(sendKeys.last(ws))?.send;
            return last && last.id === id ? { send: last } : undefined;
        },
        initialDataUpdatedAt: 0,
        refetchInterval: (q) => pollEvery(q.state.data?.send, Date.now()),
    });
}

/** Dos toques son un solo envío: el identificador de `once` va como `key`, y con el mismo el hub devuelve el que ya empezó. */
export function useStartSend(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ picks, replyId, version }: { picks: Picks; replyId: string; version: string }) =>
            once(`bulk-send:${ws}`, { quick_reply_id: replyId, version, ...picksBody(picks) }, ({ client_id: key, ...body }) => api.post<{ send: BulkSend }>(`${wsPath(ws)}/inbox/bulk-sends`, { ...body, key })),
        onSuccess: (r) => qc.setQueryData(sendKeys.last(ws), r),
    });
}

export function useStopSend(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<{ send: BulkSend }>(`${wsPath(ws)}/inbox/bulk-sends/${id}/stop`),
        onSuccess: (r) => qc.setQueryData(sendKeys.last(ws), r),
    });
}
