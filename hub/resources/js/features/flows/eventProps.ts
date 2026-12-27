import type { FlowOptions } from './types';

/*
 * Los datos de cada evento por los que se puede filtrar, en palabras (0.81.0): antes había que escribir el nombre técnico
 * (`order.payment_method.id`). Lo que no está aquí se sigue pudiendo poner en «Otro dato». Una prueba compara cada uno con
 * los esquemas de eventos (`resources/schemas/events`).
 */

export type PropKind = 'text' | 'list' | 'number' | 'money' | 'yesno' | 'choice';

export interface EventProp {
    prop: string;
    kind: PropKind;
    /** Los valores fijos de una lista; su nombre está en `flows.eventValues.{prop}.{valor}` o en `labels`. */
    values?: readonly string[];
    /** De dónde salen los nombres de los valores si no son los del dato (`flows.eventValues.{labels}`). */
    labels?: string;
    /** Los valores que dependen del negocio. */
    from?: 'payment_methods' | 'order_statuses' | 'lead_stages' | 'lead_pipelines' | 'lost_reasons';
}

const CHANNELS = ['whatsapp', 'email', 'sms', 'messenger', 'instagram'] as const;
const BY = { kind: 'choice', values: ['contact', 'staff', 'system'], labels: 'appointment_by' } as const;

const PACKAGE: EventProp = { prop: 'package_name', kind: 'text' };
const CASE_KIND: EventProp = { prop: 'kind', kind: 'choice', values: ['request', 'complaint', 'claim', 'return', 'warranty', 'suggestion'], labels: 'case_kind' };

const ORDER: EventProp[] = [
    { prop: 'order.totals.total', kind: 'money' },
    { prop: 'order.payment_method.id', kind: 'choice', from: 'payment_methods' },
    { prop: 'order.billing.city', kind: 'text' },
    { prop: 'order.coupons', kind: 'list' },
    { prop: 'order.status', kind: 'choice', from: 'order_statuses' },
];
const MESSAGE: EventProp[] = [{ prop: 'channel', kind: 'choice', values: CHANNELS, labels: 'channel' }];
const POINTS: EventProp[] = [
    { prop: 'points', kind: 'number' },
    { prop: 'balance_after', kind: 'number' },
];
const WATCH: EventProp[] = [{ prop: 'kind', kind: 'choice', values: ['back_in_stock', 'price_drop'], labels: 'watch' }];
const CONSENT: EventProp[] = [
    { prop: 'channel', kind: 'choice', values: ['whatsapp', 'email', 'sms', 'push', 'ads'], labels: 'channel' },
    { prop: 'purpose', kind: 'choice', values: ['marketing', 'transactional'], labels: 'purpose' },
    { prop: 'source', kind: 'text' },
];
const SUBSCRIPTION: EventProp[] = [{ prop: 'total', kind: 'money' }];
const PAYMENT_LINK: EventProp[] = [
    { prop: 'amount', kind: 'money' },
    { prop: 'kind', kind: 'choice', values: ['payment', 'deposit', 'balance'], labels: 'payment_kind' },
];

