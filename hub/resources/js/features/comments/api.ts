import { useInfiniteQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { inboxKeys } from '@/features/inbox/api';
import { api } from '@/lib/api';
import { type CommentFilters, commentsQuery, type CommentNetwork, type CommentStatusFilter } from './logic';

/*
 * «Comentarios» (0.53.0, modulos.md M11): los comentarios de Instagram, Facebook y, desde la 0.66.0, la página de
 * LinkedIn de `GET inbox/comments` (`CommentInboxController`, `CommentInbox`). Contestar en público, ocultar, marcar
 * listo, escribir por privado y el borrador de la IA devuelven la fila actualizada. Las preguntas sugeridas de la cuenta están en `features/channels/iceBreakers.ts`.
 */

export interface CommentPost {
    url: string | null;
    text: string | null;
    image: string | null;
}

export interface SocialComment {
    id: string;
    network: CommentNetwork;
    account: { id: string; name: string } | null;
    author: string | null;
    body: string | null;
    status: 'open' | 'done' | 'removed';
    hidden: boolean;
    is_reply: boolean;
    commented_at: string;
    post: CommentPost | null;
    /** La respuesta pública: de alguien del equipo desde aquí, de la IA (`by_ai`, 0.65.0) o desde Instagram/Facebook (`from_network`). */
    reply: { body: string | null; at: string; by: string | null; by_ai: boolean; from_network: boolean } | null;
    /** El mensaje privado a quien comentó (automático por palabra clave, de la IA o de una persona). */
    private: { at: string; keyword: string | null; by: string | null; conversation_id: string | null; by_ai: boolean } | null;
    can_private: boolean;
    /** La red deja ocultarlo (LinkedIn no, 0.66.0). */
    can_hide?: boolean;
    /** Lo que hizo o propuso la IA (0.65.0); null si no lo atendió. */
    ai: CommentAiState | null;
}

export interface CommentAiState {
    status: 'answered' | 'review' | 'team' | 'hidden' | 'skipped' | 'dismissed';
    /**
     * Por qué quedó para el equipo o no respondió: `complaint`, `numbers`, `refused`, `meta`, `spam`, `limit`, `unavailable`, `nothing` y,
     * desde la 0.86.0, `topic` (el tema que el negocio evita), `chosen` (le dejó esa clase a su equipo), `words` y `long`.
     */
    reason: string | null;
    intent: string | null;
    /** El tema de su lista que tocaba el comentario (0.86.0). */
    topic: string | null;
    public_draft: string | null;
    private_draft: string | null;
    at: string | null;
}

export interface CommentAccount {
    id: string;
    name: string;
    network: CommentNetwork;
    active: boolean;
    /** Desde cuándo llegan los comentarios de esa cuenta (null: falta activarlos). */
    comments_since: string | null;
    /** La IA atiende sus comentarios nuevos (0.65.0). */
    ai: boolean;
    /** LinkedIn (0.66.0): la última falla al traer sus comentarios, en palabras; null si todo va bien. */
    error?: string | null;
}

export interface CommentsPage {
    data: SocialComment[];
    meta: {
        next: string | null;
        status: CommentStatusFilter;
        open: Partial<Record<CommentNetwork, number>>;
        /** Pendientes con algo de la IA para revisar (0.65.0). */
        review: number;
        accounts: CommentAccount[];
        private_days: number;
    };
}

export const commentKeys = {
    all: (ws: string) => ['ws', ws, 'comments'] as const,
    list: (ws: string, filters: CommentFilters) => ['ws', ws, 'comments', 'list', filters] as const,
};

/** Con la página abierta, los comentarios nuevos aparecen solos (0.78.0). */
export const COMMENTS_POLL_MS = 60_000;

export function useComments(ws: string, filters: CommentFilters, enabled = true) {
    return useInfiniteQuery({
        queryKey: commentKeys.list(ws, filters),
        enabled,
        initialPageParam: null as string | null,
        queryFn: ({ pageParam, signal }) => {
            const query = commentsQuery(filters, pageParam);
            return api.get<CommentsPage>(`${wsPath(ws)}/inbox/comments${query !== '' ? `?${query}` : ''}`, signal);
        },
        getNextPageParam: (last) => last.meta.next,
        refetchInterval: COMMENTS_POLL_MS,
    });
}

function useRefresh(ws: string) {
    const qc = useQueryClient();
    return () => {
        void qc.invalidateQueries({ queryKey: commentKeys.all(ws) });
        void qc.invalidateQueries({ queryKey: inboxKeys.badge(ws) }); // el número del menú
    };
}

export type CommentAction =
    | { kind: 'reply'; text: string }
    | { kind: 'private'; text: string }
    | { kind: 'hide'; hidden: boolean }
    | { kind: 'status'; status: 'open' | 'done' };

/** Una acción sobre un comentario; devuelve la fila actualizada. */
export function useCommentAction(ws: string) {
    const qc = useQueryClient();
    const refresh = useRefresh(ws);
    return useMutation({
        mutationFn: ({ id, action }: { id: string; action: CommentAction }) => {
            const base = `${wsPath(ws)}/inbox/comments/${id}`;
            switch (action.kind) {
                case 'reply':
                    return api.post<{ data: SocialComment }>(`${base}/reply`, { text: action.text });
                case 'private':
                    return api.post<{ data: SocialComment }>(`${base}/private`, { text: action.text });
                case 'hide':
                    return api.post<{ data: SocialComment }>(`${base}/hide`, { hidden: action.hidden });
                case 'status':
                    return api.post<{ data: SocialComment }>(`${base}/status`, { status: action.status });
            }
        },
        onSuccess: (_data, { action }) => {
            refresh();
            // El mensaje privado abre (o sigue) un chat en la bandeja.
            if (action.kind === 'private') void qc.invalidateQueries({ queryKey: inboxKeys.all(ws) });
        },
    });
}

/** El borrador de la IA para contestar en público o por privado (no envía nada). */
export function useCommentDraft(ws: string) {
    return useMutation({
        mutationFn: ({ id, mode }: { id: string; mode: 'public' | 'private' }) => api.post<{ text: string; mode: string }>(`${wsPath(ws)}/inbox/comments/${id}/draft`, { mode }),
    });
}

/** Que la página de Facebook mande sus comentarios (las conectadas antes de la 0.53.0). */
export function useSubscribeComments(ws: string) {
    const refresh = useRefresh(ws);
    return useMutation({
        mutationFn: (account: string) => api.post<{ data: { comments_since: string | null } }>(`${wsPath(ws)}/inbox/comments/accounts/${account}/subscribe`, {}),
        onSuccess: refresh,
    });
}
