import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { keys, wsPath } from '@/api/queries';
import type { AddressAnswer, Site, SiteDetail, SiteShowResponse } from '@/api/types';
import { api } from '@/lib/api';

/* Direcciones y ventas de un sitio (0.84.0, docs/api-connector.md §4.3): qué es otra dirección y qué cuenta de un sitio que se quita. */

export type SalesChoice = 'keep' | 'repeated' | 'all';

export interface SiteSales {
    orders: number;
    /** Pedidos que también están en otro sitio (el mismo número, valor, moneda y fecha). */
    repeated: number;
    repeated_in: string | null;
    excluded: 'repeated' | 'all' | null;
    excluded_orders: number;
}

export type RemovedSite = Pick<Site, 'id' | 'host' | 'name'> & { removed_at: string | null; sales: SiteSales };

const sitePath = (ws: string, site: string) => `${wsPath(ws)}/sites/${site}`;
const salesKey = (ws: string, site: string) => [...keys.site(ws, site), 'sales'] as const;
const removedKey = (ws: string) => [...keys.sites(ws), 'removed'] as const;

export function useAnswerAddress(ws: string, site: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ address, answer }: { address: string; answer: AddressAnswer }) => api.put<{ site: SiteDetail }>(`${sitePath(ws, site)}/addresses/${address}`, { answer }),
        onSuccess: (res) => {
            qc.setQueryData<SiteShowResponse>(keys.site(ws, site), (old) => (old ? { ...old, site: res.site } : old));
            void qc.invalidateQueries({ queryKey: keys.sites(ws) });
        },
    });
}

export function useSiteSales(ws: string, site: string, enabled: boolean) {
    return useQuery({
        queryKey: salesKey(ws, site),
        queryFn: async ({ signal }) => (await api.get<{ sales: SiteSales }>(`${sitePath(ws, site)}/sales`, signal)).sales,
        enabled,
        retry: false,
    });
}

export function useRemovedSites(ws: string) {
    return useQuery({
        queryKey: removedKey(ws),
        queryFn: async ({ signal }) => (await api.get<{ sites: RemovedSite[] }>(`${wsPath(ws)}/sites/removed`, signal)).sites,
    });
}

export function useSaveSales(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ site, sales }: { site: string; sales: SalesChoice }) => api.put<{ sales: SiteSales }>(`${sitePath(ws, site)}/sales`, { sales }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: removedKey(ws) }),
    });
}
