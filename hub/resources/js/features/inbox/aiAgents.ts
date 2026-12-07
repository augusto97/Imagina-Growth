import type { InboxAiAgent } from './types';

/*
 * Varios agentes en la bandeja (0.23.0, docs/diseno/varios-agentes.md §2 y §3.7): el emoji en la fila, el filtro
 * «Agente», «Atiende …» en la barra de la IA con «Cambiar de agente» y los nombres en la historia del chat. Lógica pura.
 */

/** La clave del principal en toda la API. */
export const MAIN_AI_AGENT = 'main';

/** «🧰 Soporte»: el emoji (🤖 si no tiene) y el nombre. */
export function inboxAgentLabel(a: Pick<InboxAiAgent, 'name' | 'avatar'>): string {
    const avatar = (a.avatar ?? '').trim();
    return `${avatar !== '' ? avatar : '🤖'} ${a.name}`;
}

/**
 * Los agentes para elegir (filtro y «Cambiar de agente»): el principal primero y una sola vez, aunque el hub lo mande o
 * no en `ai_agents`. Sin agentes además del principal queda solo el principal (la pantalla no muestra nada).
 */
export function inboxAgentOptions(list: readonly InboxAiAgent[] | null | undefined, mainName: string): InboxAiAgent[] {
    const seen = new Set<string>();
    const rest: InboxAiAgent[] = [];
    let main: InboxAiAgent = { key: MAIN_AI_AGENT, name: mainName, avatar: null };
    for (const a of list ?? []) {
        if (typeof a.key !== 'string' || seen.has(a.key)) continue;
        seen.add(a.key);
        if (a.key === MAIN_AI_AGENT) main = { ...a, name: a.name || mainName };
        else rest.push(a);
    }
    return [main, ...rest];
}

/**
 * El nombre de un agente por su clave para la historia del chat; uno que ya no está (borrado) se dice así, sin la
 * clave técnica.
 */
export function inboxAgentName(key: string, agents: readonly InboxAiAgent[], fallback: string): string {
    const found = agents.find((a) => a.key === key);
    return found ? inboxAgentLabel(found) : fallback;
}

/** Los valores de una línea de agentes con los nombres en lugar de las claves (`to`, `from`). */
export function agentNames(values: Record<string, string>, agents: readonly InboxAiAgent[], fallback: string): Record<string, string> {
    const out = { ...values };
    if (values.to !== undefined) out.to = inboxAgentName(values.to, agents, fallback);
    if (values.from !== undefined) out.from = inboxAgentName(values.from, agents, fallback);
    return out;
}
