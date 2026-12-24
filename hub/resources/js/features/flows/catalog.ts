import {
    AlarmClock,
    Bell,
    Bot,
    CheckCheck,
    ClipboardList,
    Clock,
    Flag,
    GitBranch,
    Hourglass,
    Mail,
    MessageCircle,
    MessageSquareText,
    Pencil,
    Radio,
    Shuffle,
    Split,
    StickyNote,
    Tag,
    Tags,
    Ticket,
    Webhook,
    Zap,
    type LucideIcon,
    Award,
    Wallet,
    UserCheck,
    Briefcase,
    ListTodo,
    Sparkles,
    Sunrise,
    Reply,
    BellRing,
} from 'lucide-react';
import type { TFunction } from 'i18next';
import { formatNumber } from '@/lib/format';
import { PUSH_NODE_DEFAULTS } from '@/features/onsite/push/push';
import { phraseText } from '@/features/says/phrase';
import { messageExcerpt } from './builder/messagePreview';
import { AI_REACTIVATE_DEFAULTS, aiReactivateSummary } from './builder/nodes/AiReactivateConfig';
import { eventLabel } from './eventLabel';
import type { FlowOptions, GraphNode, Trigger } from './types';
import { watchExtras, watchSay } from './watchText';

/* Catálogo de nodos de modulos.md M09 para el constructor. Las ramas y la validación son del servidor (NodeTypes). */

/** Largo máximo de «Responder en el chat» (`ChatReplyHandler::TEXT_MAX`). */
export const CHAT_REPLY_MAX = 1000;

export type Category = 'trigger' | 'wait' | 'logic' | 'action' | 'chat' | 'control';

export interface NodeMeta {
    icon: LucideIcon;
    category: Category;
    phase?: number;
    /** Ramas fijas; las dinámicas salen de la configuración. `null` = salida normal. */
    branches: (string | null)[] | 'dynamic';
    defaults: () => Record<string, unknown>;
}

export const NODE_META: Record<string, NodeMeta> = {
    trigger: { icon: Zap, category: 'trigger', branches: [null], defaults: () => ({}) },
    wait: { icon: Clock, category: 'wait', branches: [null], defaults: () => ({ mode: 'duration', duration: { value: 1, unit: 'hours' } }) },
    wait_event: { icon: Hourglass, category: 'wait', branches: ['event', 'timeout'], defaults: () => ({ event: 'order.paid', timeout: { value: 1, unit: 'days' }, filters: [] }) },
    condition: {
        icon: GitBranch,
        category: 'logic',
        branches: ['yes', 'no'],
        defaults: () => ({ mode: 'segment', definition: { op: 'and', conditions: [] } }),
    },
    ab_split: {
        icon: Shuffle,
        category: 'logic',
        branches: 'dynamic',
        defaults: () => ({ variants: [{ key: 'a', weight: 50 }, { key: 'b', weight: 50 }] }),
    },
    channel_split: { icon: Split, category: 'logic', branches: 'dynamic', defaults: () => ({ channels: ['whatsapp', 'email'] }) },
    send_whatsapp: { icon: MessageCircle, category: 'action', branches: [null, 'failed'], defaults: () => ({ template_id: null, kind: 'marketing' }) },
    send_email: { icon: Mail, category: 'action', branches: [null, 'failed'], defaults: () => ({ template_id: null, kind: 'marketing' }) },
    send_sms: { icon: MessageSquareText, category: 'action', branches: [null, 'failed'], defaults: () => ({ template_id: null, kind: 'marketing' }) },
    // Aviso del navegador (0.57.0): sin suscripción el paso se salta y sigue por la salida normal; nunca falla el flujo.
    send_push: { icon: BellRing, category: 'action', branches: [null], defaults: PUSH_NODE_DEFAULTS },
    coupon: { icon: Ticket, category: 'action', branches: [null, 'failed'], defaults: () => ({ kind: 'percent', amount: '10', expires_in_days: 7, prefix: 'IGR' }) },
    tag: { icon: Tag, category: 'action', branches: [null], defaults: () => ({ add: [], remove: [] }) },
    update_attribute: { icon: Pencil, category: 'action', branches: [null], defaults: () => ({ key: '', value: '' }) },
    notify_team: { icon: Bell, category: 'action', branches: [null, 'failed'], defaults: () => ({ channel: 'email', to_owners: true, recipients: [], message: '', template_key: 'team_alert' }) },
    webhook: { icon: Webhook, category: 'action', branches: [null, 'failed'], defaults: () => ({ url: '' }) },
    exit: { icon: Flag, category: 'control', branches: [], defaults: () => ({}) },
    give_points: { icon: Award, category: 'action', branches: [null], defaults: () => ({ points: 100 }) },
    give_wallet: { icon: Wallet, category: 'action', branches: [null], defaults: () => ({ amount: '10000' }) },
    assign_agent: { icon: UserCheck, category: 'chat', branches: [null, 'failed'], defaults: () => ({ mode: 'auto' }) },
    lead_stage: { icon: Briefcase, category: 'action', branches: [null, 'failed'], defaults: () => ({ stage: 'contacted' }) },
    crm_task: { icon: ListTodo, category: 'action', branches: [null], defaults: () => ({ title: '', kind: 'task', due_in: { value: 1, unit: 'days' }, assign: 'lead_owner' }) },
    lead_followup: { icon: Sparkles, category: 'action', branches: [null, 'failed'], defaults: () => ({ channels: ['whatsapp', 'email'], step: 1 }) },
    ai_reactivate: { icon: Sunrise, category: 'action', branches: [null, 'failed'], defaults: AI_REACTIVATE_DEFAULTS },
    chat_reply: { icon: Reply, category: 'action', branches: [null, 'failed'], defaults: () => ({ text: '' }) },
    // «Enviar un formulario» (0.81.0): agendar, cotizar o calificar dentro de WhatsApp.
    chat_form: { icon: ClipboardList, category: 'action', branches: [null, 'failed'], defaults: () => ({ form: null, source_id: null }) },
    // Lo que le hace al chat (0.93.0, `ChatStepHandler`): si no se puede, el paso se salta y sigue; no tiene salida de «Falló».
    chat_close: { icon: CheckCheck, category: 'chat', branches: [null], defaults: () => ({ outcome: null }) },
    chat_pending: { icon: AlarmClock, category: 'chat', branches: [null], defaults: () => ({ mode: 'tomorrow' }) },
    chat_label: { icon: Tags, category: 'chat', branches: [null], defaults: () => ({ add: [], remove: [] }) },
    chat_note: { icon: StickyNote, category: 'chat', branches: [null], defaults: () => ({ text: '' }) },
    chat_ai: { icon: Bot, category: 'chat', branches: [null], defaults: () => ({ mode: 'auto' }) },
};

