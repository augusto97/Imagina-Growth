import type { TFunction } from 'i18next';
import { formatMoney, formatNumber } from '@/lib/format';
import i18n from '@/lib/i18n';
import { anchorText, branchesOf, couponIfNeeded, durationText, eventLabel, metaOf } from './catalog';
import { handleOf } from './graph';
import type { Graph, GraphNode } from './types';

/*
 * «Qué va a salir» (0.84.0, revisiones M14 y U6): los mensajes que un recorrido le manda a la persona, cada uno con su momento
 * contado desde que entra. El mismo mensaje por otro canal (el correo si el WhatsApp no se puede, o «Elegir canal») es uno solo.
 */

/** Los pasos que le llegan a la persona y cómo se nombran (`flows.moments.sends`). */
export const SENDS: Record<string, string> = {
    send_whatsapp: 'whatsapp',
    send_email: 'email',
    send_sms: 'sms',
    send_push: 'push',
    lead_followup: 'followup',
    ai_reactivate: 'reactivate',
    chat_reply: 'reply',
    chat_form: 'form',
};

const MINUTES: Record<string, number> = { minutes: 1, hours: 60, days: 1440 };

/** Minutos desde que empieza o, si algo lo mueve (una fecha, una hora del día, algo que hace la persona), desde ahí. */
export interface When {
    from: GraphNode | null;
    minutes: number;
}

export interface SendMoment {
    when: When;
    /** El mismo mensaje por cada canal: sale por el primero que se pueda. */
    sends: GraphNode[];
    /** Sale uno de varios: depende de una condición o de la versión que le tocó. */
    choice: boolean;
}

interface Arrival extends When {
    id: string;
    /** El mensaje al que se suma este envío si es el mismo por otro canal. */
    joins: string | null;
    /** La condición que decidió este camino, mientras no pase tiempo ni salga otro mensaje. */
    choice: string | null;
}

function minutesOf(duration: unknown): number {
    const d = duration as { value?: unknown; unit?: unknown } | null | undefined;
    const value = Number(d?.value ?? 0);
    return Number.isFinite(value) ? value * (MINUTES[typeof d?.unit === 'string' ? d.unit : 'hours'] ?? 60) : 0;
}

/** Cómo sigue la cuenta al salir de un paso por una de sus ramas. */
function leave(node: GraphNode, branch: string | null, at: Arrival, group: string): Omit<Arrival, 'id'> {
    const c = node.config;
    const later = { joins: null, choice: null };
    if (node.type === 'wait') {
        if (c.mode === 'until_date') return { ...later, from: node, minutes: minutesOf(c.offset) * (c.direction === 'after' ? 1 : -1) };
        if (c.mode === 'until_time') return { ...later, from: node, minutes: 0 };
        return { ...later, from: at.from, minutes: at.minutes + minutesOf(c.duration) };
    }
    if (node.type === 'wait_event') {
        return branch === 'event' ? { ...later, from: node, minutes: 0 } : { ...later, from: at.from, minutes: at.minutes + minutesOf(c.timeout) };
    }
    const same = { from: at.from, minutes: at.minutes };
    if (node.type in SENDS) return branch === 'failed' ? { ...same, joins: group, choice: at.choice } : { ...same, ...later };
    if (node.type === 'channel_split') return { ...same, joins: at.joins ?? node.id, choice: at.choice };
    // Un cupón solo para quien lo necesita también reparte: a quien compra sin descuento le puede tocar otro mensaje (0.94.0).
    if (node.type === 'condition' || node.type === 'ab_split' || couponIfNeeded(node)) return { ...same, joins: at.joins, choice: at.choice ?? node.id };
    return { ...same, joins: at.joins, choice: at.choice };
}

/** Cada paso con el momento en que se llega a él, en el orden en que pasan: a uno con dos caminos se llega por el más corto. */
function* arrivals(graph: Graph): Generator<{ node: GraphNode; at: Arrival; group: string }> {
    const byId = new Map(graph.nodes.map((n) => [n.id, n]));
    const seen = new Set<string>();
    const pending: Arrival[] = [{ id: 'trigger', from: null, minutes: 0, joins: null, choice: null }];
    while (pending.length > 0) {
        // Primero lo que pasa antes: a un paso con dos caminos se llega por el más corto.
        const next = pending.reduce((best, a) => (a.from === null && (best.from !== null || a.minutes < best.minutes) ? a : best));
        pending.splice(pending.indexOf(next), 1);
        const node = byId.get(next.id);
        if (!node || seen.has(node.id)) continue;
        seen.add(node.id);
        const group = next.joins ?? node.id;
        yield { node, at: next, group };
        for (const branch of branchesOf(node)) {
            const to = graph.edges.find((e) => e.from === node.id && handleOf(e.branch) === handleOf(branch))?.to;
            if (to !== undefined) pending.push({ id: to, ...leave(node, branch, next, group) });
        }
    }
}

