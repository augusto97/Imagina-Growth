import type { TFunction } from 'i18next';
import type { ProgramDraft, RewardDraft } from './program';
import type { RewardKind } from './types';

/* Ayudas del asistente de Fidelización (0.61.0). Funciones puras, probadas en Vitest. */

/** Las recompensas que ofrece el asistente (el producto gratis necesita su ID: se agrega después en Recompensas). */
export const WIZARD_REWARD_KINDS: RewardKind[] = ['coupon_fixed', 'free_shipping', 'coupon_percent', 'wallet'];

export type EarnPresetKey = 'generous' | 'balanced' | 'conservative';

/** Tres reglas base para elegir con un clic, a partir del monto por defecto del programa (1.000 en COP). */
export function earnPresets(base: Pick<ProgramDraft, 'amount_per'>): { key: EarnPresetKey; points: number; amount: number }[] {
    const amount = Number(base.amount_per.replace(',', '.'));
    const per = Number.isFinite(amount) && amount > 0 ? amount : 1000;
    return [
        { key: 'generous', points: 2, amount: per },
        { key: 'balanced', points: 1, amount: per },
        { key: 'conservative', points: 1, amount: per * 2 },
    ];
}

export type ReturnBand = 'low' | 'balanced' | 'generous';

/** Qué tan generosa es una recompensa según lo que devuelve de lo comprado: bajo 2 %, entre 2 y 10 % o más. */
export function returnBand(rate: number): ReturnBand | null {
    if (!(rate > 0)) return null;
    if (rate < 0.02) return 'low';
    return rate <= 0.1 ? 'balanced' : 'generous';
}

/** El nombre sugerido de la recompensa según su tipo y valor, mientras la persona no lo haya escrito a mano. */
export function suggestedRewardName(t: TFunction, reward: Pick<RewardDraft, 'kind' | 'value'>, money: (v: number) => string): string {
    const value = Number(reward.value.replace(',', '.')) || 0;
    switch (reward.kind) {
        case 'coupon_fixed':
            return t('loyalty.wizard.defaultReward', { amount: money(value) });
        case 'coupon_percent':
            return t('loyalty.wizard.percentReward', { pct: value });
        case 'wallet':
            return t('loyalty.wizard.walletReward', { amount: money(value) });
        default:
            return t(`loyalty.rewards.kinds.${reward.kind}`);
    }
}

/**
 * Plantillas de recompensa para empezar (Recompensas sin ninguna): los montos van en proporción al monto de la regla
 * base (con 1.000 por punto: cupón de 20.000 por 500 y saldo de 50.000 por 1.200).
 */
export function rewardTemplates(program: Pick<ProgramDraft, 'amount_per'>): RewardDraft[] {
    const amount = Number(program.amount_per.replace(',', '.'));
    const per = Number.isFinite(amount) && amount > 0 ? amount : 1000;
    const base = { name: '', min_order: '', expires_in_days: '', product_id: '' };
    return [
        { ...base, kind: 'coupon_fixed', points_cost: '500', value: String(20 * per) },
        { ...base, kind: 'free_shipping', points_cost: '300', value: '0' },
        { ...base, kind: 'coupon_percent', points_cost: '800', value: '10' },
        { ...base, kind: 'wallet', points_cost: '1200', value: String(50 * per) },
    ];
}