export const PALETTE: { category: Category; types: string[] }[] = [
    { category: 'wait', types: ['wait', 'wait_event'] },
    { category: 'logic', types: ['condition', 'ab_split', 'channel_split'] },
    {
        category: 'action',
        types: ['send_whatsapp', 'send_email', 'send_sms', 'send_push', 'chat_reply', 'chat_form', 'lead_followup', 'ai_reactivate', 'coupon', 'tag', 'update_attribute', 'notify_team', 'webhook', 'give_points', 'give_wallet', 'lead_stage', 'crm_task'],
    },
    { category: 'chat', types: ['assign_agent', 'chat_label', 'chat_note', 'chat_pending', 'chat_close', 'chat_ai'] },
    { category: 'control', types: ['exit'] },
];

export const CHANNEL_ICON: Record<string, LucideIcon> = { whatsapp: MessageCircle, email: Mail, sms: MessageSquareText, push: BellRing, none: Radio };

export function metaOf(type: string): NodeMeta {
    return NODE_META[type] ?? { icon: Radio, category: 'action', branches: [null], defaults: () => ({}) };
}

/** La salida de quien compra sin descuento, en un «Cupón» solo para quien lo necesita (0.94.0, `NodeTypes::NOT_NEEDED`). */
export const NOT_NEEDED = 'not_needed';

/** El paso de WhatsApp que, con el chat abierto, sale como mensaje del chat (0.94.0, `chat_when_open`). */
export const chatWhenOpen = (node: GraphNode): boolean => node.type === 'send_whatsapp' && node.config.chat_when_open === true;

/** ¿Es un paso «Cupón» que solo le da el cupón a quien lo necesita? */
export function couponIfNeeded(node: Pick<GraphNode, 'type' | 'config'>): boolean {
    return node.type === 'coupon' && node.config.only_if_needed === true;
}

/** Ramas de un nodo con su configuración actual. */
export function branchesOf(node: Pick<GraphNode, 'type' | 'config'>): (string | null)[] {
    const meta = metaOf(node.type);
    if (meta.branches !== 'dynamic') {
        return couponIfNeeded(node) ? [...meta.branches, NOT_NEEDED] : meta.branches;
    }
    if (node.type === 'ab_split') {
        const variants = Array.isArray(node.config.variants) ? (node.config.variants as { key?: string }[]) : [];
        return variants.map((v) => v.key ?? '');
    }
    const channels = Array.isArray(node.config.channels) ? (node.config.channels as string[]) : [];
    return [...channels, 'none'];
}

