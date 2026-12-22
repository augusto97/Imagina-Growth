import { describe, expect, it } from 'vitest';
import { change, commissionTotals, discountText, rangeWithPrevious, referralFunnel, referrerRewardParts, shareHasLink, shareMessage, shares } from './preview';
import type { Affiliate } from './types';

const money = (n: number) => `$${n.toLocaleString('es-CO')}`;

describe('referidos: lógica de las pantallas (0.61.0)', () => {
    it('arma el rango y el periodo anterior del mismo largo, sin cruzarse', () => {
        expect(rangeWithPrevious(30, new Date(2026, 11, 16, 20, 0))).toEqual({ from: '2026-11-17', to: '2026-12-16', prevFrom: '2026-10-18', prevTo: '2026-11-16' });
        expect(rangeWithPrevious(1, new Date(2026, 0, 1))).toEqual({ from: '2026-01-01', to: '2026-01-01', prevFrom: '2025-12-31', prevTo: '2025-12-31' });
    });

    it('compara con el periodo anterior solo si hay base', () => {
        expect(change(120, 100)).toBeCloseTo(0.2);
        expect(change(50, 100)).toBeCloseTo(-0.5);
        expect(change(10, 0)).toBeNull();
        expect(change(10, null)).toBeNull();
    });

    it('escribe el regalo como el hub: porcentaje, valor o envío gratis', () => {
        expect(discountText('percent', '10.00', money, 'Envío gratis')).toBe('10%');
        expect(discountText('percent', '12.5', money, 'Envío gratis')).toBe('12.5%');
        expect(discountText('fixed_cart', '20000.00', money, 'Envío gratis')).toBe('$20.000');
        expect(discountText('free_shipping', null, money, 'Envío gratis')).toBe('Envío gratis');
        expect(discountText('percent', 'abc', money, 'x')).toBe('0%');
    });

    it('separa la recompensa de quien refiere por tipo', () => {
        expect(referrerRewardParts({ type: 'points', points: '200', amount: null, couponKind: null })).toEqual({ kind: 'points', points: 200 });
        expect(referrerRewardParts({ type: 'wallet', points: null, amount: '20000', couponKind: null })).toEqual({ kind: 'wallet', amount: 20000 });
        expect(referrerRewardParts({ type: 'coupon', points: null, amount: '15', couponKind: null })).toEqual({ kind: 'coupon', couponKind: 'percent', amount: 15 });
    });

    it('reemplaza las variables del mensaje y exige el enlace o el código', () => {
        // `{negocio}` desde la 0.81.0 (sirve también para una clínica); `{tienda}` sigue sirviendo en los mensajes guardados.
        expect(shareMessage('Un regalo de {negocio}', { gift: '10%', store: 'Pinturas', link: '', code: 'A' })).toBe('Un regalo de Pinturas');
        expect(shareMessage('Te regalo {regalo} en {tienda}: {enlace} ({codigo})', { gift: '10%', store: 'Pinturas', link: 'https://t.co/?ref=A', code: 'A' })).toBe('Te regalo 10% en Pinturas: https://t.co/?ref=A (A)');
        expect(shareHasLink('Hola {enlace}')).toBe(true);
        expect(shareHasLink('Usa {codigo}')).toBe(true);
        expect(shareHasLink('')).toBe(true);
        expect(shareHasLink('Hola, te regalo {regalo}')).toBe(false);
    });

    it('arma el embudo del periodo frente al paso más grande', () => {
        expect(referralFunnel({ signups: 20, referral_orders: 10, rewarded: 5 })).toEqual([
            { key: 'signups', value: 20, share: 1 },
            { key: 'orders', value: 10, share: 0.5 },
            { key: 'rewarded', value: 5, share: 0.25 },
        ]);
        expect(referralFunnel({ signups: 0, referral_orders: 0, rewarded: 0 }).every((s) => s.share === null)).toBe(true);
    });

    it('suma las comisiones de todos los afiliados y deduce lo pagado', () => {
        const a = (status: Affiliate['status'], stats?: Affiliate['stats']) => ({ status, stats }) as Affiliate;
        expect(
            commissionTotals([
                a('active', { orders: 10, revenue: '1000000', commission: '100000', pending: '20000', approved: '30000' }),
                a('paused', { orders: 2, revenue: '200000', commission: '10000', pending: '0', approved: '0' }),
                a('active'),
            ]),
        ).toEqual({ active: 2, orders: 12, revenue: 1200000, pending: 20000, approved: 30000, paid: 60000 });
    });

    it('calcula el largo de cada barra frente al mayor', () => {
        expect(shares([5, 10, 0])).toEqual([0.5, 1, 0]);
        expect(shares([0, 0])).toEqual([0, 0]);
        expect(shares([])).toEqual([]);
    });
});
