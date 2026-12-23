import type { TFunction } from 'i18next';
import { formatMoney } from '@/lib/format';
import type { ChargeItem, ChargeSettings } from './types';

/*
 * Lo que el agente puede cobrar (0.80.0, inteligencia.md §6.21): una lista con el concepto y el valor. La forma y los topes
 * son los de `AgentCharges` del hub. Lógica pura con pruebas (charges.test.tsx).
 */

export const CHARGE_LIMITS = { items: 30, concept: 80, when: 200, perPerson: 5, perDay: 200, amount: 999_999_999 } as const;

const isRec = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);
const text = (v: unknown): string => (typeof v === 'string' || typeof v === 'number' ? String(v) : '');

export const blankCharge = (): ChargeItem => ({ key: null, concept: '', amount: '', kind: 'payment', when: null });

/** Lo que manda el hub (o nada) → ajustes completos; los textos tal cual, que se están escribiendo. */
export function normalizeCharges(raw: unknown): ChargeSettings {
    const c = isRec(raw) ? raw : {};
    return {
        enabled: c.enabled === true,
        currency: typeof c.currency === 'string' ? c.currency : null,
        per_person: typeof c.per_person === 'number' ? c.per_person : 2,
        per_day: typeof c.per_day === 'number' ? c.per_day : 20,
        items: (Array.isArray(c.items) ? c.items : []).filter(isRec).map((i) => ({
            key: typeof i.key === 'string' ? i.key : null,
            concept: text(i.concept),
            amount: text(i.amount),
            kind: i.kind === 'deposit' ? 'deposit' : 'payment',
            when: typeof i.when === 'string' ? i.when : null,
        })),
    };
}

/** Lo que se guarda: sin filas vacías y con los textos limpios. */
export function chargesPayload(c: ChargeSettings): ChargeSettings {
    return {
        ...c,
        items: c.items
            .filter((i) => i.concept.trim() !== '' || i.amount.trim() !== '')
            .map((i) => ({ ...i, concept: i.concept.trim(), amount: i.amount.trim(), when: i.when?.trim() || null })),
    };
}

/**
 * Lo que falta por fila (`0.concept`, `0.amount`) o en la lista (`items`), con la clave de `agent.charges.problems`. Con paquetes en
 * venta (0.83.0) la lista puede quedar vacía: ya tiene algo que cobrar.
 */
export function chargeProblems(c: ChargeSettings, packages: readonly string[] = []): Record<string, 'none' | 'concept' | 'amount'> {
    const out: Record<string, 'none' | 'concept' | 'amount'> = {};
    c.items.forEach((i, n) => {
        const amount = Number(i.amount);
        const empty = i.concept.trim() === '' && i.amount.trim() === '';
        if (!empty && i.concept.trim() === '') out[`${String(n)}.concept`] = 'concept';
        if (!empty && !(amount > 0 && amount <= CHARGE_LIMITS.amount)) out[`${String(n)}.amount`] = 'amount';
    });
    if (c.enabled && packages.length === 0 && chargesPayload(c).items.length === 0) out.items = 'none';
    return out;
}

/** «Ver cambios» al publicar: lo que cambia de los cobros en frases (solo las partes que llegan). */
export function chargesChangeText(t: TFunction, value: unknown): string {
    if (!isRec(value)) return t('agent.publish.empty');
    const c = normalizeCharges(value);
    const lines: string[] = [];
    if ('enabled' in value) lines.push(`${t('agent.charges.enabled')}: ${t(c.enabled ? 'agent.studio.on' : 'agent.studio.off')}`);
    if ('items' in value) lines.push(...(c.items.length > 0 ? c.items.map((i) => `${i.concept}: ${formatMoney(i.amount, c.currency ?? 'COP')}`) : [t('agent.charges.noItems')]));
    if ('per_person' in value) lines.push(`${t('agent.charges.perPerson')}: ${String(c.per_person)}`);
    if ('per_day' in value) lines.push(`${t('agent.charges.perDay')}: ${String(c.per_day)}`);
    if ('currency' in value && c.currency !== null) lines.push(`${t('agent.charges.currency')}: ${c.currency}`);
    return lines.join('\n');
}
