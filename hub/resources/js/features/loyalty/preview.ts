import { FIXED_REASONS, type FixedReason, type RevenueSplit, type RewardKind } from './types';

/*
 * Vista previa de lo que ve el cliente en la tienda (0.61.0): el panel «Mis recompensas» del botón flotante y el
 * «Gana N puntos» de la ficha del producto, armados con lo que se está editando (antes de guardar). Mismas cuentas que
 * el hub y el widget del sitio (MemberStatus, ProgramExplainer, tracker/widgets/loyalty.ts). Funciones puras.
 */

export interface PreviewTier {
    name: string;
    threshold: number;
    multiplier: number;
    free_shipping: boolean;
    early_access: boolean;
    gifts: string;
}

export interface PreviewReward {
    name: string;
    kind: RewardKind;
    points: number;
    /** Lo que hay que tener para canjearla si el mínimo del programa pide más de lo que cuesta (0.78.0). */
    needed?: number;
}

export interface PreviewProgram {
    pointsPer: number;
    amountPer: number;
    fixed: Partial<Record<FixedReason, number>>;
    rewards: PreviewReward[];
    tiers: PreviewTier[];
}

const num = (v: unknown, fallback = 0): number => {
    const x = typeof v === 'number' ? v : typeof v === 'string' && v.trim() !== '' ? Number(v.replace(',', '.')) : NaN;
    return Number.isFinite(x) ? x : fallback;
};

/** El programa de la vista previa desde los borradores de texto de los formularios. */
export function previewProgram(input: {
    points_per: string;
    amount_per: string;
    min_points?: string;
    fixed?: Partial<Record<FixedReason, string>>;
    rewards?: { name: string; kind: RewardKind; points_cost: string | number }[];
    tiers?: { name: string; threshold: string | number; multiplier: string | number; free_shipping: boolean; early_access: boolean; gifts: string }[];
}): PreviewProgram {
    const min = Math.round(num(input.min_points));
    const reward = (r: { name: string; kind: RewardKind; points_cost: string | number }): PreviewReward => {
        const points = Math.round(num(r.points_cost));
        return { name: r.name.trim(), kind: r.kind, points, ...(min > points ? { needed: min } : {}) };
    };
    return {
        pointsPer: Math.max(0, Math.round(num(input.points_per))),
        amountPer: num(input.amount_per),
        fixed: Object.fromEntries(FIXED_REASONS.map((r) => [r, Math.max(0, Math.round(num(input.fixed?.[r])))])),
        rewards: (input.rewards ?? []).filter((r) => r.name.trim() !== '' && num(r.points_cost) > 0).map(reward),
        tiers: (input.tiers ?? [])
            .filter((t) => t.name.trim() !== '')
            .map((t) => ({ name: t.name.trim(), threshold: num(t.threshold), multiplier: num(t.multiplier, 1), free_shipping: t.free_shipping, early_access: t.early_access, gifts: t.gifts.trim() })),
    };
}

/** Puntos de una compra con la regla base y el multiplicador del nivel (redondeo hacia abajo, como OrderPoints). */
export function purchasePoints(amount: number, program: Pick<PreviewProgram, 'pointsPer' | 'amountPer'>, multiplier = 1): number {
    return program.amountPer > 0 ? Math.floor((amount / program.amountPer) * program.pointsPer * multiplier + 1e-9) : 0;
}

/**
 * Saldo del cliente de ejemplo: le alcanza para la recompensa más barata y le falta para la siguiente (así se ven
 * «Canjear» y «Te faltan N»). Sin recompensas, 340.
 */
export function sampleBalance(rewards: PreviewReward[]): number {
    const costs = rewards
        .map((r) => r.needed ?? r.points)
        .filter((p) => p > 0)
        .sort((a, b) => a - b);
    const [first, second] = costs;
    if (first === undefined) return 340;
    if (second === undefined || second === first) return Math.max(1, Math.round(first * 0.68));
    return first + Math.round((second - first) * 0.4);
}

/** Lo que suma el cliente de ejemplo en 12 meses: dentro del segundo nivel, camino al tercero (o al segundo si solo hay dos). */
export function sampleProgressValue(tiers: PreviewTier[]): number {
    const sorted = [...tiers].sort((a, b) => a.threshold - b.threshold);
    const [a, b, c] = sorted;
    if (a === undefined) return 0;
    if (b === undefined) return a.threshold;
    if (c === undefined) return a.threshold + (b.threshold - a.threshold) * 0.64;
    return b.threshold + (c.threshold - b.threshold) * 0.35;
}

