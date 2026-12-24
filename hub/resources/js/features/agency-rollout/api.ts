import { type QueryClient, queryOptions, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { CarryAnswer, CarryKind, ChangedPart, ClientDetail, ClientPiece, Rollout, RolloutAction, RolloutTableData, TemplateHead, TemplateKind } from './types';

/* Rutas en hub/routes/api/agency.php («Llevar a mis clientes», 0.94.0). */

const base = (ws: string) => `${wsPath(ws)}/agency`;
const template = (ws: string, id: string) => `${base(ws)}/templates/${encodeURIComponent(id)}`;

/** Todo lo de aquí cuelga de `['ws', ws, 'agency', 'rollout']`: después de llevar, publicar o deshacer se vuelve a leer. */
export const rolloutKeys = {
    all: (ws: string) => ['ws', ws, 'agency', 'rollout'] as const,
    table: (ws: string, id: string) => ['ws', ws, 'agency', 'rollout', 'table', id] as const,
    detail: (ws: string, id: string, client: string, unit: string) => ['ws', ws, 'agency', 'rollout', 'detail', id, client, unit] as const,
    improvement: (ws: string, id: string) => ['ws', ws, 'agency', 'rollout', 'improvement', id] as const,
    one: (ws: string, id: string) => ['ws', ws, 'agency', 'rollout', 'one', id] as const,
    outdated: (ws: string) => ['ws', ws, 'agency', 'rollout', 'outdated'] as const,
    pieces: (ws: string, client: string) => ['ws', ws, 'agency', 'rollout', 'pieces', client] as const,
    carry: (ws: string, from: string, kind: string, id: string) => ['ws', ws, 'agency', 'rollout', 'carry', from, kind, id] as const,
};

/** Menos el avance de un envío: se pide solo mientras corre y su respuesta ya viene en lo que se acaba de hacer. */
const refresh = (qc: QueryClient, ws: string) =>
    Promise.all([
        qc.invalidateQueries({ queryKey: rolloutKeys.all(ws), predicate: (q) => q.queryKey[4] !== 'one' }),
        qc.invalidateQueries({ queryKey: ['ws', ws, 'agency', 'templates'] }),
        qc.invalidateQueries({ queryKey: ['ws', ws, 'agency', 'kits'] }),
    ]);

/** La tabla antes de tocar nada. Mientras falten clientes por comparar se vuelve a pedir: cada vuelta sigue donde quedó la anterior. */
export function useRolloutTable(ws: string, id: string) {
    return useQuery({
        queryKey: rolloutKeys.table(ws, id),
        queryFn: ({ signal }) => api.get<RolloutTableData>(`${template(ws, id)}/clients`, signal),
        refetchInterval: (q) => (q.state.data?.checking ? 1500 : false),
    });
}

/** Un cliente mirado de cerca: lo que cambió, lo que trae la nueva y cómo quedaría. */
export const detailQuery = (ws: string, id: string, client: string, unit: string) =>
    queryOptions({
        queryKey: rolloutKeys.detail(ws, id, client, unit),
        queryFn: ({ signal }) => api.get<ClientDetail>(`${template(ws, id)}/clients/${encodeURIComponent(client)}?unit=${encodeURIComponent(unit)}`, signal),
        // Compararla de nuevo cuesta: vale mientras se decide.
        staleTime: 60_000,
    });

export const useClientDetail = (ws: string, id: string, client: string, unit: string, enabled = true) => useQuery({ ...detailQuery(ws, id, client, unit), enabled });

/** ¿El cliente de donde salió tiene algo que la plantilla todavía no? */
export function useImprovement(ws: string, id: string) {
    return useQuery({
        queryKey: rolloutKeys.improvement(ws, id),
        queryFn: ({ signal }) => api.get<{ improvement: { client: { id: string; name: string }; rows: ChangedPart[] } | null }>(`${template(ws, id)}/improvement`, signal),
    });
}

export function useSaveImprovement(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (from: { source_workspace?: string; id?: string } = {}) => api.post<{ template: TemplateHead }>(`${template(ws, id)}/versions`, from),
        onSuccess: () => refresh(qc, ws),
    });
}

export function useStartRollout(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: { publish: boolean; clients: { id: string; unit: string; action: RolloutAction }[] }) => api.post<{ rollout: Rollout }>(`${template(ws, id)}/rollouts`, body),
        onSuccess: ({ rollout }) => {
            qc.setQueryData(rolloutKeys.one(ws, rollout.id), { rollout });
            return refresh(qc, ws);
        },
    });
}

