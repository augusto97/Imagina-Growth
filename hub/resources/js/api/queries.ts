import { keepPreviousData, queryOptions, useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query';
import { api, isApiError } from '@/lib/api';
import { claimTab } from '@/lib/tabMemory';
import type { ContactRow, InvitationPreview, Me, MembersResponse, Overview, Paginated, Site, SiteShowResponse, Workspace } from './types';

export const keys = {
    me: ['me'] as const,
    workspace: (ws: string) => ['ws', ws] as const,
    overview: (ws: string) => ['ws', ws, 'overview'] as const,
    sites: (ws: string) => ['ws', ws, 'sites'] as const,
    site: (ws: string, site: string) => ['ws', ws, 'sites', site] as const,
    members: (ws: string) => ['ws', ws, 'members'] as const,
    contacts: (ws: string, q: string, page: number) => ['ws', ws, 'contacts', q, page] as const,
    invitation: (token: string) => ['invitation', token] as const,
};

const w = (ws: string) => `/api/w/${encodeURIComponent(ws)}`;

/** La persona con sesión. null si no hay sesión (401). */
export const meQuery = queryOptions({
    queryKey: keys.me,
    queryFn: async ({ signal }): Promise<Me | null> => {
        try {
            const me = await api.get<Me>('/api/me', signal);
            // Lo que otra persona dejó escribiendo en esta pestaña no lo ve quien entra después (0.84.0).
            claimTab(me.user.id);
            return me;
        } catch (error) {
            if (isApiError(error, 'unauthenticated')) {
                return null;
            }
            throw error;
        }
    },
    staleTime: 30_000,
});

export function useMe() {
    return useQuery(meQuery);
}

/*
 * Después de entrar (contraseña, verificación en dos pasos o registro), antes de cambiar de pantalla. Con la sesión
 * vencida, la memoria guarda «sin sesión» y lo de antes: se borra lo de antes y la persona se pide ya, así la pantalla
 * a la que se va no ve el «sin sesión» viejo y devuelve al ingreso (0.69.6: el login no avanzaba en la app instalada
 * hasta cerrarla). null si el servidor sigue sin sesión; un error se queda en la consulta y `RequireAuth` lo muestra.
 */
export async function startSession(qc: QueryClient): Promise<Me | null | undefined> {
    qc.removeQueries({ predicate: (query) => query.queryKey[0] !== keys.me[0] });
    try {
        return await qc.query({ ...meQuery, staleTime: 0 });
    } catch {
        return undefined;
    }
}

/** El resumen del espacio de trabajo (Inicio y Clientes); también para precargar al pasar el puntero por el menú. */
export function overviewQuery(ws: string) {
    return queryOptions({ queryKey: keys.overview(ws), queryFn: ({ signal }) => api.get<Overview>(`${w(ws)}/overview`, signal) });
}

export function useOverview(ws: string) {
    return useQuery(overviewQuery(ws));
}

export function useSites(ws: string, enabled = true) {
    return useQuery({
        queryKey: keys.sites(ws),
        queryFn: async ({ signal }) => (await api.get<{ sites: Site[] }>(`${w(ws)}/sites`, signal)).sites,
        enabled,
    });
}

export function useSite(ws: string, site: string) {
    return useQuery({
        queryKey: keys.site(ws, site),
        queryFn: ({ signal }) => api.get<SiteShowResponse>(`${w(ws)}/sites/${encodeURIComponent(site)}`, signal),
        // Mientras corre la importación, el progreso se refresca solo; y mientras falta ver el código en una web (0.95.0), la espera también.
        refetchInterval: (query) => {
            const site = query.state.data?.site;
            const line = site?.web?.line.state;
            if (line === 'pending' || line === 'gone' || line === 'blocked') return 5000;
            return site?.backfill?.status === 'running' || site?.backfill?.status === 'queued' ? 4000 : false;
        },
    });
}

export function useMembers(ws: string) {
    return useQuery({ queryKey: keys.members(ws), queryFn: ({ signal }) => api.get<MembersResponse>(`${w(ws)}/members`, signal) });
}

export function useContacts(ws: string, q: string, page: number) {
    return useQuery({
        queryKey: keys.contacts(ws, q, page),
        queryFn: ({ signal }) => {
            const params = new URLSearchParams({ page: String(page) });
            if (q !== '') {
                params.set('q', q);
            }
            return api.get<Paginated<ContactRow>>(`${w(ws)}/contacts?${params.toString()}`, signal);
        },
        placeholderData: keepPreviousData,
    });
}

export function useInvitation(token: string) {
    return useQuery({
        queryKey: keys.invitation(token),
        queryFn: ({ signal }) => api.get<InvitationPreview>(`/api/invitations/${encodeURIComponent(token)}`, signal),
        retry: false,
    });
}

export function useUpdateWorkspace(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (data: Partial<Workspace>) => api.patch<Workspace>(w(ws), data),
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: keys.me });
            void qc.invalidateQueries({ queryKey: keys.workspace(ws) });
        },
    });
}

export const wsPath = w;
