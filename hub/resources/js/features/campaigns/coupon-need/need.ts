import type { TFunction } from 'i18next';

/*
 * El cupón, solo para quien lo necesita (0.94.0, docs/diseno/reglas-y-ritmo.md §6): la regla de quién compra sin descuento, en palabras y con
 * sus opciones, y lo que cuenta el hub con ella. Aquí no se calcula nada: las cifras son de `NeedRule` y `CouponSplit`.
 */

/** `share`: qué parte de sus compras pagó sin descuento; `min_orders`: con cuántas ya se sabe; `days`: si pasan más días sin comprar, se está yendo. */
export interface NeedRule {
    share: number;
    min_orders: number;
    days: number;
}

/** Las opciones del hub (`NeedRule::SHARES`, `MIN_ORDERS` y `DAYS`). */
export const SHARES = [50, 80, 100] as const;

export const MIN_ORDERS = [1, 2, 3] as const;

export const DAYS = [30, 60, 90, 120, 180, 365] as const;

/** La de siempre, mientras el hub no dice la del negocio. */
export const NEED_DEFAULT: NeedRule = { share: 50, min_orders: 2, days: 180 };

/** La regla guardada en un paso de una automatización, si está completa (`NeedRule::valid`). */
export function ruleFrom(raw: unknown): NeedRule | null {
    const { share, min_orders, days } = (raw ?? {}) as Partial<NeedRule>;
    const known = (list: readonly number[], value: number | undefined): value is number => value !== undefined && list.includes(value);
    return known(SHARES, share) && known(MIN_ORDERS, min_orders) && known(DAYS, days) ? { share, min_orders, days } : null;
}

/** Por qué alguien lleva el cupón, en el orden en que se mira. */
export const NEED_REASONS = ['never', 'leaving', 'discount', 'unknown'] as const;

export type NeedReason = (typeof NEED_REASONS)[number];

/** Lo que contó la revisión: a cuántas les toca cada mensaje y cuánto se deja de regalar («hasta»; null con pocos datos). */
export interface CouponSplit {
    rule: NeedRule;
    plain: number;
    coupon: number;
    people: number;
    reasons: Record<NeedReason, number>;
    /** ¿Compran sin descuento suficientes como para ofrecerlo? */
    offer: boolean;
    saving: number | null;
    /** El mensaje sin cupón todavía habla del descuento. */
    still_talks?: boolean;
    /** Ya está prendido. */
    on: boolean;
    currency: string;
    /** Se miró una muestra. */
    estimated: boolean;
}

/** Los que esperan su mensaje sin cupón: Meta lo está revisando (`blocked` false) o no lo deja enviar y hay que decidir. */
export interface PlainWait {
    people: number;
    blocked: boolean;
    message: string | null;
    since: string;
    until: string;
}

export type CouponNeed = NeedRule & { later?: boolean; waiting: PlainWait | null };

/** Lo que compró un grupo, o su grupo de control, en el informe. */
export interface NeedHalf {
    recipients: number;
    converted: number;
    rate: number;
    revenue_per_recipient: number;
}

export interface NeedGroup {
    key: 'plain' | 'coupon';
    treatment: NeedHalf;
    control: NeedHalf | null;
}

/** `wait`: faltan días; `no_control` y `few`: no se puede concluir; `worse`: les fue peor de lo que se ahorró; `paid_off` y `same`: no se nota que compraran menos. */
export type NeedVerdict = 'wait' | 'no_control' | 'few' | 'worse' | 'paid_off' | 'same';

export interface NeedReport {
    groups: NeedGroup[];
    /** Lo que se dejó de regalar de verdad: el descuento sobre la primera compra de cada quien. */
    saved: number;
    /** Cuántas de las que iban sin cupón compraron. */
    bought: number;
    /** Lo que se descontó con los cupones de la campaña. */
    given: number;
    verdict: NeedVerdict;
    /** Lo que se vendió de menos, si les fue peor. */
    lost: number | null;
    window_days: number;
    until: string;
    complete: boolean;
}

/** «Compra sin descuento quien te ha comprado 2 veces o más, pagó sin descuento más de la mitad de las veces y compró en los últimos 6 meses.» */
export function ruleSentence(t: TFunction, rule: NeedRule): string {
    return t('couponNeed.rule.sentence', {
        orders: t(`couponNeed.rule.orders.${String(rule.min_orders)}`),
        share: t(`couponNeed.rule.share.${String(rule.share)}`),
        days: t(`couponNeed.rule.days.${String(rule.days)}`),
    });
}

/** Por qué llevan el cupón las demás, en palabras de la regla, sin los motivos en cero. */
export function needReasons(t: TFunction, split: Pick<CouponSplit, 'reasons' | 'rule'>): { reason: NeedReason; label: string; count: number }[] {
    return NEED_REASONS.filter((reason) => split.reasons[reason] > 0).map((reason) => ({
        reason,
        count: split.reasons[reason],
        label:
            reason === 'discount'
                ? t(`couponNeed.reason.discount.${String(split.rule.share)}`)
                : t(`couponNeed.reason.${reason}`, { days: t(`couponNeed.rule.days.${String(split.rule.days)}`) }),
    }));
}

export function sameRule(a: NeedRule, b: NeedRule): boolean {
    return a.share === b.share && a.min_orders === b.min_orders && a.days === b.days;
}
