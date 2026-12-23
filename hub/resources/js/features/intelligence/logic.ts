import { isOwnKeyReason } from '@/features/agent/aiUnavailable';
import type { AiUsage } from './api';

/* Lógica pura de las pantallas de IA (probada con Vitest). */

export interface MarkdownBlock {
    kind: 'p' | 'list';
    lines: { text: string; bold: boolean }[][];
}

/**
 * Markdown mínimo y seguro de los informes: párrafos, listas con «- » y **negritas**.
 * Nunca HTML: cada trozo se pinta como texto.
 */
export function parseMarkdown(body: string): MarkdownBlock[] {
    const blocks: MarkdownBlock[] = [];
    for (const chunk of body.replace(/\r/g, '').split(/\n{2,}/)) {
        const lines = chunk.split('\n').filter((l) => l.trim() !== '');
        if (lines.length === 0) continue;
        const isList = lines.every((l) => /^\s*-\s+/.test(l));
        blocks.push({
            kind: isList ? 'list' : 'p',
            lines: lines.map((l) => inline(isList ? l.replace(/^\s*-\s+/, '') : l)),
        });
    }
    return blocks;
}

function inline(text: string): { text: string; bold: boolean }[] {
    return text
        .split(/(\*\*[^*]+\*\*)/g)
        .filter((part) => part !== '')
        .map((part) => (part.startsWith('**') && part.endsWith('**') && part.length > 4 ? { text: part.slice(2, -2), bold: true } : { text: part, bold: false }));
}

/** Ejemplos de preguntas en español para empezar. */
/**
 * Ejemplos de «Pregúntale a tus datos» por tipo de negocio (textos en intelligence.ask.examples.<tipo>.<n>): una
 * tienda pregunta por ventas y pedidos; un negocio sin tienda, por las visitas de su web (lo que mide el catálogo).
 */
export const EXAMPLE_KEYS = { store: ['q1', 'q2', 'q3', 'q4', 'q5'], services: ['q1', 'q2', 'q3', 'q4'] } as const;

export function examplesFor(audience: { store: boolean }): { kind: 'store' | 'services'; keys: readonly string[] } {
    const kind = audience.store ? 'store' : 'services';
    return { kind, keys: EXAMPLE_KEYS[kind] };
}

/**
 * El uso del mes en partes (0.84.0, R25): el total, lo del plan frente a su tope, lo de la clave del negocio frente al que él le
 * puso y, si la IA no está, el motivo real. Nunca «sin configurar» solo porque no la paga la plataforma.
 */
export function usageParts(usage: Pick<AiUsage, 'available' | 'reason' | 'configured' | 'spent_usd' | 'budget_usd' | 'own_usd' | 'own_budget_usd'>): {
    total: number;
    plan: { spent: number; limit: number } | null;
    own: { spent: number; limit: number | null } | null;
    off: AiOffReason | null;
} {
    const own = usage.own_usd ?? 0;
    const platform = (usage.configured && own <= 0) || usage.spent_usd > 0;
    return {
        total: usage.spent_usd + own,
        plan: platform && usage.budget_usd > 0 ? { spent: usage.spent_usd, limit: usage.budget_usd } : null,
        own: own > 0 ? { spent: own, limit: usage.own_budget_usd ?? null } : null,
        off: usage.reason ?? (usage.available ? null : 'disabled'),
    };
}

/** Parte del presupuesto usada, de 0 a 1. */
export function budgetShare(spent: number, budget: number): number {
    if (budget <= 0) return 0;
    return Math.min(1, Math.max(0, spent / budget));
}

/** La unidad del catálogo como la entienden los gráficos de Analítica. */
export function chartUnit(unit: 'money' | 'count' | 'percent' | undefined): 'money' | 'count' | 'ratio' {
    return unit === 'percent' ? 'ratio' : unit === 'money' ? 'money' : 'count';
}

/** Por qué la IA no está disponible (`AiAvailability` del hub; `own_key` y `own_models` desde la 0.70.0, `own_error` desde la 0.77.0). */
export type AiOffReason = 'disabled' | 'plan' | 'budget' | 'own_key' | 'own_models' | 'own_error' | 'own_budget';

/**
 * Lo que dice «Pregúntale a tus datos» antes de preguntar cuando la IA no está disponible (0.59.0): en lugar de dejar
 * escribir y responder con un error, el motivo y la salida (encenderla quien administra la plataforma, el plan o las
 * cifras en Tableros). Null si está disponible o todavía no se sabe.
 */
export function askOffNotice(
    usage: { available: boolean; reason?: AiOffReason | null } | undefined,
    platformAdmin: boolean,
    canManage = true,
): { reason: AiOffReason; body: string; action: { to: string; label: string } | null; ask?: string } | null {
    if (usage === undefined || usage.available) {
        return null;
    }
    const reason = usage.reason ?? 'disabled';
    if (reason === 'disabled') {
        return platformAdmin
            ? { reason, body: 'intelligence.ask.off.bodyAdmin', action: { to: 'plataforma?pestana=ajustes&seccion=ai', label: 'intelligence.ask.off.turnOn' } }
            : { reason, body: 'intelligence.ask.off.body', action: null };
    }
    if (isOwnKeyReason(reason)) {
        // La clave la pone quien administra el negocio; a los demás, a quién pedírselo (0.81.0).
        const body = `intelligence.ask.off.body_${reason}`;
        if (!canManage) return { reason, body, action: null, ask: 'agent.aiUnavailable.askOwner' };
        return { reason, body, action: { to: 'ia', label: reason === 'own_key' ? 'agent.aiUnavailable.connectKey' : 'intelligence.ask.off.aiSettings' } };
    }
    return { reason, body: `intelligence.ask.off.body_${reason}`, action: { to: 'facturacion', label: 'intelligence.ask.off.plan' } };
}

/**
 * El texto de un valor de dimensión en una respuesta (0.61.0): el canal y el dispositivo con su nombre de Analítica
 * («Sin canal», no «unknown»); un valor vacío, «Sin dato». Devuelve la clave de i18n y el texto por si no existe.
 */
export function dimensionValue(dimension: string, value: string | number | null | undefined): { key: string; fallback: string } | { text: string } {
    const raw = value === null || value === undefined ? '' : String(value).trim();
    if (dimension === 'channel' || dimension === 'device') {
        const code = raw === '' ? 'unknown' : raw;
        return { key: `analytics.${dimension}.${code}`, fallback: raw === '' ? '' : raw };
    }
    if (raw === '' || raw === 'unknown') {
        return { key: 'intelligence.ask.noValue', fallback: '—' };
    }
    return { text: raw };
}
