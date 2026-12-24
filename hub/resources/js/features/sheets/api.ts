import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api, isApiError } from '@/lib/api';

/*
 * Google Sheets (0.90.0, docs/diseno/conexiones-abiertas.md §2): la cuenta de Google y elegir la hoja y la pestaña. Las consultas de
 * `routes/api/sheets.php`; las de «Guardar en una hoja», en `exports.ts`.
 */

/** Una hoja y su pestaña ya elegidas. La pestaña va por su número: la persona le puede cambiar el nombre. */
export interface SheetPick {
    file_id: string;
    file_name: string;
    tab_id: number;
    tab_name: string;
}

export interface SheetsOverview {
    connected: boolean;
    /** `expired`: hay cuenta, pero Google dejó de dar el permiso. */
    status: 'none' | 'active' | 'expired';
    /** ¿La plataforma ya puede conectar cuentas de Google? Si no, a la persona no se le ofrece nada. */
    configured: boolean;
    /** ¿Se puede abrir la ventana de Google para elegir una hoja suya? */
    picker: boolean;
    account: string | null;
    /** Lo que se está guardando (y cuántas de esas se detuvieron) y las acciones del agente que usan una hoja. */
    uses: { exports: number; broken: number; actions: number };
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

/** Lo que dijo el hub, ya listo para mostrar; nada, si no dijo nada. */
export const sheetMessage = (error: unknown): string | undefined => (isApiError(error) && error.message !== '' ? error.message : undefined);

export const sheetsRoot = (ws: string) => `${wsPath(ws)}/sheets`;
const root = sheetsRoot;

export const sheetsKey = (ws: string) => ['sheets', ws] as const;

/** Solo quien administra el negocio puede preguntarlo: los demás pasan `enabled` en falso. */
export function useSheets(ws: string, enabled = true) {
    return useQuery({ queryKey: sheetsKey(ws), queryFn: ({ signal }) => api.get<SheetsOverview>(root(ws), signal), enabled });
}

/** Abre la página de Google para dar el permiso, o para cambiar de cuenta: allá se elige cuál. Vuelve a su tarjeta de Conexiones. */
export function useConnectSheets(ws: string) {
    return useMutation({ mutationFn: () => api.post<{ url: string }>(`${root(ws)}/connect`), onSuccess: ({ url }) => window.location.assign(url) });
}

export function useDisconnectSheets(ws: string) {
    const qc = useQueryClient();
    return useMutation({ mutationFn: () => api.delete<{ ok: true }>(`${root(ws)}/connection`), onSuccess: () => qc.invalidateQueries({ queryKey: sheetsKey(ws) }) });
}

/** Una hoja nueva en la cuenta conectada, ya con sus títulos. */
export function useCreateSheetFile(ws: string) {
    return useMutation({ mutationFn: (body: { name: string; columns: { title: string }[] }) => api.post<{ file: SheetFile }>(`${root(ws)}/files`, body).then((r) => r.file) });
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
