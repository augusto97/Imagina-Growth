import { useMutation, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { leadKeys } from '@/features/leads/api';
import type { Stage } from '@/features/leads/types';
import { inboxKeys } from './api';
import type { PanelLead } from './types';

/*
 * El embudo desde el chat (0.41.0, modulos.md M11 y M18): «Agregar al embudo» crea el lead de la persona del chat
 * (`POST inbox/conversations/{id}/lead`) y la etapa se cambia ahí mismo, con lo mismo que Leads (`useStageMove`).
 */

/** Las etapas para elegir en el chat; sin etapas (un hub anterior) no se ofrece cambiarla. */
export function stageOptions(lead: Pick<PanelLead, 'stages'>): Stage[] {
    return Array.isArray(lead.stages) ? lead.stages : [];
}

/** ¿Se ofrece cambiar la etapa en el chat? Solo a quien puede abrir el lead y con más de una etapa. */
export function canChangeStage(lead: Pick<PanelLead, 'can_open' | 'stages'>): boolean {
    return lead.can_open && stageOptions(lead).length > 1;
}

function useRefresh(ws: string, conversationId: string) {
    const qc = useQueryClient();
    return () => {
        void qc.invalidateQueries({ queryKey: inboxKeys.panel(ws, conversationId) });
        void qc.invalidateQueries({ queryKey: leadKeys.all(ws) });
        void qc.invalidateQueries({ queryKey: ['ws', ws, 'highlights'] });
    };
}

/** «Agregar al embudo»: 201 si lo creó, 200 con el lead abierto que ya tenía la persona. */
export function useAddToFunnel(ws: string, conversationId: string) {
    const refresh = useRefresh(ws, conversationId);
    return useMutation({
        mutationFn: () => api.post<{ lead: PanelLead }>(`${wsPath(ws)}/inbox/conversations/${encodeURIComponent(conversationId)}/lead`, {}),
        onSuccess: refresh,
    });
}