/** Los mensajes de un recorrido en el orden en que salen; lo que depende de una fecha o de la persona, al final. */
export function sendMoments(graph: Graph): SendMoment[] {
    const groups = new Map<string, SendMoment & { by: string | null }>();
    for (const { node, at, group } of arrivals(graph)) {
        if (!(node.type in SENDS)) continue;
        const moment = groups.get(group) ?? { when: { from: at.from, minutes: at.minutes }, sends: [], choice: false, by: at.choice };
        groups.set(group, { ...moment, sends: [...moment.sends, node] });
    }
    const moments = [...groups.values()];
    return moments.map(({ by, ...m }) => ({ ...m, choice: by !== null && moments.filter((o) => o.by === by).length > 1 }));
}

export interface StepMoment {
    node: GraphNode;
    when: When;
    /** Depende de una pregunta o de que un mensaje no haya podido salir: no le pasa a todos. */
    choice: boolean;
}

/** ¿Se llega de un paso a otro? */
function reaches(graph: Graph, from: string, to: string, seen = new Set<string>()): boolean {
    if (from === to) return true;
    if (seen.has(from)) return false;
    seen.add(from);
    return graph.edges.some((e) => e.from === from && reaches(graph, e.to, to, seen));
}

/** ¿Una pregunta de antes puede llevar por otro camino que no pasa por este paso? La que solo decide si sigue o termina no cuenta, igual que en los mensajes. */
function depends(graph: Graph, id: string): boolean {
    const ends = new Set(graph.nodes.filter((n) => n.type === 'exit').map((n) => n.id));
    return graph.nodes
        .filter((n) => n.type === 'condition' || n.type === 'ab_split')
        .map((question) => graph.edges.filter((e) => e.from === question.id && !ends.has(e.to)).map((e) => reaches(graph, e.to, id)))
        .some((ways) => ways.includes(true) && ways.includes(false));
}

/**
 * Lo que un recorrido hace además de escribirle a la persona (0.93.0): pasar o cerrar el chat, crear una tarea, avisar al equipo, etiquetar. Las esperas y
 * las preguntas son el camino, y el cupón se dice aparte.
 */
export function stepMoments(graph: Graph): StepMoment[] {
    return [...arrivals(graph)]
        .filter(({ node }) => ['action', 'chat'].includes(metaOf(node.type).category) && !(node.type in SENDS) && node.type !== 'coupon')
        .map(({ node, at }) => ({ node, when: { from: at.from, minutes: at.minutes }, choice: at.joins !== null || depends(graph, node.id) }));
}

/** «cupón del 15 %», «cupón de $20.000» o «cupón de envío gratis»: lo que da un paso «Generar cupón». */
export function couponText(t: TFunction, { config: c }: GraphNode, currency: string, locale: string): string {
    if (c.kind === 'free_shipping') return t('flows.moments.coupon.shipping');
    const amount = Number(c.amount ?? 0);
    return c.kind === 'percent' ? t('flows.moments.coupon.percent', { amount: formatNumber(amount, locale) }) : t('flows.moments.coupon.fixed', { amount: formatMoney(amount, currency, locale) });
}

/** «35 minutos», «4 horas», «2 días»: en la unidad que mejor se lee. */
function spanText(t: TFunction, minutes: number): string {
    const hours = Math.round(minutes / 60);
    if (minutes < 60 || (minutes < 180 && minutes % 60 !== 0)) return durationText(t, { value: minutes, unit: 'minutes' });
    return hours < 24 ? durationText(t, { value: hours, unit: 'hours' }) : durationText(t, { value: Math.round(minutes / 1440), unit: 'days' });
}

/** «1 hora después», «2 días antes de la cita», «Cuando pasa «Escribió por WhatsApp»». */
export function whenText(t: TFunction, { from, minutes }: When): string {
    const duration = spanText(t, Math.abs(minutes));
    if (from === null) return minutes === 0 ? t('flows.moments.start') : t('flows.moments.after', { duration });
    if (from.type === 'wait_event') {
        const event = eventLabel(t, typeof from.config.event === 'string' ? from.config.event : '');
        return minutes === 0 ? t('flows.triggerText.event', { event }) : t('flows.moments.afterEvent', { duration, event });
    }
    if (from.config.mode === 'until_time') {
        const time = [from.config.hour ?? 9, from.config.minute ?? 0].map((v) => String(Number(v)).padStart(2, '0')).join(':');
        return minutes === 0 ? t('flows.moments.atTime', { time }) : t('flows.moments.afterTime', { duration, time });
    }
    const anchor = anchorText(t, from.config);
    if (minutes === 0) return t('flows.moments.onDate', { anchor });
    return t(minutes < 0 ? 'flows.moments.beforeDate' : 'flows.moments.afterDate', { duration, anchor });
}

/** «WhatsApp o, si no se puede, correo». */
export function channelsText(t: TFunction, sends: GraphNode[]): string {
    const names = [...new Set(sends.map((n) => t(`flows.moments.sends.${SENDS[n.type] ?? 'whatsapp'}`)))];
    const first = names[0] ?? '';
    const others = names.slice(1);
    const text = others.length === 0 ? first : t('flows.moments.orElse', { first, others: new Intl.ListFormat(i18n.language, { type: 'disjunction' }).format(others) });
    return text.charAt(0).toUpperCase() + text.slice(1);
}
