import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { campaignKeys } from '../api';
import type { CampaignDetail, SendMode } from '../types';
import type { Pace, PaceForecast, PaceStatus, PaceView } from './pace';

const url = (ws: string, id: string) => `${wsPath(ws)}/campaigns/${encodeURIComponent(id)}/pace`;
const key = (ws: string, id: string) => [...campaignKeys.one(ws, id), 'pace'] as const;

/** El ritmo que tiene, el que se propone con cifras del negocio y en qué va. `live`: se refresca solo mientras sale. */
export function usePace(ws: string, id: string, { enabled = true, live = false }: { enabled?: boolean; live?: boolean } = {}) {
    return useQuery({
        queryKey: key(ws, id),
        queryFn: ({ signal }) => api.get<PaceView>(url(ws, id), signal),
        enabled,
        refetchInterval: live ? 15_000 : false,
    });
}

/** Cuándo termina con lo que la persona está eligiendo, sin guardar nada. */
export interface PacePreviewBody {
    pace: Pace;
    send_mode?: SendMode;
    send_at?: string | null;
    send_until?: string | null;
}

/** Espera un momento a que la persona deje de mover el control; mientras llega la cuenta nueva se queda la anterior. */
export function usePacePreview(ws: string, id: string, body: PacePreviewBody | null) {
    const wanted = body === null ? null : JSON.stringify(body);
    const [asked, setAsked] = useState(wanted);
    useEffect(() => {
        const timer = window.setTimeout(() => setAsked(wanted), 300);
        return () => window.clearTimeout(timer);
    }, [wanted]);
    const query = useQuery({
        queryKey: [...key(ws, id), 'preview', asked] as const,
        queryFn: () => api.post<{ forecast: PaceForecast | null }>(`${url(ws, id)}/preview`, JSON.parse(asked ?? '{}') as PacePreviewBody),
        enabled: asked !== null && wanted !== null,
        placeholderData: keepPreviousData,
        staleTime: 30_000,
    });
    return { ...query, forecast: query.data?.forecast ?? null, counting: query.isFetching || wanted !== asked };
}

/** Cambiar el de una que ya está aprobada o saliendo (null: que salga todo lo que falta) y «Seguir ya» aunque haya chats. */
export function usePaceActions(ws: string, id: string) {
    const qc = useQueryClient();
    const refresh = ({ campaign, status }: { campaign: CampaignDetail; status: PaceStatus | null }) => {
        qc.setQueryData(campaignKeys.one(ws, id), campaign);
        qc.setQueryData<PaceView>(key(ws, id), (old) => (old ? { ...old, pace: campaign.pace ?? null, status } : old));
        void qc.invalidateQueries({ queryKey: campaignKeys.all(ws) });
    };
    return {
        change: useMutation({ mutationFn: (pace: Pace | null) => api.patch<{ campaign: CampaignDetail; status: PaceStatus | null }>(url(ws, id), { pace }), onSuccess: refresh }),
        chats: useMutation({ mutationFn: (ignore: boolean) => api.post<{ campaign: CampaignDetail; status: PaceStatus | null }>(`${url(ws, id)}/chats`, { ignore }), onSuccess: refresh }),
    };
}
