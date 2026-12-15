import { parseAmount } from '@/features/payments/payments';
import type { InStoreInfo } from './types';

/*
 * «Sumar compra en el local» (0.56.0), lógica pura: la vista previa «Gana N puntos» con la misma cuenta del hub
 * (`InStore::points`) y por qué no se puede sumar todavía.
 */

/** Lo más largo que guarda el hub en la nota. */
export const IN_STORE_NOTE_MAX = 300;

/** Puntos de una compra: N por cada $X del programa, por el multiplicador del nivel y de la campaña, hacia abajo. */
export function inStorePoints(info: InStoreInfo, amount: number | null): number {
    const per = Number(info.amount_per);
    if (amount === null || amount <= 0 || info.points_per <= 0 || !Number.isFinite(per) || per <= 0) return 0;
    return Math.floor((amount / per) * info.points_per * Math.max(1, info.multiplier) + 1e-9);
}

export type InStoreProblem = 'amount' | 'max' | 'zero' | null;

/** `amount`: no es un valor; `max`: pasa del tope por compra; `zero`: con ese valor no se ganan puntos. */
export function inStoreProblem(info: InStoreInfo, raw: string): InStoreProblem {
    const amount = parseAmount(raw);
    if (amount === null) return 'amount';
    if (amount > Number(info.max_amount)) return 'max';
    if (inStorePoints(info, amount) <= 0) return 'zero';
    return null;
}

/** «×1,5» si hay multiplicador; null si es 1. */
export function multiplierText(multiplier: number, locale: string): string | null {
    if (!(multiplier > 1)) return null;
    return `×${new Intl.NumberFormat(locale, { maximumFractionDigits: 2 }).format(multiplier)}`;
}
