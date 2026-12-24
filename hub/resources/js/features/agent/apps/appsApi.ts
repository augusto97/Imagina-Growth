import { type QueryClient, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { actionKeys } from '../actionsApi';
import { agentKeys } from '../api';
import type { AgentAppDetail, AppNeeds, AppService, AppsLimits, AppsResponse, ToolPayload } from './apps';

/* Las apps conectadas (0.90.0): `agent/apps…`. El enlace y la clave se mandan y no vuelven nunca: aquí no se guardan ni se leen. */

export const appKeys = {
    list: (ws: string) => [...agentKeys.all(ws), 'apps'] as const,
    one: (ws: string, id: string) => [...agentKeys.all(ws), 'apps', id] as const,
};

const base = (ws: string) => `${wsPath(ws)}/agent/apps`;

function normalize(data: Partial<AppsResponse> | null | undefined): AppsResponse {
    const apps = Array.isArray(data?.apps) ? data.apps : [];
    return {
        apps,
        limits: { apps: data?.limits?.apps ?? 10, connected: data?.limits?.connected ?? apps.length, tools: data?.limits?.tools ?? 15, on: data?.limits?.on ?? apps.reduce((n, a) => n + a.on, 0) },
        loose: data?.loose === true,
    };
}

export function useAgentApps(ws: string) {
    return useQuery({ queryKey: appKeys.list(ws), queryFn: async ({ signal }) => normalize(await api.get<Partial<AppsResponse>>(base(ws), signal)) });
}

/** Una, con todo lo que sabe hacer. */
export function useAgentApp(ws: string, id: string) {
    return useQuery({ queryKey: appKeys.one(ws, id), queryFn: async ({ signal }) => (await api.get<{ app: AgentAppDetail }>(`${base(ws)}/${id}`, signal)).app });
}

/** Lo que se prende aquí es una acción del agente: cambian la lista de acciones, lo que falta publicar y los procedimientos. */
function changed(qc: QueryClient, ws: string) {
    void qc.invalidateQueries({ queryKey: appKeys.list(ws), exact: true });
    void qc.invalidateQueries({ queryKey: actionKeys.list(ws) });
    void qc.invalidateQueries({ queryKey: [...agentKeys.all(ws), 'config'] });
    void qc.invalidateQueries({ queryKey: [...agentKeys.all(ws), 'procedures'] });
}

/** Cómo quedó la app: se ve ya, sin volver a pedirla. */
function useKeep(ws: string) {
    const qc = useQueryClient();
    return (app: AgentAppDetail | undefined) => {
        if (app) qc.setQueryData(appKeys.one(ws, app.id), app);
        changed(qc, ws);
    };
}

export interface ConnectPayload {
    service?: AppService;
    link?: string;
    key?: string;
    header?: string;
}

export type ConnectResult = { app: AgentAppDetail } | AppNeeds;
export const isConnected = (r: ConnectResult): r is { app: AgentAppDetail } => 'app' in r;

export function useConnectApp(ws: string) {
    const keep = useKeep(ws);
    return useMutation({
        mutationFn: (payload: ConnectPayload) => api.post<ConnectResult>(base(ws), payload),
        onSuccess: (r) => (isConnected(r) ? keep(r.app) : undefined),
    });
}

/** Cambiarle el nombre, o el enlace y la clave si ya no dejan entrar. */
export function useUpdateApp(ws: string, id: string) {
    const keep = useKeep(ws);
    return useMutation({
        mutationFn: (payload: { name: string } | ConnectPayload) => api.put<ConnectResult>(`${base(ws)}/${id}`, payload),
        onSuccess: (r) => (isConnected(r) ? keep(r.app) : undefined),
    });
}

/** Lo que se espera a que se abra la otra página antes de soltar el botón. */
const OPENS_MS = 10_000;

/**
 * Entrar con la cuenta: a una nueva, o volver a entrar a la que ya está (`id`). Se sale a la pantalla de esa app y el botón sigue ocupado mientras
 * se abre. Se suelta si la persona vuelve con «Atrás», o si se quedó: el navegador le preguntó por algo sin guardar en el agente.
 */
export function useAppLogin(ws: string) {
    const [leaving, setLeaving] = useState(false);
    useEffect(() => {
        if (!leaving) return;
        const stayed = () => setLeaving(false);
        const wait = window.setTimeout(stayed, OPENS_MS);
        window.addEventListener('pageshow', stayed);
        return () => {
            window.clearTimeout(wait);
            window.removeEventListener('pageshow', stayed);
        };
    }, [leaving]);
    const ask = useMutation({
        mutationFn: ({ id, ...payload }: { id?: string } & Pick<ConnectPayload, 'service' | 'link'>) => api.post<{ url: string }>(id ? `${base(ws)}/${id}/login` : `${base(ws)}/login`, payload),
        onSuccess: ({ url }) => {
            setLeaving(true);
            window.location.assign(url);
        },
    });
    return { go: ask.mutateAsync, busy: ask.isPending || leaving, error: ask.error, reset: ask.reset };
}

export function useCheckApp(ws: string, id: string) {
    const keep = useKeep(ws);
    return useMutation({ mutationFn: () => api.post<{ ok: boolean; app: AgentAppDetail }>(`${base(ws)}/${id}/check`), onSuccess: (r) => keep(r.app) });
}

/** Prender una con su configuración, o apagarla. */
export function useSetTool(ws: string, id: string) {
    const keep = useKeep(ws);
    return useMutation({
        mutationFn: (payload: ToolPayload | { tool: string; on: false }) => api.put<{ app: AgentAppDetail; limits: AppsLimits }>(`${base(ws)}/${id}/tools`, payload),
        onSuccess: (r) => keep(r.app),
    });
}

/** Quitar una que la app ya no tiene: su historial queda. */
export function useRemoveTool(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (action: string) => api.delete<unknown>(`${wsPath(ws)}/agent/actions/${action}`),
        onSuccess: async () => {
            changed(qc, ws);
            await qc.invalidateQueries({ queryKey: appKeys.one(ws, id) });
        },
    });
}

export function useDisconnectApp(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.delete<unknown>(`${base(ws)}/${id}`),
        onSuccess: () => {
            qc.removeQueries({ queryKey: appKeys.one(ws, id) });
            changed(qc, ws);
        },
    });
}