const PROPS: Record<string, EventProp[]> = {
    'cart.abandoned': [
        { prop: 'subtotal', kind: 'money' },
        { prop: 'items_count', kind: 'number' },
        { prop: 'checkout_started', kind: 'yesno' },
    ],
    'cart.item_added': [
        { prop: 'price', kind: 'money' },
        { prop: 'cart_total', kind: 'money' },
    ],
    'cart.updated': [{ prop: 'subtotal', kind: 'money' }],
    'checkout.started': [
        { prop: 'subtotal', kind: 'money' },
        { prop: 'items_count', kind: 'number' },
    ],
    'coupon.applied': [{ prop: 'code', kind: 'text' }],
    'product.viewed': [
        { prop: 'name', kind: 'text' },
        { prop: 'price', kind: 'money' },
        { prop: 'in_stock', kind: 'yesno' },
    ],
    'category.viewed': [{ prop: 'name', kind: 'text' }],
    'search.performed': [
        { prop: 'query', kind: 'text' },
        { prop: 'results_count', kind: 'number' },
    ],
    'cta.clicked': [
        { prop: 'kind', kind: 'choice', values: ['whatsapp', 'phone', 'email', 'download', 'custom'], labels: 'cta' },
        { prop: 'label', kind: 'text' },
    ],
    'order.refunded': [{ prop: 'amount', kind: 'money' }, { prop: 'is_partial', kind: 'yesno' }, ...ORDER],
    'order.status_changed': [{ prop: 'to', kind: 'choice', from: 'order_statuses' }, { prop: 'from', kind: 'choice', from: 'order_statuses' }, ...ORDER.slice(0, 4)],
    'customer.registered': [{ prop: 'billing.city', kind: 'text' }],
    'form.submitted': [
        { prop: 'form_name', kind: 'text' },
        { prop: 'fields.service', kind: 'text' },
        { prop: 'fields.city', kind: 'text' },
        { prop: 'fields.event_date', kind: 'text' },
    ],
    'lead.created': [
        {
            prop: 'origin',
            kind: 'choice',
            values: ['form', 'whatsapp', 'messenger', 'instagram', 'web_chat', 'email', 'quote', 'booking', 'manual', 'api', 'landing', 'meta_lead_ads', 'google_lead_form', 'linkedin_lead_form'],
        },
        { prop: 'service', kind: 'text' },
        { prop: 'temperature', kind: 'choice', values: ['hot', 'warm', 'cold'] },
        { prop: 'score', kind: 'number' },
        { prop: 'value', kind: 'money' },
    ],
    'lead.stage_changed': [
        { prop: 'to', kind: 'choice', from: 'lead_stages' },
        { prop: 'from', kind: 'choice', from: 'lead_stages' },
        { prop: 'pipeline_id', kind: 'choice', from: 'lead_pipelines' },
    ],
    'lead.won': [
        { prop: 'value', kind: 'money' },
        { prop: 'service', kind: 'text' },
    ],
    'lead.lost': [
        { prop: 'reason_key', kind: 'choice', from: 'lost_reasons' },
        { prop: 'reason', kind: 'text' },
    ],
    'appointment.booked': [
        { prop: 'service_name', kind: 'text' },
        { prop: 'location', kind: 'choice', values: ['onsite', 'online', 'phone', 'whatsapp'] },
        { prop: 'channel', kind: 'choice', values: ['page', 'inbox', 'agent', 'manual', 'api'], labels: 'appointment_channel' },
        { prop: 'price', kind: 'money' },
        { prop: 'paid', kind: 'yesno' },
    ],
    'package.purchased': [PACKAGE, { prop: 'amount', kind: 'money' }, { prop: 'sessions', kind: 'number' }],
    'package.used': [PACKAGE, { prop: 'sessions_left', kind: 'number' }],
    'package.expiring': [PACKAGE, { prop: 'days_left', kind: 'number' }, { prop: 'sessions_left', kind: 'number' }],
    'package.finished': [PACKAGE],
    'package.expired': [PACKAGE],
    'case.opened': [CASE_KIND, { prop: 'via', kind: 'choice', values: ['chat', 'form', 'agent', 'team', 'api'], labels: 'case_via' }],
    'case.updated': [
        CASE_KIND,
        { prop: 'change', kind: 'choice', values: ['edited', 'reviewing', 'waiting', 'added', 'step', 'extended', 'reopened', 'cancelled', 'rated'], labels: 'case_change' },
        { prop: 'rating', kind: 'number' },
    ],
    'case.resolved': [CASE_KIND, { prop: 'on_time', kind: 'yesno' }, { prop: 'business_days', kind: 'number' }, { prop: 'reopened', kind: 'number' }],
    'appointment.confirmed': [{ prop: 'by', ...BY }],
    'appointment.cancelled': [{ prop: 'by', ...BY }],
    'appointment.rescheduled': [{ prop: 'by', ...BY }],
    'message.replied': [...MESSAGE, { prop: 'button_payload', kind: 'text' }],
    'whatsapp.inbound': [{ prop: 'button_payload', kind: 'text' }],
    'social.inbound': [
        { prop: 'channel', kind: 'choice', values: ['instagram', 'messenger'], labels: 'channel' },
        { prop: 'type', kind: 'choice', values: ['text', 'button', 'image', 'audio', 'video', 'document', 'share', 'story_reply', 'story_mention', 'other'], labels: 'social_type' },
    ],
    'email.inbound': [
        { prop: 'reply', kind: 'yesno' },
        { prop: 'attachments', kind: 'number' },
    ],
    'consent.granted': CONSENT,
    'consent.revoked': CONSENT,
    'nps.answered': [
        { prop: 'category', kind: 'choice', values: ['promoter', 'passive', 'detractor', 'satisfied', 'neutral', 'unsatisfied'] },
        { prop: 'score', kind: 'number' },
    ],
    'survey.answered': [
        { prop: 'answer', kind: 'text' },
        { prop: 'score', kind: 'number' },
    ],
    'tier.changed': [
        { prop: 'direction', kind: 'choice', values: ['up', 'down'] },
        { prop: 'to_name', kind: 'text' },
    ],
    'points.earned': POINTS,
    'points.redeemed': POINTS,
    'points.expired': POINTS,
    'wallet.credited': [{ prop: 'amount', kind: 'money' }],
    'wallet.debited': [{ prop: 'amount', kind: 'money' }],
    'review.submitted': [{ prop: 'rating', kind: 'number' }],
    'review.collected': [
        { prop: 'rating', kind: 'number' },
        { prop: 'has_media', kind: 'yesno' },
    ],
    'payment_link.paid': PAYMENT_LINK,
    'payment_link.expired': PAYMENT_LINK,
    'product_watch.created': WATCH,
    'product_watch.notified': WATCH,
    'quote.requested': [
        { prop: 'calculator_name', kind: 'text' },
        { prop: 'estimate_max', kind: 'money' },
    ],
    'quote.sent': [
        { prop: 'service', kind: 'text' },
        { prop: 'value', kind: 'money' },
    ],
    'quote.viewed': [
        { prop: 'value', kind: 'money' },
        { prop: 'first', kind: 'yesno' },
    ],
    'quote.accepted': [
        { prop: 'value', kind: 'money' },
        { prop: 'by', kind: 'choice', values: ['contact', 'staff', 'payment'], labels: 'quote_by' },
    ],
    'quote.declined': [
        { prop: 'value', kind: 'money' },
        { prop: 'by', kind: 'choice', values: ['contact', 'staff'], labels: 'quote_by' },
    ],
    'shipment.status_changed': [
        { prop: 'status', kind: 'choice', values: ['shipped', 'out_for_delivery', 'delivered', 'exception'], labels: 'shipment' },
        { prop: 'carrier', kind: 'text' },
    ],
    'segment.entered': [{ prop: 'segment_name', kind: 'text' }],
    'segment.exited': [{ prop: 'segment_name', kind: 'text' }],
};

