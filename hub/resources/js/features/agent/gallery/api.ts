import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import type { SheetPick } from '@/features/sheets/api';
import { api } from '@/lib/api';
import type { AgentAction } from '../actions';
import { useInvalidate } from '../actionsApi';
import { agentKeys } from '../api';
import type { AppOptions, AppTable, AppTest, GalleryApp, SheetNote, SheetSearch, SheetTable, Trouble } from './types';

/* Las acciones listas para elegir (0.90.0): `agent/action-gallery`, `agent/app-actions…` y `agent/sheet-actions…`. Todo es de quien administra. */

const root = (ws: string) => `${wsPath(ws)}/agent`;

export const galleryKeys = {
    list: (ws: string) => [...agentKeys.all(ws), 'action-gallery'] as const,
    table: (ws: string, at: { file: string; tab: number; row: number | null; action: string | null }) => [...agentKeys.all(ws), 'sheet-table', at.file, at.tab, at.row, at.action] as const,
    options: (ws: string, screen: string, input: string, round: string) => [...agentKeys.all(ws), 'app-options', screen, input, round] as const,
};

export function useActionGallery(ws: string, enabled = true) {
    // Viene con la versión de la app: no cambia mientras se usa.
    return useQuery({ queryKey: galleryKeys.list(ws), enabled, staleTime: Infinity, queryFn: ({ signal }) => api.get<{ apps: GalleryApp[] }>(`${root(ws)}/action-gallery`, signal).then((r) => r.apps) });
}

/* ---- La hoja ---- */

interface TableAt {
    sheet: SheetPick | null;
    /** La fila de los títulos que dijo la persona; `null`, la que encontremos. */
    row: number | null;
    action: string | null;
}

function tablePath(ws: string, { file, tab, row, action }: { file: string; tab: number; row: number | null; action: string | null }, now: boolean): string {
    const query = new URLSearchParams({ file, tab: String(tab) });
    if (row !== null) query.set('row', String(row));
    if (action !== null) query.set('action', action);
    if (now) query.set('now', '1');
    return `${root(ws)}/sheet-actions/table?${query.toString()}`;
}

/** Los títulos, las primeras filas y lo que se propone; y `reread`, leerla ahora sin esperar la copia de cinco minutos. */
export function useSheetTable(ws: string, { sheet, row, action }: TableAt) {
    const qc = useQueryClient();
    const at = { file: sheet?.file_id ?? '', tab: sheet?.tab_id ?? 0, row, action };
    const key = galleryKeys.table(ws, at);
    const query = useQuery({ queryKey: key, enabled: sheet !== null, retry: false, queryFn: ({ signal }) => api.get<{ table: SheetTable }>(tablePath(ws, at, false), signal).then((r) => r.table) });
    const reread = useMutation({
        mutationFn: () => api.get<{ table: SheetTable }>(tablePath(ws, at, true)).then((r) => r.table),
        onSuccess: (table) => qc.setQueryData(key, table),
        // Lo que falló ahora es lo que vale: la pantalla muestra eso y no la copia de antes.
        onError: () => qc.resetQueries({ queryKey: key }),
    });
    return { query, reread };
}

export function useTrySearch(ws: string) {
    return useMutation({ mutationFn: ({ payload, query }: { payload: Record<string, unknown>; query: string }) => api.post<SheetSearch>(`${root(ws)}/sheet-actions/search`, { ...payload, query }) });
}

export function useTryNote(ws: string) {
    return useMutation({ mutationFn: ({ payload, values, write }: { payload: Record<string, unknown>; values: Record<string, unknown>; write: boolean }) => api.post<SheetNote>(`${root(ws)}/sheet-actions/note`, { ...payload, values, write }) });
}

export function useUnnote(ws: string) {
    return useMutation({ mutationFn: ({ payload, code }: { payload: Record<string, unknown>; code: string }) => api.post<{ removed: boolean }>(`${root(ws)}/sheet-actions/unnote`, { ...payload, code }) });
}

/** «Leer ahora» de una que ya existe: si estaba en pausa por la hoja y ya sirve, vuelve sola. */
export function useRereadAction(ws: string) {
    const done = useInvalidate(ws);
    return useMutation({ mutationFn: (id: string) => api.post<{ ok: boolean; problem: Trouble | null; action: AgentAction }>(`${root(ws)}/actions/${id}/refresh`), onSuccess: done });
}

/* ---- Las apps ---- */

/** Lo que hay para elegir allá con la clave que se pegó. La clave no va en la memoria de las consultas: `round` cambia cuando cambia ella. */
export function useAppOptions(ws: string, { screen, input, round, enabled, body }: { screen: string; input: string; round: string; enabled: boolean; body: Record<string, unknown> }) {
    return useQuery({
        queryKey: galleryKeys.options(ws, screen, input, round),
        enabled,
        retry: false,
        staleTime: Infinity,
        queryFn: () => api.post<AppOptions & AppTable>(`${root(ws)}/app-actions/options`, { ...body, input }),
    });
}

export function useTryApp(ws: string) {
    return useMutation({ mutationFn: ({ payload, values, action }: { payload: Record<string, unknown>; values: Record<string, unknown>; action: string | null }) => api.post<AppTest>(`${root(ws)}/app-actions/test`, { ...payload, values, ...(action === null ? {} : { action }) }) });
}

/* ---- Guardar ---- */

export function useSaveReady(ws: string, kind: 'sheet-actions' | 'app-actions') {
    const done = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ id, payload, activate }: { id: string | null; payload: Record<string, unknown>; activate: boolean }) => {
            const body = { ...payload, activate };
            return (id === null ? api.post<{ action: AgentAction }>(`${root(ws)}/${kind}`, body) : api.put<{ action: AgentAction }>(`${root(ws)}/${kind}/${id}`, body)).then((r) => r.action);
        },
        onSuccess: done,
    });
}
