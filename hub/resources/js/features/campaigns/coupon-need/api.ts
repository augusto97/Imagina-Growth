import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { campaignKeys } from '../api';
import type { CampaignDetail } from '../types';
import type { CouponSplit, NeedRule } from './need';

const url = (ws: string, id: string) => `${wsPath(ws)}/campaigns/${encodeURIComponent(id)}/coupon-need`;

/** Prenderlo (con su regla), apagarlo y decidir qué reciben los que esperan un mensaje que Meta no deja enviar. */
export function useNeedActions(ws: string, id: string) {
    const qc = useQueryClient();
    const refresh = (c: CampaignDetail) => {
        qc.setQueryData(campaignKeys.one(ws, id), c);
        void qc.invalidateQueries({ queryKey: campaignKeys.all(ws) });
    };
    return {
        /** `again`: vuelve a proponer el mensaje sin cupón a partir del que lo lleva. */
        save: useMutation({ mutationFn: (body: Partial<NeedRule> & { again?: boolean }) => api.put<CampaignDetail>(url(ws, id), body), onSuccess: refresh }),
        off: useMutation({ mutationFn: () => api.delete<CampaignDetail>(url(ws, id)), onSuccess: refresh }),
        decide: useMutation({ mutationFn: (what: 'coupon' | 'skip' | 'retry') => api.post<CampaignDetail>(`${url(ws, id)}/waiting`, { do: what }), onSuccess: refresh }),
    };
}

/** A cuántas les tocaría cada mensaje con otra regla, sin guardar nada. */
export function useNeedPreview(ws: string, id: string, rule: NeedRule | null) {
    return useQuery({
        queryKey: [...campaignKeys.one(ws, id), 'coupon-need', rule?.share, rule?.min_orders, rule?.days] as const,
        queryFn: () => api.post<{ split: CouponSplit }>(`${url(ws, id)}/preview`, rule),
        enabled: rule !== null,
        placeholderData: keepPreviousData,
        staleTime: 30_000,
    });
}
