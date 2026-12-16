import type { TFunction } from 'i18next';
import { formatMoney } from '@/lib/format';
import type { CampaignCouponRules, CampaignDetail, CouponBody, CouponKind, CouponState, Variant } from './types';

/**
 * Cupón único por persona en campañas (0.34.0, revisión de módulos M13, modulos.md M10). El hub crea cada cupón en la
 * tienda al enviar (`IssueCampaignCoupon`) y decide en la revisión (`ReviewCampaign::couponIssues`); aquí solo está la
 * lógica pura del asistente y del informe.
 */

export const COUPON_KINDS: CouponKind[] = ['percent', 'fixed_cart', 'free_shipping'];

export const COUPON_DEFAULT_DAYS = 7;

export const COUPON_MAX_DAYS = 90;

export const COUPON_PREFIX_MAX = 12;

/** El formulario del cupón, con los números como texto (lo que hay en los campos). */
export interface CouponDraft {
    enabled: boolean;
    kind: CouponKind;
    amount: string;
    days: string;
    minimum: string;
    prefix: string;
}

export type CouponProblem = 'percent' | 'fixed' | 'days' | 'minimum' | 'prefix';

/** «20000.00» → «20000»; «12.50» → «12.5». */
function plain(value: string): string {
    const n = Number(value);
    return Number.isFinite(n) ? String(n) : value;
}

/** El formulario desde lo guardado; sin cupón, apagado con un 10% que vence en 7 días. */
export function couponDraft(rules: CampaignCouponRules | null | undefined): CouponDraft {
    if (!rules) {
        return { enabled: false, kind: 'percent', amount: '10', days: String(COUPON_DEFAULT_DAYS), minimum: '', prefix: '' };
    }
    return {
        enabled: true,
        kind: rules.kind,
        amount: rules.kind === 'free_shipping' ? '' : plain(rules.amount),
        days: String(rules.expires_in_days),
        minimum: rules.minimum_amount !== null ? plain(rules.minimum_amount) : '',
        prefix: rules.prefix,
    };
}

function number(value: string): number | null {
    if (value.trim() === '') {
        return null;
    }
    const n = Number(value);
    return Number.isFinite(n) ? n : null;
}

/** Lo primero que está mal en el formulario (las mismas reglas del hub), o null. Apagado nunca tiene problemas. */
export function couponProblem(draft: CouponDraft, maxDays = COUPON_MAX_DAYS): CouponProblem | null {
    if (!draft.enabled) {
        return null;
    }
    const amount = number(draft.amount);
    if (draft.kind === 'percent' && (amount === null || amount < 1 || amount > 100)) {
        return 'percent';
    }
    if (draft.kind === 'fixed_cart' && (amount === null || amount <= 0)) {
        return 'fixed';
    }
    const days = number(draft.days);
    if (days === null || !Number.isInteger(days) || days < 1 || days > maxDays) {
        return 'days';
    }
    const minimum = number(draft.minimum);
    if (draft.minimum.trim() !== '' && (minimum === null || minimum < 0)) {
        return 'minimum';
    }
    if (!new RegExp(`^[A-Za-z0-9]{0,${COUPON_PREFIX_MAX}}$`).test(draft.prefix.trim())) {
        return 'prefix';
    }
    return null;
}

/** Lo que se guarda: null quita el cupón. Solo con `couponProblem` en null. */
export function couponBody(draft: CouponDraft): CouponBody | null {
    if (!draft.enabled) {
        return null;
    }
    const prefix = draft.prefix.trim().toUpperCase();
    return {
        kind: draft.kind,
        amount: draft.kind === 'free_shipping' ? 0 : (number(draft.amount) ?? 0),
        expires_in_days: number(draft.days) ?? COUPON_DEFAULT_DAYS,
        minimum_amount: number(draft.minimum),
        prefix: prefix !== '' ? prefix : null,
    };
}

/** Un código de ejemplo con el inicio elegido: «VUELVE-7K2Q9X». */
export function codeExample(prefix: string): string {
    const start =
        prefix
            .trim()
            .toUpperCase()
            .replace(/[^A-Z0-9]/g, '') || 'CMP';
    return `${start.slice(0, COUPON_PREFIX_MAX)}-7K2Q9X`;
}

/** Lo que se sabe de un mensaje para el cupón: si ya muestra el código (`shows_coupon`). */
export interface CouponHint {
    id: string;
    shows_coupon?: boolean | undefined;
}

/**
 * Las variantes cuyo mensaje no muestra el código, según las pistas (`shows_coupon` de las opciones o, desde la 0.62.0,
 * de los mensajes de la campaña). Un mensaje sin pista no cuenta: la revisión lo vuelve a mirar.
 */
export function variantsWithoutCode(variants: Variant[], hints: readonly CouponHint[]): string[] {
    return variants.filter((v) => v.template_id !== null && hints.find((h) => h.id === v.template_id)?.shows_coupon === false).map((v) => v.key);
}

/** «15% de descuento · vence en 5 días · en compras desde $80.000», como lo ve la persona. */
export function couponSummary(t: TFunction, rules: CampaignCouponRules, currency: string, locale: string): string {
    const amount = Number(rules.amount);
    const parts = [
        rules.kind === 'percent'
            ? t('campaigns.coupon.summary.percent', { pct: amount.toLocaleString(locale, { maximumFractionDigits: 2 }) })
            : rules.kind === 'fixed_cart'
              ? t('campaigns.coupon.summary.fixed', { amount: formatMoney(amount, currency, locale) })
              : t('campaigns.coupon.summary.free_shipping'),
        t('campaigns.coupon.summary.days', { count: rules.expires_in_days }),
    ];
    if (rules.minimum_amount !== null && Number(rules.minimum_amount) > 0) {
        parts.push(t('campaigns.coupon.summary.minimum', { amount: formatMoney(rules.minimum_amount, currency, locale) }));
    }
    return parts.join(' · ');
}

/**
 * La campaña y la tienda: `paused` si las fallas seguidas pausaron la campaña, `waiting` si envía pero espera a la
 * tienda después de una falla (hasta `until`), o null.
 */
export function couponPause(
    campaign: Pick<CampaignDetail, 'status' | 'coupon_state'>,
    now: Date = new Date(),
): { kind: 'paused' | 'waiting'; state: CouponState } | null {
    const state = campaign.coupon_state;
    if (!state) {
        return null;
    }
    if (campaign.status === 'paused' && state.paused_at) {
        return { kind: 'paused', state };
    }
    if (campaign.status === 'sending' && new Date(state.paused_until).getTime() > now.getTime()) {
        return { kind: 'waiting', state };
    }
    return null;
}
