import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { loc, money, productCard } from '../widgets/lib/dom';
import { fmt } from '../widgets/wallet';
import { reset } from './helpers';

/* Precios y fechas con «Español» a secas en WordPress (0.84.0, S31): «291.400 COP» en vez de «$ 291.400». */
const W = window as unknown as Record<string, unknown>;
const page = (lang: string, config?: Record<string, unknown>): void => {
    document.documentElement.lang = lang;
    W['igrConfig'] = config;
};
const plain = (s: string): string => s.replace(/\s/g, ' ');

beforeEach(reset);
afterEach(() => page(''));

describe('el país de los precios', () => {
    it('con «es» a secas u otro idioma usa el país de la tienda y, sin él, el de su moneda', () => {
        page('es', { currency: 'COP', country: 'CO' });
        expect(plain(money(291400, 'COP'))).toBe('$ 291.400');
        expect(plain(fmt('291400', 'COP'))).toBe('$ 291.400');
        page('es', { currency: 'MXN' });
        expect(loc()).toBe('es-MX');
        expect(plain(money(1500, 'MXN'))).toBe('$1,500');
        page('en-US', { currency: 'USD', country: 'EC' });
        expect(loc()).toBe('es-EC');
        page('');
        expect(loc()).toBe('es-CO');
        expect(plain(fmt(20000, 'COP'))).toBe('$ 20.000');
    });

    it('un idioma con país se respeta', () => {
        page('es_MX', { currency: 'MXN', country: 'CO' });
        expect(loc()).toBe('es-MX');
        page('es-VE', { currency: 'USD' });
        expect(loc()).toBe('es-VE');
    });

    it('«+ IVA» va al final solo si el precio lo lleva, sin cambiar el valor', () => {
        page('es-CO', { currency: 'COP' });
        expect(plain(money(80000, 'COP', true))).toBe('$ 80.000 + IVA');
        expect(plain(money(80000, 'COP', false))).toBe('$ 80.000');
        expect(plain(money(0, 'COP', true))).toBe('$ 0');
        expect(money('', 'COP', true)).toBe('');
        // La tarjeta de un producto en oferta: en el precio de ahora, no en el tachado.
        const card = productCard({ name: 'Rodillo', url: 'https://tienda.co/p/91', price: '25000', regular_price: '30000', sale_price: '25000', currency: 'COP', plus_tax: true }, 'COP');
        expect(plain(card.querySelector('ins')?.textContent ?? '')).toBe('Ahora $ 25.000 + IVA');
        expect(card.querySelector('del')?.textContent).not.toContain('IVA');
    });
});
