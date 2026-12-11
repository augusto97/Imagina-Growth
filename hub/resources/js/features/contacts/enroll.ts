import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/** Lo que hace falta de una automatización de `GET flows` (sin importar la pantalla de Automatizaciones ni sus textos). */
export interface EnrollFlow {
    id: string;
    name: string;
    status: string;
    trigger: { type: string };
}

/** GET flows (la misma clave de caché que la pantalla de Automatizaciones). */
export function useEnrollFlows(ws: string) {
    return useQuery({
        queryKey: ['ws', ws, 'flows'] as const,
        queryFn: ({ signal }) => api.get<{ data: EnrollFlow[] }>(`${wsPath(ws)}/flows`, signal),
    });
}

/** Cuántas personas se inscriben de una vez (lo que acepta `POST flows/{flow}/enroll`). */
export const ENROLL_MAX = 1000;

/**
 * «Agregar a una automatización» (K11): solo las activas (el hub no inscribe en una pausada ni en un borrador), primero
 * las de entrada manual —las que esperan que alguien las agregue— y luego por nombre.
 */
export function enrollableFlows<T extends EnrollFlow>(flows: readonly T[]): T[] {
    return flows
        .filter((f) => f.status === 'active')
        .sort((a, b) => Number(b.trigger.type === 'manual') - Number(a.trigger.type === 'manual') || a.name.localeCompare(b.name));
}

/** ¿Se puede inscribir esta selección? Las elegidas una por una, de 1 a `ENROLL_MAX` (no «todas las que cumplen»). */
export function canEnroll(ids: readonly string[], all: boolean): boolean {
    return !all && ids.length > 0 && ids.length <= ENROLL_MAX;
}

/** POST flows/{flow}/enroll {contact_ids}: responde cuántas entraron (la reentrada y las exclusiones dejan fuera a otras). */
export function useEnrollContacts(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ flowId, contactIds }: { flowId: string; contactIds: string[] }) =>
            api.post<{ entered: number }>(`${wsPath(ws)}/flows/${encodeURIComponent(flowId)}/enroll`, { contact_ids: contactIds }),
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'flows'] });
        },
    });
}