/** Nivel actual, el siguiente y el avance en %, como MemberStatus (máximo 99 mientras haya un nivel más arriba). */
export function tierProgress(value: number, tiers: PreviewTier[]): { current: PreviewTier | null; next: PreviewTier | null; pct: number } {
    const sorted = [...tiers].sort((a, b) => a.threshold - b.threshold);
    let current: PreviewTier | null = null;
    for (const t of sorted) {
        if (value >= t.threshold) current = t;
    }
    const next = current === null ? (sorted[0] ?? null) : (sorted[sorted.indexOf(current) + 1] ?? null);
    if (next === null) return { current, next, pct: 100 };
    const from = current?.threshold ?? 0;
    const span = Math.max(0.01, next.threshold - from);
    return { current, next, pct: Math.max(0, Math.min(99, Math.floor(((value - from) / span) * 100))) };
}

export type BenefitItem = { key: 'multiplier'; value: number } | { key: 'free_shipping' } | { key: 'early_access' } | { key: 'gifts'; text: string };

/** Beneficios de un nivel en el orden del widget (ProgramExplainer::benefits): el multiplicador solo si es mayor que 1. */
export function tierBenefits(tier: PreviewTier): BenefitItem[] {
    const out: BenefitItem[] = [];
    if (tier.multiplier > 1) out.push({ key: 'multiplier', value: tier.multiplier });
    if (tier.free_shipping) out.push({ key: 'free_shipping' });
    if (tier.early_access) out.push({ key: 'early_access' });
    if (tier.gifts !== '') out.push({ key: 'gifts', text: tier.gifts });
    return out;
}

export type EarnWay = { key: 'per_amount'; points: number; amount: number } | { key: FixedReason; points: number };

/** «Cómo ganar más»: la regla base y los puntos fijos mayores que cero (ProgramExplainer::earn). */
export function earnWays(program: PreviewProgram): EarnWay[] {
    const out: EarnWay[] = [];
    if (program.pointsPer > 0 && program.amountPer > 0) out.push({ key: 'per_amount', points: program.pointsPer, amount: program.amountPer });
    for (const r of FIXED_REASONS) {
        const p = program.fixed[r] ?? 0;
        if (p > 0) out.push({ key: r, points: p });
    }
    return out;
}

/** Las recompensas del panel, de la más barata a la más cara, con cuánto le falta al cliente para cada una. */
export function rewardRows(rewards: PreviewReward[], balance: number): (PreviewReward & { short: number })[] {
    return [...rewards].sort((a, b) => a.points - b.points).map((r) => ({ ...r, short: Math.max(0, (r.needed ?? r.points) - balance) }));
}

/** Colores de medalla por posición (de abajo hacia arriba): bronce, plata, oro y, si hay más, platino y diamante. */
export const TIER_TONES = ['bronze', 'silver', 'gold', 'platinum', 'diamond'] as const;
export type TierTone = (typeof TIER_TONES)[number];

export function tierTone(index: number, count: number): TierTone {
    if (count <= 1) return 'gold';
    // Con dos niveles: plata y oro. Con más de cinco, se repite el más alto.
    const offset = count === 2 ? 1 : 0;
    return TIER_TONES[Math.min(TIER_TONES.length - 1, index + offset)] ?? 'gold';
}

/** Gasto promedio por cliente de miembros y no miembros, y cuántas veces más compra un miembro (null sin base). */
export function memberLift(split: RevenueSplit | undefined | null): { member: number; other: number; ratio: number | null; share: number | null } | null {
    if (!split) return null;
    const per = (g: { revenue: string; customers: number }) => (g.customers > 0 ? num(g.revenue) / g.customers : 0);
    const member = per(split.members);
    const other = per(split.others);
    const total = num(split.members.revenue) + num(split.others.revenue);
    return { member, other, ratio: member > 0 && other > 0 ? member / other : null, share: total > 0 ? num(split.members.revenue) / total : null };
}

/** Cambio relativo contra el periodo anterior; null si antes era 0 (no hay con qué comparar). */
export function change(current: number, previous: number): number | null {
    return previous > 0 ? (current - previous) / previous : null;
}
