import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { PushOverview, PushSettings } from './push';

/* «Avisos del navegador» (0.57.0): `GET|PUT /api/w/{ws}/onsite/push` (`Messaging\Push\Http\PushSettingsController`). */

export const pushKeys = {
    overview: (ws: string) => ['ws', ws, 'onsite', 'push'] as const,
};

const path = (ws: string) => `${wsPath(ws)}/onsite/push`;

export function usePushOverview(ws: string) {
    return useQuery({
        queryKey: pushKeys.overview(ws),
        queryFn: ({ signal }) => api.get<PushOverview>(path(ws), signal),
    });
}

/** Guarda los ajustes; la respuesta es la misma de `GET` y queda en la caché. */
export function useSavePushSettings(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (input: PushSettings) => api.put<PushOverview>(path(ws), input),
        onSuccess: (data) => {
            qc.setQueryData(pushKeys.overview(ws), data);
            // «Avísame» ofrece el canal del navegador según este interruptor.
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'onsite-commerce', 'watches'] });
        },
    });
}
