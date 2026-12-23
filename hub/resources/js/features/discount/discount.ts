import type { TFunction } from 'i18next';
import type { Discount } from './types';

/*
 * El cupón que da una estrategia o una automatización (0.84.0, revisión N6): prender «Recupera carritos abandonados» le daba el 10 % a
 * cada persona sin decirlo. Aquí, lo que comparten las pantallas que prenden algo: se dice cuánto es y se cambia o se quita antes.
 */

/** Lo que eligió la persona. `percent` es lo que escribió, tal cual; null, el recomendado. */
export interface DiscountChoice {
    given: boolean;
    percent: string | null;
}

export const RECOMMENDED: DiscountChoice = { given: true, percent: null };

/** Un porcentaje entero de 1 a 100; null si no lo es. */
export function percentOf(value: string): number | null {
    const n = Number(value.trim());
    return value.trim() !== '' && Number.isInteger(n) && n >= 1 && n <= 100 ? n : null;
}

/** Lo que se envía al prender: 0, sin descuento; un porcentaje; o null, el recomendado. `wrong`: lo que escribió no sirve. */
export function chosenDiscount({ given, percent }: DiscountChoice): { value: number | null; wrong: boolean } {
    if (!given) return { value: 0, wrong: false };
    if (percent === null) return { value: null, wrong: false };
    const value = percentOf(percent);
    return { value, wrong: value === null };
}

/** «Cada persona recibe un cupón del 10 %, que vence en 2 días.»; con 0, «Sin descuento…». */
export function discountText(t: TFunction, discount: Pick<Discount, 'label' | 'expires_in_days'>, value: number | null = null): string {
    if (value === 0) return t('discount.none');
    const coupon = value === null ? discount.label : t('discount.coupon', { percent: value });
    return discount.expires_in_days > 0 ? t('discount.receives', { coupon, count: discount.expires_in_days }) : t('discount.receivesPlain', { coupon });
}
