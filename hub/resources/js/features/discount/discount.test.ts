import { beforeAll, describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { chosenDiscount, discountText, percentOf, RECOMMENDED } from './discount';

/* Lo que se envía al prender algo que da un cupón y cómo se dice (0.84.0, revisión N6). */

beforeAll(() => void i18n.changeLanguage('es-CO'));

describe('el descuento elegido', () => {
    it('solo valen enteros de 1 a 100', () => {
        expect(['1', ' 15 ', '100'].map(percentOf)).toEqual([1, 15, 100]);
        expect(['', '0', '101', '-5', '12.5', 'diez'].map(percentOf)).toEqual([null, null, null, null, null, null]);
    });

    it('sin tocarlo va el recomendado; quitado, 0; mal escrito, no se puede seguir', () => {
        expect(chosenDiscount(RECOMMENDED)).toEqual({ value: null, wrong: false });
        expect(chosenDiscount({ given: true, percent: '20' })).toEqual({ value: 20, wrong: false });
        expect(chosenDiscount({ given: true, percent: '150' })).toEqual({ value: null, wrong: true });
        // Lo que quedó escrito no cuenta si se quitó el cupón.
        expect(chosenDiscount({ given: false, percent: '150' })).toEqual({ value: 0, wrong: false });
    });

    it('se dice cuánto es y hasta cuándo vale', () => {
        const offer = { label: 'un cupón del 10 %', expires_in_days: 2 };
        expect(discountText(i18n.t, offer)).toBe('Cada persona recibe un cupón del 10 %, que vence en 2 días.');
        expect(discountText(i18n.t, { ...offer, expires_in_days: 1 }, 25)).toBe('Cada persona recibe un cupón del 25 %, que vence en 1 día.');
        expect(discountText(i18n.t, offer, 0)).toBe('Sin descuento: nadie recibe un cupón.');
        expect(discountText(i18n.t, { label: 'uno de los premios de la ruleta', expires_in_days: 0 })).toBe('Cada persona recibe uno de los premios de la ruleta.');
    });
});
