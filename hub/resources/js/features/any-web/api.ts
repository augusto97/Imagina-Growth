import { useMutation, useQueryClient } from '@tanstack/react-query';
import { keys, wsPath } from '@/api/queries';
import type { SiteDetail, SitePlatform, SiteShowResponse } from '@/api/types';
import { api, isApiError } from '@/lib/api';
import type { WebCheck, WebConnected, WebLook, WebVia } from './types';

/* Conectar una web que no es de WordPress (0.95.0): `sites/web…` (App\Domain\Sites\Http\WebSiteController). */

const base = (ws: string) => `${wsPath(ws)}/sites`;
const web = (ws: string, site: string) => `${base(ws)}/${encodeURIComponent(site)}/web`;

/** Deja en la pantalla lo que respondió el servidor y refresca donde también se ve: la lista, el menú, el Inicio y la bienvenida. */
function useKeep(ws: string) {
    const qc = useQueryClient();
    return (site: SiteDetail) => {
        qc.setQueryData<SiteShowResponse>(keys.site(ws, site.id), (old) => ({ reconciliation: null, rejections: [], events_24h: [], ...old, site }));
        void qc.invalidateQueries({ queryKey: keys.sites(ws), exact: true });
    };
}

/** La web empezó a funcionar o dejó de estar: el menú, el Inicio y la bienvenida cambian. */
export function useRefreshAround(ws: string) {
    const qc = useQueryClient();
    return () => {
        void qc.invalidateQueries({ queryKey: keys.sites(ws), exact: true });
        void qc.invalidateQueries({ queryKey: keys.me });
        void qc.invalidateQueries({ queryKey: ['ws', ws, 'home'] });
        void qc.invalidateQueries({ queryKey: ['ws', ws, 'onboarding'] });
    };
}

/** Con qué está hecha y si ya estaba en el negocio. No conecta nada. */
export function useLook(ws: string) {
    return useMutation({ mutationFn: (address: string) => api.post<{ web: WebLook }>(`${base(ws)}/web/look`, { address }).then((r) => r.web) });
}

export function useConnectWeb(ws: string) {
    const keep = useKeep(ws);
    return useMutation({
        mutationFn: async (data: { address: string; platform: SitePlatform }) => {
            const connected = await api.post<WebConnected>(`${base(ws)}/web`, data);
            // Ya la estaba conectando y ahora dijo que está hecha con otra cosa: vale lo de ahora.
            if (connected.what !== 'known' || connected.site.install !== 'script' || connected.site.platform === data.platform) return connected;
            return { ...connected, site: (await api.put<{ site: SiteDetail }>(web(ws, connected.site.id), { platform: data.platform })).site };
        },
        onSuccess: ({ site }) => keep(site),
    });
}

/** Con qué está hecha, o si el código va con Google Tag Manager. */
export function useChangeWeb(ws: string, site: string) {
    const keep = useKeep(ws);
    return useMutation({ mutationFn: (data: { platform?: SitePlatform; via?: WebVia }) => api.put<{ site: SiteDetail }>(web(ws, site), data), onSuccess: (r) => keep(r.site) });
}

/** «Ya lo pegué». */
export function useCheckWeb(ws: string, site: string) {
    const keep = useKeep(ws);
    return useMutation({ mutationFn: () => api.post<{ check: WebCheck; site: SiteDetail }>(`${web(ws, site)}/check`), onSuccess: (r) => keep(r.site) });
}

/** El enlace con los pasos para quien maneja la web: crearlo (anula el anterior) o anularlo. */
export function useInstallLink(ws: string, site: string) {
    const keep = useKeep(ws);
    const create = useMutation({ mutationFn: () => api.post<{ site: SiteDetail }>(`${web(ws, site)}/link`), onSuccess: (r) => keep(r.site) });
    const revoke = useMutation({ mutationFn: () => api.delete<{ site: SiteDetail }>(`${web(ws, site)}/link`), onSuccess: (r) => keep(r.site) });
    return { create, revoke };
}

/** `yes`: también es mía; `main`: me cambié a esa; `no`: no es mía y no se vuelve a preguntar. */
export type AddressReply = 'yes' | 'no' | 'main';

export function useWebAddresses(ws: string, site: string) {
    const keep = useKeep(ws);
    const add = useMutation({ mutationFn: (data: { address: string; main?: boolean }) => api.post<{ site: SiteDetail }>(`${web(ws, site)}/addresses`, data), onSuccess: (r) => keep(r.site) });
    const answer = useMutation({
        mutationFn: ({ id, reply }: { id: string; reply: AddressReply }) => api.put<{ site: SiteDetail }>(`${web(ws, site)}/addresses/${encodeURIComponent(id)}`, { answer: reply }),
        onSuccess: (r) => keep(r.site),
    });
    const remove = useMutation({ mutationFn: (id: string) => api.delete<{ site: SiteDetail }>(`${web(ws, site)}/addresses/${encodeURIComponent(id)}`), onSuccess: (r) => keep(r.site) });
    return { add, answer, remove };
}

/** Lo que dice el servidor, o el texto de siempre. */
export function said(error: unknown, fallback: string): string {
    return isApiError(error) && error.message !== '' ? (Object.values(error.fieldErrors)[0] ?? error.message) : fallback;
}
