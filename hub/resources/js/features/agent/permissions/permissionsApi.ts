import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { keys, wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { ActionMode, ActionsResponse, AgentAction } from '../actions';
import { actionKeys } from '../actionsApi';
import { agentKeys } from '../api';
import type { PermissionsResponse } from './permissions';

/* El permiso de lo que hace el agente (0.90.0): `agent/permissions` (docs/diseno/conexiones-abiertas.md §5). */

export const permissionKeys = {
    list: (ws: string) => [...agentKeys.all(ws), 'permissions'] as const,
};

export function usePermissions(ws: string, enabled = true) {
    return useQuery({
        queryKey: permissionKeys.list(ws),
        enabled,
        queryFn: ({ signal }) => api.get<PermissionsResponse>(`${wsPath(ws)}/agent/permissions`, signal),
    });
}

/**
 * Cambia uno en el momento: una acción (`aga_…`) o algo que el agente ya sabía hacer. `understood`: ya leyó qué significa «La usa sola».
 * `limit`: hasta cuánto puede cotizar sin que el equipo la vea (0.92.0). `when`: cuándo abre un caso (0.93.0); vacío, el de siempre.
 * El cupón y los cobros son el mismo ajuste que se ve en Habilidades y en Cobros, así que esas pantallas también se ponen al día.
 */
export function useSetPermission(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ what, mode, understood, limit, when }: { what: string; mode: ActionMode; understood?: boolean; limit?: string; when?: string }) =>
            api.put<PermissionsResponse & { action?: AgentAction }>(`${wsPath(ws)}/agent/permissions/${what}`, { mode, ...(understood ? { understood: true } : {}), ...(limit !== undefined ? { limit } : {}), ...(when !== undefined ? { when } : {}) }),
        onSuccess: ({ action, ...list }, { what }) => {
            qc.setQueryData<PermissionsResponse>(permissionKeys.list(ws), list);
            // Con el agente abriendo casos, «Casos» sale en el menú (0.93.0).
            if (what === 'open_case') void qc.invalidateQueries({ queryKey: keys.me });
            if (action) {
                qc.setQueryData<ActionsResponse>(actionKeys.list(ws), (prev) => (prev ? { ...prev, actions: prev.actions.map((a) => (a.id === action.id ? action : a)) } : prev));
                void qc.invalidateQueries({ queryKey: actionKeys.list(ws) });
                // La herramienta de otra app se ve en la suya (`apps/appsApi.ts`).
                void qc.invalidateQueries({ queryKey: [...agentKeys.all(ws), 'apps'] });
            } else {
                void qc.invalidateQueries({ queryKey: agentKeys.settings(ws) });
                void qc.invalidateQueries({ queryKey: [...agentKeys.all(ws), 'agents'] });
            }
            void qc.invalidateQueries({ queryKey: [...agentKeys.all(ws), 'config'] });
            void qc.invalidateQueries({ queryKey: [...agentKeys.all(ws), 'procedures'] });
        },
    });
}
