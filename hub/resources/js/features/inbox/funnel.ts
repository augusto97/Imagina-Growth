import { useMutation, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { leadKeys } from '@/features/leads/api';
import type { Stage } from '@/features/leads/types';
import { inboxKeys } from './api';
import type { PanelLead } from './types';

/*
 * El embudo desde el chat (0.41.0, modulos.md M11 y M18): «Agregar al embudo» crea el lead de la persona del chat
 * (`POST inbox/conversations/{id}/lead`) y la etapa se cambia ahí mismo (`POST leads/{id}/stage`). Ganado pide el valor y
 * perdido el motivo, con el mismo diálogo de Leads. Lógica pura aparte de los dos hooks.
 */

/** Las etapas para elegir en el chat; sin etapas (un hub anterior) no se ofrece cambiarla. */
export function stageOptions(lead: Pick<PanelLead, 'stages'>): Stage[] {
    return Array.isArray(lead.stages) ? lead.stages : [];
}

export type StageMove = { kind: 'none' } | { kind: 'direct'; stage: Stage } | { kind: 'ask'; stage: Stage };

/** Qué pasa al elegir otra etapa: nada si es la misma o no existe, directo a una abierta y con diálogo a ganado o perdido. */
export function stageMove(lead: Pick<PanelLead, 'stage' | 'stages'>, to: string): StageMove {
    if (to === lead.stage) return { kind: 'none' };
    const stage = stageOptions(lead).find((s) => s.key === to);
    if (stage === undefined) return { kind: 'none' };
    return stage.kind === 'open' ? { kind: 'direct', stage } : { kind: 'ask', stage };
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

/** Cambiar la etapa del lead desde el chat: el mismo endpoint de Leads y luego el panel del chat al día. */
export function useChatLeadStage(ws: string, conversationId: string) {
    const refresh = useRefresh(ws, conversationId);
    return useMutation({
        mutationFn: ({ id, stage, value, lost_reason }: { id: string; stage: string; value?: string | null; lost_reason?: string | null }) =>
            api.post(`${wsPath(ws)}/leads/${encodeURIComponent(id)}/stage`, { stage, value: value ?? undefined, lost_reason: lost_reason ?? undefined }),
        onSettled: refresh,
    });
}