/** Etiqueta de una rama («Sí», «Falló», «Variante A», «WhatsApp»…). */
export function branchLabel(t: TFunction, type: string, branch: string | null): string {
    if (branch === null) {
        return t('flows.branches.next');
    }
    if (type === 'ab_split') {
        return t('flows.branches.variant', { key: branch.toUpperCase() });
    }
    if (type === 'channel_split') {
        return t(`flows.channels.${branch}`);
    }
    if (branch === 'failed' && (type === 'assign_agent' || type === 'lead_stage')) {
        return t('flows.branches.notDone');
    }
    return t(`flows.branches.${branch}`);
}

/** Texto de un valor de configuración (solo cadenas y números). */
const s = (v: unknown): string => (typeof v === 'string' ? v : typeof v === 'number' ? String(v) : '');

const num = (v: unknown, fallback = 0) => (typeof v === 'number' ? v : typeof v === 'string' && v !== '' && !Number.isNaN(Number(v)) ? Number(v) : fallback);

/** Duración legible: «3 horas». */
export function durationText(t: TFunction, d: unknown): string {
    const value = num((d as { value?: unknown } | null)?.value, 0);
    const unit = s((d as { unit?: unknown } | null)?.unit) || 'hours';
    return t(`flows.units.${unit}`, { count: value });
}

