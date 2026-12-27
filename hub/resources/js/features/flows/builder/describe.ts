import type { TFunction } from 'i18next';
import { describe as describeSegment } from '@/features/segments/humanize';
import { pushNodeConfig, pushNodeProblems } from '@/features/onsite/push/push';
import type { Group } from '@/features/segments/types';
import { branchLabel, chatWhenOpen, closeMissing, couponIfNeeded, durationText, eventLabel, summarize } from '../catalog';
import { completeGroup } from '../definition';
import type { FlowOptions, Goal, GraphNode, Trigger } from '../types';
import { watchExtras, watchSay } from '../watchText';
import { messageExcerpt, stepTemplate } from './messagePreview';

/*
 * Lo que el lienzo y la lista del celular dicen de cada paso, en palabras del dueño:
 * qué es (título), qué hace con su configuración (resumen), datos de apoyo y si le falta algo.
 * Los tipos sin un caso propio usan el resumen del catálogo.
 */

export interface NodeDescription {
    title: string;
    summary: string;
    details: string[];
    /** Le falta algo para funcionar (plantilla, condición, URL…): el resumen lo dice. */
    incomplete: boolean;
    /** Pasos de envío: el comienzo del mensaje con las variables en palabras (M3); null si aún no tiene texto. */
    message?: string | null;
}

export interface DescribeContext {
    options: FlowOptions | undefined;
    trigger?: Trigger | undefined;
    goal?: Goal | null | undefined;
}

const str = (v: unknown): string => (typeof v === 'string' ? v : typeof v === 'number' ? String(v) : '');

function host(url: string): string {
    try {
        return new URL(url).host || url;
    } catch {
        return url;
    }
}

function conditionText(t: TFunction, c: Record<string, unknown>, options: FlowOptions | undefined): { text: string; incomplete: boolean } {
    if (c.mode === 'context') {
        const path = str(c.path);
        if (path === '') {
            return { text: t('flows.canvas.summary.pickCondition'), incomplete: true };
        }
        const field = t(`flows.canvas.paths.${path.replace(/\./g, '_')}`, { defaultValue: path.split('.').at(-1) ?? path });
        const operator = t(`flows.operators.${str(c.operator) || 'eq'}`);
        // El botón de una plantilla se dice con su texto («Sí, confirmo»), no con su código interno (`cod_confirm`).
        const raw = str(c.value);
        const value = path === 'last_event.props.button_payload' ? t(`flows.canvas.payloads.${raw}`, { defaultValue: raw }) : raw;
        return { text: t('flows.canvas.summary.question', { text: c.operator === 'exists' ? `${field} ${operator}` : `${field} ${operator} «${value}»` }), incomplete: false };
    }
    const definition = c.definition as Group | undefined;
    if (!definition || !Array.isArray(definition.conditions) || definition.conditions.length === 0) {
        return { text: t('flows.canvas.summary.pickCondition'), incomplete: true };
    }
    const names = Object.fromEntries((options?.segments ?? []).map((s) => [s.id, s.name]));
    return { text: t('flows.canvas.summary.question', { text: describeSegment(t, completeGroup(definition), names) }), incomplete: false };
}

