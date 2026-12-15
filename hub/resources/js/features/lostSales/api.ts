import { useQuery } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type { LostCause, LostDays } from './logic';

/*
 * «Ventas que se quedaron en los chats» (0.50.0, modulos.md M11): el informe de `GET inbox/lost-sales?days=`
 * (`LostSalesController`, `LostSales::summary`). La lista de personas y el mensaje para recuperar cada venta van por
 * «Escribirles uno por uno» (`features/segments/oneByOne.ts`) con la fuente de `lostSource()`.
 */

export interface LostByCause {
    cause: LostCause;
    chats: number;
    value: string;
}

export interface LostSalesSummary {
    days: LostDays;
    currency: string;
    chats: number;
    value: string;
    /** Cuántas valen el promedio de un pedido (sin pedido, carrito ni lead con valor). */
    estimated: number;
    by_cause: LostByCause[];
    /** Los mensajes para recuperarlas enviados en el periodo y las personas que pagaron un pedido después. */
    recovered: { sent: number; chats: number; revenue: string };
    average_order_value: string | null;
    quiet_hours: number;
    recovery_days: number;
    ranges: number[];
    causes: LostCause[];
}

export const lostSalesKeys = {
    summary: (ws: string, days: number) => ['ws', ws, 'lost-sales', days] as const,
};

export function useLostSales(ws: string, days: LostDays, enabled = true) {
    return useQuery({
        queryKey: lostSalesKeys.summary(ws, days),
        enabled,
        queryFn: async ({ signal }) => (await api.get<{ data: LostSalesSummary }>(`${wsPath(ws)}/inbox/lost-sales?days=${String(days)}`, signal)).data,
    });
}