/** Una línea que dice qué hace el nodo con su configuración. */
export function summarize(t: TFunction, node: GraphNode, options: FlowOptions | undefined, trigger?: Trigger): string {
    const c = node.config;
    switch (node.type) {
        case 'trigger':
            return trigger ? triggerText(t, trigger, options) : '';
        case 'wait':
            if (c.mode === 'until_date') {
                return untilDateText(t, c);
            }
            if (c.mode === 'until_time') {
                const days = Array.isArray(c.weekdays) && c.weekdays.length > 0 && c.weekdays.length < 7 ? (c.weekdays as number[]).map((d) => t(`flows.weekdaysShort.${d}`)).join(', ') : t('flows.summary.everyDay');
                return t('flows.summary.untilTime', { hour: String(num(c.hour, 9)).padStart(2, '0'), minute: String(num(c.minute, 0)).padStart(2, '0'), days });
            }
            return t('flows.summary.wait', { duration: durationText(t, c.duration) });
        case 'wait_event':
            return t('flows.summary.waitEvent', { event: eventLabel(t, s(c.event)), duration: durationText(t, c.timeout) });
        case 'condition':
            if (c.mode === 'date') {
                return t('flows.summary.dateCondition', { duration: durationText(t, c.offset), anchor: anchorText(t, c) });
            }
            if (c.mode === 'context') {
                return t('flows.summary.contextCondition', { path: s(c.path), value: s(c.value) });
            }
            if (c.mode === 'says') {
                return s(c.phrase) === '' ? t('flows.canvas.summary.pickCondition') : t(...phraseText('flows.summary.saysCondition', s(c.phrase)));
            }
            return t('flows.summary.segmentCondition', { count: Array.isArray((c.definition as { conditions?: unknown[] } | undefined)?.conditions) ? (c.definition as { conditions: unknown[] }).conditions.length : 0 });
        case 'ab_split':
            return (Array.isArray(c.variants) ? (c.variants as { key: string; weight: number }[]) : []).map((v) => `${v.key.toUpperCase()} ${v.weight}%`).join(' · ');
        case 'channel_split':
            return (Array.isArray(c.channels) ? (c.channels as string[]) : []).map((ch) => t(`flows.channels.${ch}`)).join(' → ');
        case 'send_whatsapp':
        case 'send_email':
        case 'send_sms': {
            const template = options?.templates.find((tpl) => tpl.id === c.template_id || (tpl.library_key !== null && tpl.library_key === c.template_key));
            const name = template?.name ?? (typeof c.template_key === 'string' ? templateKeyName(t, c.template_key) : null);
            // El tipo (marketing, utilidad) lo dice el detalle del paso (describe.ts), no se repite aquí.
            return name ?? t('flows.summary.noTemplate');
        }
        case 'send_push':
            // El título con las variables en palabras; el texto lo muestra el paso (describe.ts).
            return messageExcerpt(t, s(c.title), 60) ?? t('flows.summary.noPush');
        case 'coupon':
            return c.kind === 'free_shipping'
                ? t('flows.summary.couponShipping', { days: num(c.expires_in_days, 7) })
                : t(c.kind === 'percent' ? 'flows.summary.couponPercent' : 'flows.summary.couponFixed', { amount: s(c.amount), days: num(c.expires_in_days, 7) });
        case 'tag': {
            const add = Array.isArray(c.add) ? (c.add as string[]) : [];
            const remove = Array.isArray(c.remove) ? (c.remove as string[]) : [];
            return [add.length ? `+ ${add.join(', ')}` : '', remove.length ? `− ${remove.join(', ')}` : ''].filter(Boolean).join(' · ') || t('flows.summary.noTags');
        }
        case 'update_attribute':
            return s(c.key) !== '' ? `${s(c.key)} = ${s(c.value)}` : t('flows.summary.noAttribute');
        case 'notify_team':
            return s(c.message) || t('flows.summary.noMessage');
        case 'webhook':
            return s(c.url) || t('flows.summary.noUrl');
        case 'give_points':
            return num(c.points, 0) > 0 ? t('loyalty.flowNode.summaryPoints', { count: num(c.points, 0) }) : t('loyalty.flowNode.missing');
        case 'give_wallet':
            return Number(s(c.amount)) > 0 ? t('loyalty.flowNode.summaryWallet', { amount: formatNumber(Number(s(c.amount))) }) : t('loyalty.flowNode.missing');
        case 'assign_agent': {
            if (c.mode === 'other') return t('flows.summary.assignOther');
            if (c.mode === 'team') {
                const team = options?.chat?.teams.find((m) => m.id === c.team_id);
                return team ? t('flows.summary.assignTeam', { name: team.name }) : t(s(c.team_id) === '' ? 'flows.summary.pickTeam' : 'flows.summary.goneTeam');
            }
            if (c.mode !== 'user') return t('flows.summary.assignAuto');
            const person = options?.team?.find((m) => m.id === c.user_id);
            return person ? t('flows.summary.assignUser', { name: person.name }) : t('flows.summary.pickPerson');
        }
        case 'lead_stage': {
            const stage = options?.lead_stages?.find((st) => st.key === c.stage);
            return s(c.stage) !== '' ? t('flows.summary.leadStage', { stage: stage?.label ?? s(c.stage) }) : t('flows.summary.pickStage');
        }
        case 'crm_task': {
            const title = s(c.title);
            if (title === '') return t('flows.summary.noTask');
            const text = c.due_in ? t('flows.summary.task', { title, duration: durationText(t, c.due_in) }) : t('flows.summary.taskToday', { title });
            return c.kind === 'call' ? t('flows.summary.call', { title: text }) : text;
        }
        case 'lead_followup': {
            const channels = (Array.isArray(c.channels) ? (c.channels as string[]) : []).map((ch) => t(`flows.channels.${ch}`)).join(' → ');
            return t('flows.summary.followUp', { step: num(c.step, 1), channels });
        }
        case 'ai_reactivate':
            return aiReactivateSummary(t, c);
        case 'chat_reply':
            return s(c.text) || t('flows.summary.noReply');
        case 'chat_form':
            return s(c.source_id) ? t(`channels.forms.kinds.${s(c.form)}`, { defaultValue: '' }) : t('channels.forms.choose');
        case 'chat_close': {
            const outcome = options?.chat?.outcomes.find((o) => o.key === c.outcome);
            if (outcome) return t('flows.summary.chatCloseAs', { name: outcome.name });
            return t(closeMissing(node, options) ? 'flowsWaiting.chat.outcomePick' : 'flows.summary.chatClose');
        }
        case 'chat_pending':
            return c.mode === 'tomorrow' ? t('flows.summary.chatPendingTomorrow') : t('flows.summary.chatPendingFor', { duration: durationText(t, c.duration) });
        case 'chat_label': {
            const add = Array.isArray(c.add) ? (c.add as string[]) : [];
            const remove = Array.isArray(c.remove) ? (c.remove as string[]) : [];
            return [add.length ? `+ ${add.join(', ')}` : '', remove.length ? `− ${remove.join(', ')}` : ''].filter(Boolean).join(' · ') || t('flows.summary.chatLabelNone');
        }
        case 'chat_note':
            return messageExcerpt(t, s(c.text), 120) ?? t('flows.summary.chatNoteNone');
        case 'chat_ai':
            return t(c.mode === 'off' ? 'flows.summary.chatAiOff' : 'flows.summary.chatAiOn');
        case 'exit':
            return t('flows.summary.exit');
        default:
            return metaOf(node.type).phase ? t('flows.summary.comingPhase', { phase: metaOf(node.type).phase }) : '';
    }
}

