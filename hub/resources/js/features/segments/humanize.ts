import type { TFunction } from 'i18next';
import type { Condition, Group, Node, Window } from './types';
import { isGroup } from './types';

/*
 * Descripción en español de un segmento, para la lista y el detalle
 * («Ciudad es Manizales o Pereira · Compró la categoría 12 al menos 2 veces…»).
 */

export function describeWindow(t: TFunction, w: Window | undefined): string {
    if (!w || w.kind === 'ever') {
        return t('segments.window.ever');
    }
    if (w.kind === 'last_days') {
        return t('segments.window.last_days_n', { count: w.days });
    }
    if (w.kind === 'this_month') {
        return t('segments.window.this_month');
    }
    return t('segments.window.between_dates', { from: w.from, to: w.to });
}

function list(value: string | number | (string | number)[] | null | undefined, separator = ', '): string {
    return Array.isArray(value) ? value.map(String).join(separator) : String(value ?? '');
}

function countText(t: TFunction, operator: string, value: number | undefined): string {
    return t(`segments.count.${operator}`, { count: value ?? 1 });
}

export function describeCondition(t: TFunction, c: Condition, names: Record<string, string> = {}): string {
    switch (c.type) {
        case 'attribute':
        case 'prediction': {
            const field = c.field.startsWith('custom.') ? t('segments.fields.custom', { key: c.field.slice(7) }) : t(`segments.fields.${c.field}`, { defaultValue: c.field });
            const label = (v: unknown) => t(`segments.enum.${c.field}.${String(v)}`, { defaultValue: names[String(v)] ?? String(v) });
            const value = Array.isArray(c.value) ? c.value.map(label) : label(c.value ?? '');
            return t(`segments.op.${c.operator}`, { field, value: list(value, c.operator === 'between' ? t('segments.join.between') : ', ') });
        }
        case 'purchase': {
            if ('scope' in c) {
                const what = c.scope === 'any' ? t('segments.scope.any') : t(`segments.scope.${c.scope}_items`, { items: c.ids.map((id) => names[id] ?? id).join(', ') || '—' });
                return `${t('segments.describe.purchase', { what })} ${countText(t, c.operator, c.value)} · ${describeWindow(t, c.window)}`;
            }
            const field = t(`segments.fields.${c.field}`);
            const base = t(`segments.op.${c.operator}`, { field, value: list(c.value, c.operator === 'between' ? t('segments.join.between') : ', ') });
            return c.window ? `${base} · ${describeWindow(t, c.window)}` : base;
        }
        case 'event': {
            // Sin filtros ni medida (0.84.0): así vienen algunas condiciones de la biblioteca de automatizaciones.
            const filters = ((c.filters as typeof c.filters | undefined) ?? []).map((f) => `${t(`segments.props.${f.prop.replace(/\./g, '_')}`, { defaultValue: f.prop })} ${t(`segments.filterOp.${f.operator}`)} ${list(f.value)}`).join(', ');
            const unit = (c.measure as typeof c.measure | undefined) ?? 'events';
            const measure = unit === 'events' ? '' : ` (${t(`segments.measure.${unit}`)})`;
            return `${t('segments.describe.event', { event: t(`segments.events.${c.event.replace(/\./g, '_')}`, { defaultValue: c.event }) })}${filters ? ` [${filters}]` : ''} ${countText(t, c.operator, c.value)}${measure} · ${describeWindow(t, c.window)}`;
        }
        case 'cart':
            return `${t('segments.describe.cart')} · ${describeWindow(t, c.window)}`;
        case 'consent':
            return t(`segments.describe.consent_${c.status}`, { channel: t(`segments.channels.${c.channel}`) });
        case 'segment':
            return t(`segments.describe.segment_${c.operator}`, { name: names[c.segment_id] ?? c.segment_id });
        case 'messaging': {
            if (c.action === 'engagement') {
                return t(`segments.op.${c.operator}`, { field: t('segments.fields.engagement'), value: list(c.value, c.operator === 'between' ? t('segments.join.between') : ', ') });
            }
            const channel = c.channel === 'any' ? '' : ` ${t('segments.describe.byChannel', { channel: t(`segments.channels.${c.channel}`) })}`;
            const kind = c.kind === 'marketing' ? ` ${t('segments.describe.marketing')}` : '';
            const sourceId = c.flow_id ?? c.campaign_id;
            const source = sourceId ? ` ${t(c.flow_id ? 'segments.describe.fromFlow' : 'segments.describe.fromCampaign', { name: names[sourceId] ?? sourceId })}` : '';
            return `${t(`segments.describe.msg_${c.action}`)}${kind}${channel}${source} ${countText(t, c.operator, c.value)} · ${describeWindow(t, c.window)}`;
        }
        case 'loyalty': {
            const field = t(`segments.fields.${c.field}`, { defaultValue: c.field });
            if (c.field === 'tier') {
                const tiers = Array.isArray(c.value) ? c.value.map((v) => names[String(v)] ?? String(v)).join(', ') : names[String(c.value ?? '')] ?? String(c.value ?? '');
                return t(`segments.describe.tier_${c.operator}`, { field, value: tiers });
            }
            if (c.field === 'was_referred') {
                return t(`segments.describe.referred_${c.operator}`);
            }
            return t(`segments.op.${c.operator}`, { field, value: list(c.value, c.operator === 'between' ? t('segments.join.between') : ', ') });
        }
        case 'lead': {
            if (c.field === 'has_open_lead' || c.field === 'has_lead') {
                return t(`segments.describe.${c.field}_${c.operator}`);
            }
            const field = t(`segments.leadFields.${c.field}`, { defaultValue: c.field });
            // Los motivos de pérdida (0.92.0) son los del negocio: su nombre viene con la clave `lost:`, para no confundirlo con otra lista.
            const word = (v: string | number) => (c.field === 'lost_reason' ? (names[`lost:${v}`] ?? String(v)) : t(`segments.enum.${c.field}.${String(v)}`, { defaultValue: String(v) }));
            const values = Array.isArray(c.value) ? c.value.map(word) : c.value;
            return t('segments.describe.leadWith', { condition: t(`segments.op.${c.operator}`, { field, value: list(values, c.operator === 'between' ? t('segments.join.between') : ', ') }) });
        }
        case 'service': {
            if (c.field === 'has_upcoming' || c.field === 'has_appointment') {
                return t(`segments.describe.${c.field}_${c.operator}`);
            }
            // Paquetes de sesiones (0.83.0): no hablan de una cita.
            if (c.field === 'has_package' || c.field === 'package_finished') return t(`segments.describe.${c.field}_${c.operator}`);
            if (c.field === 'package_left') return t(`segments.describe.package_left_${c.operator}`, { count: Number(c.value ?? 0) });
            if (c.field === 'package_expires') return t('segments.describe.package_expires', { count: Number(c.value ?? 0) });
            const field = t(`segments.serviceFields.${c.field}`, { defaultValue: c.field });
            // Uno solo («es no_show») también se dice en palabras (0.84.0).
            const word = (v: string | number) => t(`segments.enum.${c.field}.${String(v)}`, { defaultValue: String(v) });
            const values = Array.isArray(c.value) ? c.value.map(word) : typeof c.value === 'string' ? word(c.value) : c.value;
            return t('segments.describe.serviceWith', { condition: t(`segments.op.${c.operator}`, { field, value: list(values, c.operator === 'between' ? t('segments.join.between') : ', ') }) });
        }
        case 'case':
            return c.field === 'has_open' ? t(`segments.describe.case_open_${c.operator}`) : t('segments.describe.case_opened', { count: Number(c.value ?? 0) });
        case 'chat':
            return describeChat(t, c, names);
    }
}

