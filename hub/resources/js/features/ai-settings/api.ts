import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { AiProvider, AiSettingsData, ModelsDraft } from './logic';
import { modelsBody } from './logic';
import type { AiPricesData, PriceDraft, PricedProvider } from './usage';
import { priceBody } from './usage';

/*
 * Ajustes → IA (0.70.0): `GET ai/settings`, `POST ai/keys`, `POST ai/keys/{proveedor}/check`,
 * `DELETE ai/keys/{proveedor}` y `PUT ai/models` (`AiSettingsController` en el hub). Cada respuesta trae la pantalla
 * completa, así que se guarda en la caché tal cual.
 */

export const aiSettingsKey = (ws: string) => ['ws', ws, 'ai-settings'] as const;

export function useAiSettings(ws: string) {
    return useQuery({
        queryKey: aiSettingsKey(ws),
        queryFn: ({ signal }) => api.get<AiSettingsData>(`${wsPath(ws)}/ai/settings`, signal),
    });
}

function useSettingsMutation<I, R extends AiSettingsData = AiSettingsData>(ws: string, call: (input: I) => Promise<R>) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: call,
        onSuccess: (data: R) => {
            qc.setQueryData<AiSettingsData>(aiSettingsKey(ws), data);
            // Lo que muestra si la IA responde (el agente, Pregúntale, el consumo) cambia con la clave y los modelos.
            void qc.invalidateQueries({ queryKey: ['ws', ws], predicate: (q) => q.queryKey[2] !== 'ai-settings' });
        },
    });
}

export function useConnectAiKey(ws: string) {
    return useSettingsMutation(ws, (input: { provider: AiProvider; key: string }) => api.post<AiSettingsData>(`${wsPath(ws)}/ai/keys`, input));
}

export function useCheckAiKey(ws: string) {
    return useSettingsMutation(ws, (provider: AiProvider) => api.post<AiSettingsData & { ok: boolean; message: string }>(`${wsPath(ws)}/ai/keys/${provider}/check`, {}));
}

export function useDisconnectAiKey(ws: string) {
    return useSettingsMutation(ws, (provider: AiProvider) => api.delete<AiSettingsData>(`${wsPath(ws)}/ai/keys/${provider}`));
}

export function useSaveAiModels(ws: string) {
    return useSettingsMutation(ws, (draft: ModelsDraft) => api.put<AiSettingsData>(`${wsPath(ws)}/ai/models`, modelsBody(draft)));
}

/** El tope mensual de la clave propia (0.78.0); null lo quita. */
export function useSaveOwnBudget(ws: string) {
    return useSettingsMutation(ws, (monthly_usd: number | null) => api.put<AiSettingsData>(`${wsPath(ws)}/ai/budget`, { monthly_usd }));
}

/*
 * Precios de los modelos (0.71.0): `GET ai/prices` (la lista para la calculadora y los precios propios), `PUT ai/prices`
 * y `DELETE ai/prices?provider=&model=` (`AiPricesController`). Guardar o quitar un precio recalcula lo del mes de ese
 * modelo, así que también se vuelve a pedir «Consumo».
 */

export const aiPricesKey = (ws: string) => ['ws', ws, 'ai-prices'] as const;

export function useAiPrices(ws: string, enabled = true) {
    return useQuery({
        queryKey: aiPricesKey(ws),
        queryFn: ({ signal }) => api.get<AiPricesData>(`${wsPath(ws)}/ai/prices`, signal),
        enabled,
    });
}

function usePriceMutation<I>(ws: string, call: (input: I) => Promise<AiPricesData>) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: call,
        onSuccess: (data: AiPricesData) => {
            qc.setQueryData<AiPricesData>(aiPricesKey(ws), data);
            void qc.invalidateQueries({ queryKey: ['consumption', ws] });
        },
    });
}

export function useSaveAiPrice(ws: string) {
    return usePriceMutation(ws, (draft: PriceDraft) => api.put<AiPricesData>(`${wsPath(ws)}/ai/prices`, priceBody(draft)));
}

export function useRemoveAiPrice(ws: string) {
    return usePriceMutation(ws, (input: { provider: PricedProvider; model: string }) =>
        api.delete<AiPricesData>(`${wsPath(ws)}/ai/prices?${new URLSearchParams({ provider: input.provider, model: input.model }).toString()}`),
    );
}