/** «Cerrar el chat» sin decir cómo terminó cuando el negocio lo pide, o con un resultado que ya no está en su lista (0.93.0). */
export function closeMissing(node: Pick<GraphNode, 'config'>, options: FlowOptions | undefined): boolean {
    const outcome = s(node.config.outcome);
    return outcome === '' ? options?.chat?.outcome_mode === 'required' : options?.chat !== undefined && !options.chat.outcomes.some((o) => o.key === outcome);
}

/** «la cita» o «la fecha del evento»: la fecha de referencia de una espera o una condición por fecha. */
export function anchorText(t: TFunction, c: Record<string, unknown>): string {
    if (c.anchor === 'prop') {
        const path = s(c.path);
        return path === '' ? t('flows.anchors.propEmpty') : t(`flows.anchors.paths.${path.replace(/\./g, '_')}`, { defaultValue: t('flows.anchors.prop', { path }) });
    }
    return t('flows.anchors.appointment');
}

/** «Espera hasta 48 horas antes de la cita». */
export function untilDateText(t: TFunction, c: Record<string, unknown>): string {
    const anchor = anchorText(t, c);
    const value = num((c.offset as { value?: unknown } | null)?.value, 0);
    if (value <= 0) {
        return t('flows.summary.untilDateExact', { anchor });
    }
    return t(c.direction === 'after' ? 'flows.summary.untilDateAfter' : 'flows.summary.untilDateBefore', { duration: durationText(t, c.offset), anchor });
}

export { eventLabel };

/**
 * «Segunda compra» en palabras con el número real de la tienda (revisión M4): el disparador busca a quien hizo su
 * primera compra hace (lo normal − el desfase) días, igual que `DateTriggersCommand`. Sin el dato, sin número.
 */
export function secondPurchaseText(t: TFunction, offsetDays: number | undefined, hour: string, normal: FlowOptions['second_purchase']): string {
    if (!normal) return t('flows.triggerText.secondPurchaseUnknown', { hour });
    const count = Math.max(1, normal.days - (offsetDays ?? 0));
    return t(normal.measured ? 'flows.triggerText.secondPurchase' : 'flows.triggerText.secondPurchaseEstimate', { count, hour });
}

/** El nombre legible de un texto de la biblioteca por su clave («Carrito abandonado · recordatorio por WhatsApp»), nunca la clave. */
export function templateKeyName(t: TFunction, key: string): string {
    return t(`flows.templateKeys.${key}`, { defaultValue: t('flows.summary.libraryText') });
}

export function triggerText(t: TFunction, trigger: Trigger, options?: FlowOptions): string {
    switch (trigger.type) {
        case 'event':
            return trigger.event ? t('flows.triggerText.event', { event: eventLabel(t, trigger.event) }) : t('flows.triggerText.pick');
        case 'segment': {
            const segment = options?.segments.find((s) => s.id === trigger.segment_id);
            return t(trigger.on === 'exited' ? 'flows.triggerText.segmentExited' : 'flows.triggerText.segmentEntered', { name: segment?.name ?? '…' });
        }
        case 'date':
            if (trigger.attribute === 'second_purchase_due') {
                return secondPurchaseText(t, trigger.offset_days, String(trigger.hour).padStart(2, '0'), options?.second_purchase);
            }
            return trigger.attribute
                ? t('flows.triggerText.date', { attribute: t(`flows.dateAttributes.${trigger.attribute}`), offset: offsetText(t, trigger.offset_days), hour: String(trigger.hour).padStart(2, '0') })
                : t('flows.triggerText.pick');
        case 'threshold':
            return trigger.metric ? t('flows.triggerText.threshold', { metric: t(`flows.metrics.${trigger.metric}`), operator: t(`flows.operators.${trigger.operator}`), value: trigger.value ?? '' }) : t('flows.triggerText.pick');
        case 'watch':
            return trigger.moment ? [watchSay(t, trigger, durationText(t, trigger.for), options), ...watchExtras(t, trigger, options)].join(', ') : t('flows.triggerText.pick');
        case 'says':
            return trigger.phrase.trim() !== '' ? t(...phraseText('flows.triggerText.says', trigger.phrase)) : t('flows.triggerText.pick');
        case 'manual':
            return t('flows.triggerText.manual');
        case 'webhook':
            return t('flows.triggerText.webhook');
        default:
            return t('flows.triggerText.pick');
    }
}

function offsetText(t: TFunction, days: number): string {
    if (days === 0) {
        return t('flows.offset.same');
    }
    return days < 0 ? t('flows.offset.before', { count: -days }) : t('flows.offset.after', { count: days });
}