/** Los datos por los que se puede filtrar ese evento; vacío si no tiene ninguno en palabras. */
export function eventProps(event: string | null | undefined): EventProp[] {
    if (!event) return [];
    if (PROPS[event]) return PROPS[event];
    if (event.startsWith('order.')) return ORDER;
    if (event.startsWith('message.')) return MESSAGE;
    if (event.startsWith('subscription.')) return SUBSCRIPTION;
    return [];
}

/** Las comparaciones que tienen sentido para cada tipo de dato. «Sí o no» no pregunta: es una sola lista. */
export const OPERATORS: Record<Exclude<PropKind, 'yesno'>, readonly string[]> = {
    text: ['eq', 'neq', 'contains', 'in', 'exists', 'not_exists'],
    list: ['contains', 'exists'],
    number: ['gte', 'lte', 'eq'],
    money: ['gte', 'lte'],
    choice: ['eq', 'neq', 'in', 'not_in'],
};

/** Los valores que dependen del negocio, con su nombre. */
export function businessValues(from: NonNullable<EventProp['from']>, options: FlowOptions | undefined): { id: string; name: string }[] {
    if (from === 'lead_stages') return (options?.lead_stages ?? []).map((s) => ({ id: s.key, name: s.label }));
    if (from === 'lead_pipelines') return options?.lead_pipelines ?? [];
    if (from === 'lost_reasons') return options?.lost_reasons ?? [];
    return (from === 'payment_methods' ? options?.payment_methods : options?.order_statuses) ?? [];
}
