import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { inboxKeys } from '@/features/inbox/api';
import { api } from '@/lib/api';
import type { BoardDetail, BoardsResponse, ChatBoard } from './types';

/* Tableros (0.43.0): las consultas. Lo del chat cuelga de la misma raíz, así mover en un lado refresca el otro. */

export const boardKeys = {
    all: (ws: string) => ['ws', ws, 'boards'] as const,
    list: (ws: string) => ['ws', ws, 'boards', 'list'] as const,
    detail: (ws: string, id: string) => ['ws', ws, 'boards', 'detail', id] as const,
    chat: (ws: string, conversation: string) => ['ws', ws, 'boards', 'chat', conversation] as const,
};

type BoardBody = { name: string; shared: boolean; columns: { key?: string; label: string; color: string }[]; move_to?: Record<string, string> };

export function useBoards(ws: string) {
    return useQuery({ queryKey: boardKeys.list(ws), queryFn: ({ signal }) => api.get<BoardsResponse>(`${wsPath(ws)}/boards`, signal) });
}

/** Cada cuánto se vuelve a pedir el tablero abierto (0.78.0): dos personas en el mismo tablero ven lo que mueve la otra. */
export const BOARD_POLL_MS = 20_000;

export function useBoardDetail(ws: string, id: string | null, { live = false }: { live?: boolean } = {}) {
    return useQuery({
        queryKey: boardKeys.detail(ws, id ?? ''),
        enabled: id !== null,
        queryFn: ({ signal }) => api.get<BoardDetail>(`${wsPath(ws)}/boards/${id ?? ''}`, signal),
        refetchInterval: live ? BOARD_POLL_MS : false,
    });
}

function useRefresh(ws: string) {
    const qc = useQueryClient();
    return () => {
        void qc.invalidateQueries({ queryKey: boardKeys.all(ws) });
        // La historia del chat dice a qué columna pasó la persona.
        void qc.invalidateQueries({ queryKey: inboxKeys.details(ws) });
    };
}

export function useSaveBoard(ws: string) {
    const refresh = useRefresh(ws);
    return useMutation({
        mutationFn: ({ id, body }: { id: string | null; body: BoardBody }) =>
            id === null ? api.post<BoardDetail>(`${wsPath(ws)}/boards`, body) : api.put<BoardDetail>(`${wsPath(ws)}/boards/${id}`, body),
        onSuccess: refresh,
    });
}

export function useDeleteBoard(ws: string) {
    const refresh = useRefresh(ws);
    return useMutation({ mutationFn: (id: string) => api.delete<unknown>(`${wsPath(ws)}/boards/${id}`), onSuccess: refresh });
}

/** Agregar una persona (`index` vacío = arriba de la columna). */
export function useAddCard(ws: string, board: string) {
    const refresh = useRefresh(ws);
    return useMutation({
        mutationFn: (body: { contact_id: string; column: string; index?: number }) => api.post<unknown>(`${wsPath(ws)}/boards/${board}/cards`, body),
        onSuccess: refresh,
    });
}

export function useMoveCard(ws: string, board: string) {
    const refresh = useRefresh(ws);
    return useMutation({
        mutationFn: ({ card, column, index }: { card: string; column: string; index: number | null }) =>
            api.put<unknown>(`${wsPath(ws)}/boards/${board}/cards/${card}`, index === null ? { column } : { column, index }),
        onSettled: refresh,
    });
}

export function useRemoveCard(ws: string, board: string) {
    const refresh = useRefresh(ws);
    return useMutation({ mutationFn: (card: string) => api.delete<unknown>(`${wsPath(ws)}/boards/${board}/cards/${card}`), onSettled: refresh });
}

/** Los tableros desde el chat: en qué columna está esta persona en cada uno. */
export function useChatBoards(ws: string, conversation: string) {
    return useQuery({
        queryKey: boardKeys.chat(ws, conversation),
        queryFn: ({ signal }) => api.get<{ data: ChatBoard[] }>(`${wsPath(ws)}/inbox/conversations/${conversation}/boards`, signal),
        select: (r) => r.data,
    });
}

/** Moverla de columna desde el chat (`column` null = quitarla del tablero). */
export function useSetChatBoard(ws: string, conversation: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ board, column }: { board: string; column: string | null }) =>
            api.post<{ data: ChatBoard[] }>(`${wsPath(ws)}/inbox/conversations/${conversation}/boards/${board}`, { column }),
        onSuccess: (r) => {
            qc.setQueryData(boardKeys.chat(ws, conversation), r);
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'boards', 'list'] });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'boards', 'detail'] });
            void qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, conversation) });
        },
    });
}