/** «Escribió por WhatsApp al menos 2 veces · en los últimos 30 días», «Preguntó para comprar y no compró en 7 días»… */
function describeChat(t: TFunction, c: Extract<Condition, { type: 'chat' }>, names: Record<string, string>): string {
    const when = c.window ? ` · ${describeWindow(t, c.window)}` : '';
    const values = Array.isArray(c.value) ? c.value.map(String) : [];
    switch (c.field) {
        case 'wrote': {
            const channel = c.channel && c.channel !== 'any' ? ` ${t('segments.describe.byChannel', { channel: t(`segments.chatChannel.${c.channel}`) })}` : '';
            if (c.operator === 'never') return `${t('segments.describe.chat_never')}${channel}${when}`;
            return `${t('segments.describe.chat_wrote')}${channel} ${c.operator === 'ever' ? '' : countText(t, c.operator, typeof c.value === 'number' ? c.value : undefined)}`.trimEnd() + when;
        }
        case 'intent':
            return t(`segments.describe.chat_intent_${c.operator}`, { value: values.map((v) => t(`segments.enum.intent.${v}`, { defaultValue: v })).join(', ') }) + when;
        case 'topic':
            return t(`segments.describe.chat_topic_${c.operator}`, { value: values.map((v) => names[v] ?? v).join(', ') }) + when;
        case 'outcome':
            return t(`segments.describe.chat_outcome_${c.operator}`, { value: values.map((v) => names[v] ?? v).join(', ') }) + when;
        case 'label':
            return t(`segments.describe.chat_label_${c.operator}`, { value: values.join(', ') });
        case 'ai_attended':
            return t(`segments.describe.chat_ai_${c.operator}`) + when;
        case 'rating':
            return t(`segments.op.${c.operator}`, { field: t('segments.chatFields.rating'), value: list(c.value, c.operator === 'between' ? t('segments.join.between') : ', ') }) + when;
        case 'asked_no_purchase':
            return t('segments.describe.chat_asked', { count: typeof c.value === 'number' ? c.value : 7 });
    }
}

export function describe(t: TFunction, node: Node, names: Record<string, string> = {}): string {
    if (!isGroup(node)) {
        return describeCondition(t, node, names);
    }
    const joiner = ` ${t(`segments.join.${node.op}`)} `;
    const inner = node.conditions.map((child) => (isGroup(child) ? `(${describe(t, child, names)})` : describe(t, child, names))).join(joiner);
    return node.negate ? `${t('segments.describe.not')} (${inner})` : inner;
}

export function summarize(t: TFunction, definition: Group | null, names: Record<string, string> = {}): string {
    if (definition === null) {
        return t('segments.staticSummary');
    }
    return describe(t, definition, names);
}
