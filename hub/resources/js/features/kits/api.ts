import { useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { KitApplied, KitApplyInput, KitList, KitPreview, KitUndone } from './types';

export const kitKeys = {
    all: (ws: string) => ['ws', ws, 'kits'] as const,
    list: (ws: string) => ['ws', ws, 'kits', 'list'] as const,
    one: (ws: string, kit: string) => ['ws', ws, 'kits', 'one', kit] as const,
};

const base = (ws: string) => `${wsPath(ws)}/onboarding/kits`;

/** Los oficios y el que ya se aplicó. */
export function useKits(ws: string, enabled = true) {
    return useQuery({ queryKey: kitKeys.list(ws), queryFn: ({ signal }) => api.get<KitList>(base(ws), signal), staleTime: 60_000, enabled });
}

/** Lo que trae un oficio frente a lo que el negocio ya tiene. No cambia nada. */
export function useKit(ws: string, kit: string | null) {
    return useQuery({
        queryKey: kitKeys.one(ws, kit ?? ''),
        queryFn: ({ signal }) => api.get<KitPreview>(`${base(ws)}/${encodeURIComponent(kit ?? '')}`, signal),
        enabled: kit !== null,
    });
}

/**
 * Un oficio toca casi todo el negocio (el agente, el embudo, las plantillas, la agenda…): lo demás se vuelve a leer cuando se abra.
 * Se queda lo que la persona dejó a medias en «Tu agente aprende».
 */
function refresh(qc: QueryClient, ws: string, kit: string, preview: KitPreview) {
    qc.setQueryData(kitKeys.one(ws, kit), preview);
    void qc.invalidateQueries({
        predicate: ({ queryKey: [scope, id, area, part] }) => scope === 'ws' && id === ws && !(area === 'kits' && part === 'one') && !(area === 'onboarding' && part !== undefined),
    });
}

/** Agrega lo que falta de las partes elegidas, todo en borrador o apagado. */
export function useApplyKit(ws: string, kit: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (input: KitApplyInput) => api.post<KitApplied>(`${base(ws)}/${encodeURIComponent(kit)}/apply`, input),
        onSuccess: (result) => refresh(qc, ws, kit, result.preview),
    });
}

/** Quita lo que agregó y nadie ha tocado. */
export function useUndoKit(ws: string, kit: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<KitUndone>(`${base(ws)}/${encodeURIComponent(kit)}/undo`, {}),
        onSuccess: (result) => refresh(qc, ws, kit, result.preview),
    });
}
