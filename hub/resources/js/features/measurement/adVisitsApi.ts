import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import type { FxMeta } from '@/components/ui/fx-note';
import type { SpendNote } from '@/components/ui/spend-note';
import { api } from '@/lib/api';
import { periodDates } from './adChats';
import type { AdChatsSales, Platform } from './api';

/* «Del anuncio a la venta» de un negocio con agenda (0.94.0). Lo arma el hub: `AdVisitsReport`, GET measurement/ad-visits. */

/** Sin las canceladas en `visits`. `unmarked`: ya pasó y nadie dijo si la persona llegó (`unmarked_old`, hace más de 60 días). */
export interface VisitCounts {
    visits: number;
    arrived: number;
    missed: number;
    upcoming: number;
    unmarked: number;
    unmarked_old: number;
    cancelled: number;
    people: number;
}

/** Por qué no se dice cuánto costó cada una (`AdVisitsReport::missing` y `rowReason`). */
export type CostWhy = 'linkedin' | 'account' | 'filling' | 'partial' | 'rate' | 'spend' | 'ad';

export interface AdVisitsRow extends VisitCounts {
    platform: Platform;
    id: string | null;
    name: string | null;
    spend: string | null;
    /** Los chats y sus ventas son de Meta: en otra red, null. */
    chats: number | null;
    sales: AdChatsSales | null;
    return: number | null;
    cost_per_visit: string | null;
    cost_per_arrival: string | null;
    why: CostWhy | null;
}

export interface AdVisitsCampaign extends AdVisitsRow {
    ads: AdVisitsRow[];
}

/** Se sabe la red y no la campaña (`campaign`), o no se sabe de ningún anuncio (`none`). */
export interface UnknownVisits extends VisitCounts {
    reason: 'campaign' | 'none';
    platform: Platform | null;
    chats: number | null;
    sales: AdChatsSales | null;
}

export interface VisitsFix {
    key: 'account' | 'web' | 'tags';
    platform: Platform | null;
}

export interface AdVisitsReport {
    enabled: true;
    currency: string;
    from: string;
    to: string;
    window_days: number;
    /** Con menos de estas no se dice cuánto costó cada una. */
    min: number;
    platforms: Platform[];
    missing_rate: boolean;
    notes: SpendNote[];
    fx: FxMeta | null;
    /** Todas las citas del periodo, también las que no vinieron de un anuncio. */
    all: VisitCounts;
    totals: VisitCounts & {
        spend: string | null;
        chats: number;
        sales: AdChatsSales;
        return: number | null;
        cost_per_visit: string | null;
        cost_per_arrival: string | null;
        why: CostWhy | null;
        /** Redes con citas cuyo gasto no se conoce completo: no entran en el costo del total. */
        left_out: Platform[];
    };
    campaigns: AdVisitsCampaign[];
    campaigns_total: number;
    rest: { campaigns: number; visits: number; arrived: number } | null;
    unidentified: UnknownVisits[];
    fixes: VisitsFix[];
    conclusion: { text: string } | null;
}

export type AdVisitsResponse = AdVisitsReport | { enabled: false };

export const adVisitsKey = (ws: string, days: number) => ['measurement', ws, 'ad-visits', days] as const;

/** Las citas que se agendaron en los últimos `days` días, con los mismos días que «Chats y ventas». */
export function useAdVisits(ws: string, days: number, timeZone: string) {
    return useQuery({
        queryKey: adVisitsKey(ws, days),
        queryFn: ({ signal }) => {
            const { from, to } = periodDates(days, timeZone);
            return api.get<AdVisitsResponse>(`${wsPath(ws)}/measurement/ad-visits?from=${from}&to=${to}`, signal);
        },
        placeholderData: keepPreviousData,
    });
}
