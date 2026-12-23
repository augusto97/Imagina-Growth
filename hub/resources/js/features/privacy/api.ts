import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/* Solicitudes de los titulares (cumplimiento.md §9): acceso (exportar) y supresión (borrar). */

export type DataRequestKind = 'access' | 'delete';

export interface DataRequest {
    id: string;
    kind: DataRequestKind;
    /** `erasing` (0.84.0): la persona ya no está en la base y falta su actividad en el sitio; termina sola. */
    status: 'pending' | 'erasing' | 'completed' | (string & {});
    contact_id: string | null;
    origin: string | null;
    /** El correo o el teléfono de quien la pidió (tapado para quien no ve esos datos); null si la creó el equipo. */
    requester: string | null;
    due_at: string | null;
    completed_at: string | null;
    created_at: string | null;
    result: { deleted?: Record<string, number>; events?: number; result?: string };
    downloadable: boolean;
}

/** Texto que se escribe para confirmar un borrado (DataRequestController::execute). */
export const DELETE_CONFIRMATION = 'BORRAR';

const listKey = (ws: string) => ['ws', ws, 'data-requests'] as const;

export interface DataRequestList {
    data: DataRequest[];
    /** El formulario público del negocio para pedir los datos o que los borren (0.78.0). */
    form_url: string;
}

export function useDataRequests(ws: string, enabled = true) {
    return useQuery({
        queryKey: listKey(ws),
        queryFn: ({ signal }) => api.get<DataRequestList>(`${wsPath(ws)}/data-requests`, signal),
        enabled,
        // Mientras algo se termina de borrar, la lista se pone al día sola.
        refetchInterval: (query) => (query.state.data?.data.some((r) => r.status === 'erasing') ? 5_000 : false),
    });
}

/** `pdf` es la copia que la persona puede leer (0.78.0); `json`, el archivo técnico completo. */
export function downloadUrl(ws: string, id: string, format: 'pdf' | 'json' = 'pdf'): string {
    return `${wsPath(ws)}/data-requests/${encodeURIComponent(id)}/download?formato=${format}`;
}

function useInvalidate(ws: string) {
    const qc = useQueryClient();
    return (contactId?: string | null) => {
        void qc.invalidateQueries({ queryKey: listKey(ws) });
        if (contactId) {
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'contact', contactId] });
        }
    };
}

export function useCreateDataRequest(ws: string, contactId: string) {
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: (kind: DataRequestKind) => api.post<DataRequest>(`${wsPath(ws)}/contacts/${encodeURIComponent(contactId)}/data-requests`, { kind }),
        onSuccess: () => invalidate(contactId),
    });
}

export function useExecuteDataRequest(ws: string) {
    const qc = useQueryClient();
    const invalidate = useInvalidate(ws);
    return useMutation({
        mutationFn: (data: { id: string; confirm?: string }) =>
            api.post<DataRequest>(`${wsPath(ws)}/data-requests/${encodeURIComponent(data.id)}/execute`, data.confirm ? { confirm: data.confirm } : {}),
        onSuccess: (request, vars) => {
            invalidate(request.contact_id);
            if (request.kind === 'delete') {
                // El contacto ya no existe: se limpia todo lo que había de él.
                void qc.invalidateQueries({ queryKey: ['ws', ws, 'contacts'] });
                void qc.invalidateQueries({ queryKey: ['ws', ws, 'contact'] });
            }
            return vars;
        },
    });
}

/** Crea la solicitud y la ejecuta (exportación o borrado desde el perfil). */
export function useRunDataRequest(ws: string, contactId: string) {
    const create = useCreateDataRequest(ws, contactId);
    const execute = useExecuteDataRequest(ws);
    return useMutation({
        mutationFn: async (data: { kind: DataRequestKind; confirm?: string }) => {
            const request = await create.mutateAsync(data.kind);
            return execute.mutateAsync({ id: request.id, ...(data.confirm ? { confirm: data.confirm } : {}) });
        },
    });
}
