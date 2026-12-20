import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { AiProvider, AiSettingsData, ModelsDraft } from './logic';
import { modelsBody } from './logic';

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