/** Cómo va un envío: cada dos segundos mientras corre. Al terminar se vuelve a leer la tabla. */
export function useRollout(ws: string, id: string | null) {
    const qc = useQueryClient();
    return useQuery({
        queryKey: rolloutKeys.one(ws, id ?? ''),
        queryFn: async ({ signal }) => {
            const was = qc.getQueryData<{ rollout: Rollout }>(rolloutKeys.one(ws, id ?? ''));
            const now = await api.get<{ rollout: Rollout }>(`${base(ws)}/rollouts/${encodeURIComponent(id ?? '')}`, signal);
            if (was?.rollout.busy && !now.rollout.busy) {
                void refresh(qc, ws);
            }
            return now;
        },
        enabled: id !== null,
        refetchInterval: (q) => (q.state.data?.rollout.busy ? 2000 : false),
    });
}

export type RolloutVerb = 'publish' | 'retry' | 'undo';

/** Publicarla, intentar otra vez o deshacerla, en todos o en los clientes que se digan. */
export function useRolloutAct(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (v: { rollout: string; verb: RolloutVerb; clients?: string[]; force?: boolean }) =>
            api.post<{ queued: number; rollout: Rollout }>(`${base(ws)}/rollouts/${encodeURIComponent(v.rollout)}/${v.verb}`, {
                ...(v.clients ? { clients: v.clients } : {}),
                ...(v.force ? { force: true } : {}),
            }),
        onSuccess: ({ rollout }) => {
            qc.setQueryData(rolloutKeys.one(ws, rollout.id), { rollout });
            return refresh(qc, ws);
        },
    });
}

/** Las copias de antes que son esta misma pieza. */
export function useJoinCopies(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (clients: { id: string; unit: string; piece: string }[]) =>
            api.post<{ joined: number; left: number; failed: { id: string; name: string; error: string }[] }>(`${template(ws, id)}/join`, { clients }),
        onSuccess: () => refresh(qc, ws),
    });
}

/** «Que siga por su lado» y unirlo de nuevo. */
export function useSide(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (v: { template: string; client: string; unit?: string; away: boolean }) =>
            api.post(`${template(ws, v.template)}/clients/${encodeURIComponent(v.client)}/${v.away ? 'detach' : 'attach'}`, v.unit === undefined ? {} : { unit: v.unit }),
        onSuccess: () => refresh(qc, ws),
    });
}

/** A cuántos clientes les falta la última versión de cada plantilla. */
export function useOutdated(ws: string) {
    return useQuery({
        queryKey: rolloutKeys.outdated(ws),
        queryFn: ({ signal }) => api.get<{ templates: { id: string; name: string; kind: TemplateKind; version: number; clients: number }[] }>(`${base(ws)}/rollouts/outdated`, signal),
    });
}

/** Lo que un cliente tiene de la agencia. */
export function useClientPieces(ws: string, client: string | null) {
    return useQuery({
        queryKey: rolloutKeys.pieces(ws, client ?? ''),
        queryFn: ({ signal }) => api.get<{ pieces: ClientPiece[] }>(`${base(ws)}/clients/${encodeURIComponent(client ?? '')}/pieces`, signal),
        enabled: client !== null,
    });
}

const askPiece = (ws: string, workspace: string, kind: string, id: string, signal?: AbortSignal) =>
    api.get<CarryAnswer>(`${base(ws)}/pieces?workspace=${encodeURIComponent(workspace)}&kind=${encodeURIComponent(kind)}&id=${encodeURIComponent(id)}`, signal);

/** De qué plantilla es una pieza de un cliente y si tiene algo nuevo. `rev` cambia al guardarla: se vuelve a preguntar. */
export function useCarry(ws: string, { workspace, kind, id }: { workspace: string; kind: string; id: string }, rev: string, enabled: boolean) {
    return useQuery({
        queryKey: [...rolloutKeys.carry(ws, workspace, kind, id), rev],
        queryFn: ({ signal }) => askPiece(ws, workspace, kind, id, signal),
        enabled: enabled && workspace !== '' && id !== '',
        retry: false,
    });
}

/** Deja una pieza de este negocio en las plantillas de la agencia y dice en cuál: si ya estaba y cambió, como una mejora; si no estaba, como una nueva. */
export function useShelve(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ kind, id }: { kind: CarryKind; id: string }) => {
            const [known] = (await askPiece(ws, ws, kind, id)).templates;
            if (known && !known.news) {
                return known.id;
            }
            const saved = known
                ? await api.post<{ template: { id: string } }>(`${template(ws, known.id)}/versions`, { source_workspace: ws, id })
                : await api.post<{ template: { id: string } }>(`${base(ws)}/templates`, { source_workspace: ws, kind, id });
            return saved.template.id;
        },
        onSuccess: () => refresh(qc, ws),
    });
}
