/*
 * El envío de un pedido en el perfil del chat (0.49.0, `orders[].shipment` de `InboxQuery::panel`): lógica pura.
 */

export type ShipmentStatus = 'created' | 'shipped' | 'in_transit' | 'out_for_delivery' | 'delivered' | 'exception' | 'returned' | 'canceled';

export interface ShipmentFacts {
    status: ShipmentStatus;
    status_label: string;
    carrier: string | null;
    tracking_number: string | null;
    /** La página «sigue tu envío» del hub (firmada, 90 días). */
    tracking_page: string;
    /** La página de la transportadora, solo https. */
    carrier_url: string | null;
    /** La novedad, solo con el estado `exception`. */
    detail: string | null;
    updated_at: string | null;
    delivered_at: string | null;
}

/** El color del chip: entregado en verde, novedad o devuelto en ámbar, cancelado apagado y lo demás en camino. */
export function shipmentTone(status: ShipmentStatus): 'success' | 'warning' | 'outline' | 'info' {
    if (status === 'delivered') return 'success';
    if (status === 'exception' || status === 'returned') return 'warning';
    if (status === 'canceled') return 'outline';
    return 'info';
}

/** La línea de la guía: «Servientrega · 123456», solo la transportadora o solo la guía. */
export function shipmentLine(s: Pick<ShipmentFacts, 'carrier' | 'tracking_number'>): string {
    return [s.carrier, s.tracking_number].filter((v): v is string => typeof v === 'string' && v.trim() !== '').join(' · ');
}

/** El texto para el chat con el enlace de seguimiento (lo escribe quien atiende; no sale solo). */
export function shipmentMessage(s: Pick<ShipmentFacts, 'status_label' | 'carrier' | 'tracking_number' | 'tracking_page'>, words: { intro: string; follow: string }): string {
    const line = shipmentLine(s);
    return `${words.intro} ${s.status_label}${line !== '' ? ` (${line})` : ''}. ${words.follow} ${s.tracking_page}`;
}
