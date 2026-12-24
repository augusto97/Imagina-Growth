import { sendMoments } from './moments';
import type { FlowOptions, Graph, GraphNode, Trigger } from './types';
import { secondsOf, watchOption } from './watchText';

/*
 * Cuánto lleva callado el cliente cuando sale un mensaje (0.93.0, docs/diseno/reglas-y-ritmo.md §2). Con eso, el constructor dice al armarlo, no
 * después, que una promoción a quien está chateando espera (`ChatGuard`) y que un texto libre ya no sale pasadas 24 horas.
 */

/** Desde aquí el cliente acaba de escribir. */
const WROTE = ['message.replied', 'whatsapp.inbound', 'social.inbound'];

/** Sale solo si el cliente escribió hace menos de esto. */
const WINDOW_HOURS = 24;

/** Los que son promoción o no según su tipo, y los que siempre lo son. */
const BY_KIND = ['send_whatsapp', 'send_email', 'send_sms'];
const ALWAYS = ['lead_followup', 'ai_reactivate'];

/** Horas desde lo último que escribió el cliente hasta que sale ese paso, por el camino más corto; null si no se sabe. */
export function quietHours(nodeId: string, graph: Graph | undefined, trigger: Trigger | undefined, options: FlowOptions | undefined): number | null {
    const when = graph && sendMoments(graph).find((m) => m.sends.some((n) => n.id === nodeId))?.when;
    if (!when) return null;
    if (when.from !== null) return when.from.type === 'wait_event' && WROTE.includes(String(when.from.config.event)) ? when.minutes / 60 : null;
    if (trigger?.type === 'event') return trigger.event !== null && WROTE.includes(trigger.event) ? when.minutes / 60 : null;
    return trigger?.type === 'watch' && watchOption(options, trigger)?.subject === 'chat' ? secondsOf(trigger.for) / 3600 + when.minutes / 60 : null;
}

/** Lo que le va a pasar a ese mensaje: `promo`, espera a que el cliente deje de chatear; `window`, no alcanza a salir. */
export function paceProblem(node: GraphNode, graph: Graph | undefined, trigger: Trigger | undefined, options: FlowOptions | undefined): 'promo' | 'window' | null {
    const promo = ALWAYS.includes(node.type) || (BY_KIND.includes(node.type) && (node.config.kind ?? 'marketing') === 'marketing');
    const free = node.type === 'chat_reply' || node.type === 'chat_form';
    if (!promo && !free) return null;
    const hours = quietHours(node.id, graph, trigger, options);
    if (hours === null) return null;
    if (free) return hours >= WINDOW_HOURS ? 'window' : null;
    const waits = options?.chat?.promo_waits ?? null;
    return waits !== null && hours < waits ? 'promo' : null;
}
