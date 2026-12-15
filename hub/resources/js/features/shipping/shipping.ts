import type { CardStatus } from '@/features/connections/hub';
import type { ShippingData } from './api';

/*
 * Envíos (0.49.0), lógica pura: el estado de la tarjeta de Conexiones y la línea de cifras.
 */

/** La tarjeta: la automatización «Avisos del envío» activa, o apagada (la guía de la tienda y el estado del pedido igual llegan). */
export function shippingStatus(data: ShippingData | undefined): CardStatus | undefined {
    if (!data) return undefined;
    if (data.flow?.status === 'active') return { tone: 'on', label: 'shippingOn' };
    return { tone: 'off', label: 'shippingOff' };
}

/** Las cifras de 30 días para la hoja: envíos, entregados, avisados y sin pedido; null si no hay envíos. */
export function shippingFigures(stats: ShippingData['stats'] | undefined): { total: number; delivered: number; notified: number; unmatched: number; issues: number } | null {
    if (!stats || stats.total === 0) return null;
    return {
        total: stats.total,
        delivered: stats.by_status.delivered,
        notified: stats.notified,
        unmatched: stats.unmatched,
        issues: stats.by_status.exception + stats.by_status.returned,
    };
}