export function describeNode(t: TFunction, node: GraphNode, ctx: DescribeContext): NodeDescription {
    const c = node.config;
    const title = t(`flows.nodes.${node.type}`, { defaultValue: node.type });
    const base = (summary: string, incomplete = false, details: string[] = []): NodeDescription => ({ title, summary, details, incomplete });

    switch (node.type) {
        case 'trigger': {
            const trigger = ctx.trigger;
            const missing = !trigger || trigger.type === null || (trigger.type === 'event' && !trigger.event) || (trigger.type === 'segment' && !trigger.segment_id) || (trigger.type === 'says' && trigger.phrase.trim() === '');
            const details = ctx.goal ? [t('flows.canvas.details.goal', { event: eventLabel(t, ctx.goal.event) })] : [t('flows.canvas.details.noGoal')];
            // «Cuando algo no pasa» (0.93.0): lo principal arriba; en qué horario, canales y equipos, en el renglón de apoyo.
            if (trigger?.type === 'watch') {
                return base(watchSay(t, trigger, durationText(t, trigger.for), ctx.options), trigger.moment === null, [...watchExtras(t, trigger, ctx.options), ...details]);
            }
            return base(trigger ? summarize(t, node, ctx.options, trigger) : t('flows.triggerText.pick'), missing, details);
        }
        case 'send_whatsapp':
        case 'send_email':
        case 'send_sms': {
            const missing = !c.template_id && !c.template_key;
            const kind = str(c.kind) || 'marketing';
            const template = stepTemplate(node, ctx.options?.templates);
            const message = template ? messageExcerpt(t, template.channel === 'email' ? (template.subject ?? template.preview) : template.preview) : null;
            const details = missing ? [] : [t(`flows.canvas.details.kind.${kind}`, { defaultValue: t(`flows.kinds.${kind}`) })];
            // El número elegido en el paso (0.77.0); en automático no se dice nada.
            const number = node.type === 'send_whatsapp' ? ctx.options?.whatsapp_numbers?.find((n) => n.id === c.channel_account_id) : undefined;
            if (number) details.push(t('flows.canvas.details.number', { name: number.name }));
            if (chatWhenOpen(node) && template?.chat_fits !== false) details.push(t('openChat.step.label'));
            return { ...base(summarize(t, node, ctx.options), missing, details), message };
        }
        case 'send_push': {
            // El aviso del navegador: el título en el resumen, el texto como mensaje y a dónde lleva.
            const cfg = pushNodeConfig(c);
            const incomplete = pushNodeProblems(c).length > 0;
            return { ...base(summarize(t, node, ctx.options), incomplete, [t(`flows.pushNode.goes.${cfg.link}`)]), message: messageExcerpt(t, cfg.body) };
        }
        case 'wait':
            if (c.mode === 'until_date') {
                const missing = c.anchor === 'prop' && str(c.path) === '';
                return base(summarize(t, node, ctx.options), missing, [t(c.if_past === 'exit' ? 'flows.canvas.details.ifPastExit' : 'flows.canvas.details.ifPastContinue')]);
            }
            return base(summarize(t, node, ctx.options));
        case 'condition': {
            if (c.mode === 'date') {
                const missing = c.anchor === 'prop' && str(c.path) === '';
                return base(summarize(t, node, ctx.options), missing);
            }
            if (c.mode === 'says') {
                return base(summarize(t, node, ctx.options), str(c.phrase).trim() === '', c.exit_if_no === true ? [t('flows.canvas.details.exitIfNo')] : []);
            }
            const { text, incomplete } = conditionText(t, c, ctx.options);
            return base(text, incomplete, c.exit_if_no === true ? [t('flows.canvas.details.exitIfNo')] : []);
        }
        case 'wait_event': {
            const filters = Array.isArray(c.filters) ? c.filters.length : 0;
            return base(summarize(t, node, ctx.options), str(c.event) === '', filters > 0 ? [t('flows.canvas.details.filters', { count: filters })] : []);
        }
        case 'channel_split':
            return base(summarize(t, node, ctx.options), false, [t('flows.canvas.details.channelSplit')]);
        case 'coupon':
            return base(summarize(t, node, ctx.options), false, couponIfNeeded(node) ? [t('couponNeed.step.label')] : []);
        case 'notify_team': {
            const channel = t(`flows.channels.${str(c.channel) || 'email'}`);
            return base(summarize(t, node, ctx.options), false, [
                c.to_owners === false ? t('flows.canvas.details.notifyOthers', { channel }) : t('flows.canvas.details.notifyOwners', { channel }),
            ]);
        }
        case 'webhook': {
            const url = str(c.url);
            return base(url === '' ? t('flows.summary.noUrl') : t('flows.canvas.summary.webhook', { host: host(url) }), url === '');
        }
        case 'update_attribute':
            return base(summarize(t, node, ctx.options), str(c.key) === '');
        case 'tag': {
            const empty = (!Array.isArray(c.add) || c.add.length === 0) && (!Array.isArray(c.remove) || c.remove.length === 0);
            return base(summarize(t, node, ctx.options), empty);
        }
        case 'crm_task':
            return base(summarize(t, node, ctx.options), str(c.title) === '');
        case 'lead_stage':
            return base(summarize(t, node, ctx.options), str(c.stage) === '');
        case 'chat_form':
            return base(summarize(t, node, ctx.options), str(c.source_id) === '');
        case 'assign_agent':
            return base(
                summarize(t, node, ctx.options),
                (c.mode === 'user' && !c.user_id) || (c.mode === 'team' && (str(c.team_id) === '' || (ctx.options?.chat !== undefined && !ctx.options.chat.teams.some((m) => m.id === c.team_id)))),
            );
        case 'chat_close':
            return base(summarize(t, node, ctx.options), closeMissing(node, ctx.options));
        case 'chat_label': {
            const empty = (!Array.isArray(c.add) || c.add.length === 0) && (!Array.isArray(c.remove) || c.remove.length === 0);
            return base(summarize(t, node, ctx.options), empty);
        }
        case 'chat_note':
            return base(summarize(t, node, ctx.options), str(c.text).trim() === '');
        default:
            return base(summarize(t, node, ctx.options));
    }
}

/** Eventos de espera con nombre propio para sus dos salidas («Compró / No compró»). */
const EVENT_BRANCHES: Record<string, string> = {
    'order.paid': 'bought',
    'order.created': 'bought',
    'order.completed': 'bought',
    'message.opened': 'opened',
    'message.read': 'read',
    'message.clicked': 'clicked',
    'message.replied': 'replied',
    'whatsapp.inbound': 'replied',
    'social.inbound': 'replied',
    'email.inbound': 'replied',
    'form.submitted': 'submitted',
};

/** Nombre de una salida de un paso, con el contexto del paso cuando ayuda. */
export function branchText(t: TFunction, node: Pick<GraphNode, 'type' | 'config'>, branch: string | null): string {
    if (node.type === 'condition' && node.config.mode === 'date' && (branch === 'yes' || branch === 'no')) {
        return t(`flows.canvas.dateBranches.${branch}`);
    }
    if (node.type === 'wait_event' && (branch === 'event' || branch === 'timeout')) {
        const kind = EVENT_BRANCHES[str(node.config.event)];
        if (kind !== undefined) {
            return t(`flows.canvas.eventBranches.${kind}.${branch}`);
        }
    }
    return branchLabel(t, node.type, branch);
}

/**
 * Etiqueta de una conexión: la de las ramas con nombre (Sí/No, Compró/No compró, Si no se envía…).
 * La salida normal («Siguiente») no la lleva: es el camino de siempre.
 */
export function edgeLabel(t: TFunction, node: Pick<GraphNode, 'type' | 'config'>, branch: string | null): string | null {
    return branch === null ? null : branchText(t, node, branch);
}
