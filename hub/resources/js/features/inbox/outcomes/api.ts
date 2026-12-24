import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { inboxKeys } from '../api';
import { type MetricsPeriod, metricsQuery } from '../metricsPeriod';
import type { InboxSettings } from '../types';
import type { CloseMode, CloseSettings, OutcomeProposal, OutcomeRow, OutcomeSettings, OutcomeStats, OutcomeWhy } from './types';

export const outcomeKeys = {
    /** Aparte de las del chat: lo que cuelga de ellas se repite con cada mensaje que llega, y esto le pregunta a la IA. */
    proposal: (ws: string, id: string) => ['ws', ws, 'inbox', 'outcome', id] as const,
    settings: (ws: string) => ['ws', ws, 'inbox', 'outcomes'] as const,
    stats: (ws: string, period: MetricsPeriod) => ['ws', ws, 'inbox', 'outcome-stats', period] as const,
};

/** Lo que se espera antes de preguntarle a la IA: quien cierra de una vez no gasta el cupo del negocio. */
export const ASK_AI_AFTER_MS = 300;

export interface Proposal {
    proposed: string | null;
    why: OutcomeWhy | null;
    /** `data`: todavía no responden los datos (un instante) · `ai`: los datos no lo dicen y la IA está leyendo el chat · `done`. */
    phase: 'data' | 'ai' | 'done';
}

/**
 * Qué se propone al cerrar, mientras la lista está a la vista. Primero los datos; solo si no dicen nada, y si hay IA, ella lee el chat
 * aparte. La lista no espera a ninguno de los dos.
 */
export function useOutcomeProposal(ws: string, id: string, wanted = true): Proposal {
    const base = `${wsPath(ws)}/inbox/conversations/${id}/outcome`;
    const once = { gcTime: 0, staleTime: 0, retry: false, refetchOnWindowFocus: false, refetchOnReconnect: false } as const;
    const facts = useQuery({ queryKey: outcomeKeys.proposal(ws, id), queryFn: ({ signal }) => api.get<OutcomeProposal>(base, signal), enabled: wanted, ...once });
    const [waited, setWaited] = useState(false);
    useEffect(() => {
        const timer = setTimeout(() => setWaited(true), ASK_AI_AFTER_MS);
        return () => clearTimeout(timer);
    }, []);
    const canAsk = wanted && facts.data?.ai === true && facts.data.proposed === null;
    const read = useQuery({ queryKey: [...outcomeKeys.proposal(ws, id), 'ai'], queryFn: () => api.post<OutcomeProposal>(`${base}/ai`), enabled: canAsk && waited, ...once });
    if (!wanted) return { proposed: null, why: null, phase: 'done' };
    if (facts.isPending) return { proposed: null, why: null, phase: 'data' };
    if (canAsk) return read.isPending ? { proposed: null, why: null, phase: 'ai' } : { proposed: read.data?.proposed ?? null, why: read.data?.why ?? null, phase: 'done' };
    return { proposed: facts.data?.proposed ?? null, why: facts.data?.why ?? null, phase: 'done' };
}

/** Los ajustes «Al cerrar un chat», con los archivados y cuáles se han usado. */
export function useOutcomeSettings(ws: string) {
    return useQuery({
        queryKey: outcomeKeys.settings(ws),
        queryFn: ({ signal }) => api.get<OutcomeSettings>(`${wsPath(ws)}/inbox/outcomes`, signal),
    });
}

/** Lo que usa el chat, de lo que devuelve el hub al guardar. */
function closeOf(saved: OutcomeSettings): CloseSettings {
    const brief = ({ key, name, color }: OutcomeRow) => ({ key, name, color });
    return { mode: saved.mode, outcomes: saved.outcomes.filter((o) => !o.archived).map(brief), archived: saved.outcomes.filter((o) => o.archived).map(brief) };
}

export interface OutcomesBody {
    mode: CloseMode;
    /** Sin la lista solo cambia si se pregunta («No preguntar más»). */
    outcomes?: { key?: string; name: string; color: string; archived: boolean }[];
}

export function useSaveOutcomes(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: OutcomesBody) => api.put<OutcomeSettings>(`${wsPath(ws)}/inbox/outcomes`, body),
        onSuccess: (saved) => {
            qc.setQueryData(outcomeKeys.settings(ws), saved);
            qc.setQueryData<InboxSettings>(inboxKeys.settings(ws), (old) => (old ? { ...old, close: closeOf(saved) } : old));
        },
    });
}

/** «Cómo terminaron los chats» del periodo de Métricas: las mismas cifras que abre la lista. */
export function useOutcomeStats(ws: string, period: MetricsPeriod) {
    return useQuery({
        queryKey: outcomeKeys.stats(ws, period),
        queryFn: ({ signal }) => api.get<OutcomeStats>(`${wsPath(ws)}/inbox/outcomes/stats?${metricsQuery(period)}`, signal),
        placeholderData: keepPreviousData,
    });
}
