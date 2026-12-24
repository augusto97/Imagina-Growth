import { useQuery } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api, isApiError } from '@/lib/api';

/* Google Sheets (0.90.0, docs/diseno/conexiones-abiertas.md §2): elegir la hoja y la pestaña. Las consultas de `routes/api/sheets.php`. */

/** Una hoja y su pestaña ya elegidas. La pestaña va por su número: la persona le puede cambiar el nombre. */
export interface SheetPick {
    file_id: string;
    file_name: string;
    tab_id: number;
    tab_name: string;
}

export interface SheetsOverview {
    connected: boolean;
    account: string | null;
    /** Las que ya se usan aquí. */
    files: { id: string; name: string }[];
}

export interface SheetFile {
    id: string;
    name: string;
    url: string;
    tabs: { id: number; name: string }[];
}

export interface SheetPreview {
    titles: string[];
    /** Las primeras filas, como se ven en la hoja. */
    rows: string[][];
}

/** Los motivos por los que Google no deja (`SheetsError` del hub). El texto ya viene en el mensaje; esto decide el botón. */
export type SheetProblem = 'auth' | 'gone' | 'tab' | 'forbidden' | 'setup' | 'busy' | 'rejected' | 'connection';

export function sheetProblem(error: unknown): SheetProblem | null {
    const reason = isApiError(error) ? (error.body as { reason?: unknown } | null)?.reason : null;
    return typeof reason === 'string' ? (reason as SheetProblem) : null;
}

const root = (ws: string) => `${wsPath(ws)}/sheets`;

export const sheetsKey = (ws: string) => ['sheets', ws] as const;

export function useSheets(ws: string) {
    return useQuery({ queryKey: sheetsKey(ws), queryFn: ({ signal }) => api.get<SheetsOverview>(root(ws), signal) });
}

/** Cómo se llama ahora y sus pestañas. Una falla de Google no se repite sola: se dice y hay un botón. */
export function useSheetFile(ws: string, file: string | null) {
    return useQuery({
        queryKey: [...sheetsKey(ws), 'file', file],
        queryFn: async ({ signal }) => (await api.get<{ file: SheetFile }>(`${root(ws)}/files/${encodeURIComponent(file ?? '')}`, signal)).file,
        enabled: file !== null,
        retry: false,
    });
}

/** Los títulos y las primeras filas de una pestaña, para elegir columnas viéndolas. */
export function useSheetPreview(ws: string, pick: Pick<SheetPick, 'file_id' | 'tab_id'> | null) {
    return useQuery({
        queryKey: [...sheetsKey(ws), 'preview', pick?.file_id, pick?.tab_id],
        queryFn: ({ signal }) => api.get<SheetPreview>(`${root(ws)}/files/${encodeURIComponent(pick?.file_id ?? '')}/tabs/${pick?.tab_id ?? 0}`, signal),
        enabled: pick !== null,
        retry: false,
    });
}
