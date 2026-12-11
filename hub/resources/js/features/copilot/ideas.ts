import type { TFunction } from 'i18next';
import { formatNumber } from '@/lib/format';
import type { CopilotIdea, IdeaKind } from './types';

/**
 * Ideas de «Crear con IA» con tus números (0.34.0, revisión de módulos M13). El hub
 * (`GET copilot/ideas`, `CopilotIdeas`) da cuántas personas hay en cada grupo del sistema y la próxima fecha
 * comercial, sin IA ni datos de personas; aquí se escribe el pedido con los textos `copilot.ideas.*` y se completa
 * con los ejemplos fijos de siempre.
 */
export type { CopilotIdea, IdeaKind };

export interface ExampleItem {
    text: string;
    /** Armado con los números del negocio (no un ejemplo fijo). */
    fromData: boolean;
}

/** Cuántas ideas se muestran por tipo, sumando las del negocio y los ejemplos. */
export const MAX_EXAMPLES = 3;

/** Las claves que tienen texto; una clave nueva del hub sin texto se ignora (no se muestra una clave técnica). */
export const IDEA_KEYS = [
    'moment',
    'at_risk',
    'champions',
    'hibernating',
    'second_purchase',
    'abandoned_cart',
    'vip_quiet',
    'leads_open',
    'no_show',
    'lost_leads',
    'attended',
    'hot_leads',
] as const;

const KNOWN: ReadonlySet<string> = new Set(IDEA_KEYS);

/** «5 de diciembre» de una fecha `Y-m-d` (sin correrla de día por la zona horaria). */
export function ideaDate(ymd: string, locale: string): string {
    const date = new Date(`${ymd}T12:00:00Z`);
    if (!/^\d{4}-\d{2}-\d{2}$/.test(ymd) || Number.isNaN(date.getTime())) {
        return ymd;
    }
    return new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'long', timeZone: 'UTC' }).format(date);
}

/** El pedido de una idea en palabras, o null si no se puede escribir (clave sin texto o datos incompletos). */
export function ideaPrompt(t: TFunction, idea: CopilotIdea, locale: string): string | null {
    if (!KNOWN.has(idea.key)) {
        return null;
    }
    if (idea.key === 'moment') {
        const { moment, days, send_on: sendOn } = idea.facts;
        if (typeof moment !== 'string' || moment === '' || typeof days !== 'number' || typeof sendOn !== 'string') {
            return null;
        }
        return t('copilot.ideas.moment', { count: days, moment, date: ideaDate(sendOn, locale) });
    }
    const count = idea.facts.count;
    if (typeof count !== 'number' || count <= 0) {
        return null;
    }
    return t(`copilot.ideas.${idea.key}`, { n: formatNumber(count, locale) });
}

/** Las ideas del negocio de ese tipo primero y luego los ejemplos fijos, sin repetir, hasta `max`. */
export function mergeExamples(ideas: string[], examples: string[], max = MAX_EXAMPLES): ExampleItem[] {
    const seen = new Set<string>();
    const out: ExampleItem[] = [];
    for (const [list, fromData] of [
        [ideas, true],
        [examples, false],
    ] as const) {
        for (const text of list) {
            if (out.length >= max) {
                return out;
            }
            if (text !== '' && !seen.has(text)) {
                seen.add(text);
                out.push({ text, fromData });
            }
        }
    }
    return out;
}

/** Los pedidos de las ideas de un tipo, en el orden del hub. */
export function ideaPrompts(t: TFunction, ideas: CopilotIdea[] | undefined, kind: IdeaKind, locale: string): string[] {
    return (ideas ?? []).filter((i) => i.kind === kind).flatMap((i) => ideaPrompt(t, i, locale) ?? []);
}
