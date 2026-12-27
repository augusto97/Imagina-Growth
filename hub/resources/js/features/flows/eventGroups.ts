import type { BusinessKind } from './business';

/*
 * Lo que puede pasar, agrupado para elegirlo (0.84.0, revisión M15): «Cuándo empieza», «Esperar a que pase» y el objetivo muestran los
 * mismos grupos, con lo de cada tipo de negocio primero. Una prueba recorre los eventos del contrato (`resources/schemas/events`): uno
 * nuevo tiene que entrar en un grupo, con su nombre, o en `HIDDEN_EVENTS`, con el motivo.
 */

export const EVENT_GROUPS = {
    orders: ['order.created', 'order.payment_pending', 'order.paid', 'order.completed', 'order.failed', 'order.cancelled', 'order.refunded', 'order.status_changed', 'shipment.status_changed', 'coupon.applied'],
    cart: ['cart.abandoned', 'cart.item_added', 'cart.item_removed', 'cart.updated', 'checkout.started', 'checkout.contact_captured'],
    subscriptions: ['subscription.created', 'subscription.renewed', 'subscription.renewal_failed', 'subscription.paused', 'subscription.reactivated', 'subscription.cancel_requested', 'subscription.cancelled', 'subscription.expired'],
    appointments: ['appointment.booked', 'appointment.confirmed', 'appointment.rescheduled', 'appointment.cancelled', 'appointment.completed', 'appointment.no_show', 'package.purchased', 'package.used', 'package.expiring', 'package.expired', 'package.finished'],
    leads: ['lead.created', 'lead.stage_changed', 'lead.won', 'lead.lost', 'quote.requested', 'quote.sent', 'quote.viewed', 'quote.accepted', 'quote.declined', 'payment_link.paid', 'payment_link.expired', 'form.submitted'],
    messages: ['whatsapp.inbound', 'social.inbound', 'email.inbound', 'message.replied', 'message.clicked', 'message.read', 'message.opened', 'message.delivered', 'message.sent', 'message.failed', 'message.bounced', 'message.unsubscribed'],
    cases: ['case.opened', 'case.updated', 'case.resolved'],
    loyalty: ['points.earned', 'points.redeemed', 'points.expired', 'tier.changed', 'wallet.credited', 'wallet.debited', 'referral.shared', 'referral.converted'],
    opinions: ['review.submitted', 'review.collected', 'review.requested', 'nps.answered', 'survey.answered'],
    site: ['widget.submitted', 'widget.shown', 'widget.closed', 'product.viewed', 'category.viewed', 'product_watch.created', 'product_watch.notified', 'search.performed', 'page.viewed', 'page.engaged', 'cta.clicked', 'recommendation.clicked', 'banner.clicked'],
    person: ['customer.registered', 'customer.logged_in', 'customer.updated', 'segment.entered', 'segment.exited', 'consent.granted', 'consent.revoked'],
} as const satisfies Record<string, readonly string[]>;

export type EventGroup = keyof typeof EVENT_GROUPS;

/** No se ofrecen: pasan por dentro (medición, copias) y ninguna persona hizo nada. */
export const HIDDEN_EVENTS = ['banner.viewed', 'conversion.delivered', 'message.complained', 'message.queued', 'order.updated', 'page.vitals', 'recommendation.viewed', 'review.updated', 'shipment.updated'];

const STORE_FIRST: EventGroup[] = ['orders', 'cart', 'subscriptions', 'messages', 'cases', 'loyalty', 'opinions', 'site', 'leads', 'appointments', 'person'];
const SERVICES_FIRST: EventGroup[] = ['appointments', 'leads', 'messages', 'cases', 'opinions', 'site', 'loyalty', 'orders', 'cart', 'subscriptions', 'person'];

/** Los grupos con lo que el espacio de trabajo puede usar; lo ya elegido sale siempre, aunque no se ofrezca. */
export function groupedEvents(events: string[], kind: BusinessKind, chosen?: string): { group: EventGroup | null; events: string[] }[] {
    const known = new Set(events);
    const groups: { group: EventGroup | null; events: string[] }[] = (kind === 'services' ? SERVICES_FIRST : STORE_FIRST)
        .map((group) => ({ group, events: EVENT_GROUPS[group].filter((e) => known.has(e)) }))
        .filter((g) => g.events.length > 0);
    return chosen && !groups.some((g) => g.events.includes(chosen)) ? [{ group: null, events: [chosen] }, ...groups] : groups;
}
