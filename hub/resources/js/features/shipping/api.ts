import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/*
 * Envíos (0.49.0): los ajustes (`settings.shipping`) y las cifras de 30 días (`GET shipping`). La lógica pura de la tarjeta
 * de Conexiones está en `shipping.ts`.
 */

export type CompletedMeans = 'none' | 'shipped' | 'delivered';

export type ShipmentState = 'created' | 'shipped' | 'in_transit' | 'out_for_delivery' | 'delivered' | 'exception' | 'returned' | 'canceled';

export interface ShippingData {
    settings: { completed_means: CompletedMeans };
    options: { completed_means: CompletedMeans[] };
    stats: { days: number; total: number; by_status: Record<ShipmentState, number>; notified: number; unmatched: number; by_source: { store: number; status: number } };
    flow: { id: string; status: 'active' | 'paused' | 'draft' } | null;
    plugin: { version: string; old_sites: { id: string; name: string; plugin_version: string | null }[] };
}

export const shippingKey = (ws: string) => ['ws', ws, 'shipping'] as const;

export function useShipping(ws: string, enabled = true) {
    return useQuery({
        queryKey: shippingKey(ws),
        queryFn: ({ signal }) => api.get<{ data: ShippingData }>(`${wsPath(ws)}/shipping`, signal).then((r) => r.data),
        enabled,
    });
}

/** PUT shipping/settings {completed_means} */
export function useSaveShipping(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: { completed_means: CompletedMeans }) => api.put<{ data: ShippingData }>(`${wsPath(ws)}/shipping/settings`, body).then((r) => r.data),
        onSuccess: (data) => qc.setQueryData(shippingKey(ws), data),
    });
}
