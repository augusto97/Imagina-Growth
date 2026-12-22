import { describe, expect, it } from 'vitest';
import { change, earnWays, memberLift, previewProgram, purchasePoints, rewardRows, sampleBalance, sampleProgressValue, tierBenefits, tierProgress, tierTone } from './preview';
import { earnPresets, returnBand, rewardTemplates, suggestedRewardName } from './wizard';

const bronce = { name: 'Bronce', threshold: 0, multiplier: 1, free_shipping: false, early_access: false, gifts: '' };
const oro = { name: 'Oro', threshold: 2000000, multiplier: 1.5, free_shipping: true, early_access: true, gifts: 'Asesoría de color' };
const tiers = [
    { name: 'Bronce', threshold: 0, multiplier: 1, free_shipping: false, early_access: false, gifts: '' },
    { name: 'Plata', threshold: 500000, multiplier: 1.25, free_shipping: false, early_access: true, gifts: '' },
    { name: 'Oro', threshold: 2000000, multiplier: 1.5, free_shipping: true, early_access: true, gifts: 'Asesoría de color' },
];

describe('vista previa del widget de puntos', () => {
    it('arma el programa desde los borradores de texto y descarta lo vacío', () => {
        const p = previewProgram({
            points_per: '1',
            amount_per: '1000',
            fixed: { signup: '100', birthday: '', review: '50', review_media: 'x', profile: '0' },
            rewards: [
                { name: 'Cupón', kind: 'coupon_fixed', points_cost: '500' },
                { name: '  ', kind: 'wallet', points_cost: '900' },
                { name: 'Gratis', kind: 'free_shipping', points_cost: '0' },
            ],
            tiers: [{ name: 'Oro', threshold: '2000000', multiplier: '1.5', free_shipping: true, early_access: false, gifts: ' ' }],
        });
        expect(p.pointsPer).toBe(1);
        expect(p.fixed).toEqual({ signup: 100, birthday: 0, review: 50, review_media: 0, profile: 0 });
        expect(p.rewards).toEqual([{ name: 'Cupón', kind: 'coupon_fixed', points: 500 }]);
        expect(p.tiers[0]).toEqual({ name: 'Oro', threshold: 2000000, multiplier: 1.5, free_shipping: true, early_access: false, gifts: '' });
    });

    it('cuenta los puntos de una compra como el hub (hacia abajo, con el multiplicador del nivel)', () => {
        expect(purchasePoints(132200, { pointsPer: 1, amountPer: 1000 })).toBe(132);
        expect(purchasePoints(132200, { pointsPer: 1, amountPer: 1000 }, 1.25)).toBe(165);
        expect(purchasePoints(45, { pointsPer: 2, amountPer: 1 })).toBe(90);
        expect(purchasePoints(1000, { pointsPer: 1, amountPer: 0 })).toBe(0);
    });

    it('el cliente de ejemplo alcanza la recompensa más barata y no la siguiente', () => {
        expect(sampleBalance([])).toBe(340);
        // Con un mínimo para canjear mayor que lo que cuesta, falta lo que pide el mínimo (0.78.0).
        const { rewards } = previewProgram({ points_per: '1', amount_per: '1000', min_points: '500', rewards: [{ name: 'a', kind: 'coupon_fixed', points_cost: '200' }] });
        expect(rewardRows(rewards, 300)[0]?.short).toBe(200);
        expect(sampleBalance([{ name: 'a', kind: 'coupon_fixed', points: 500 }])).toBe(340);
        const balance = sampleBalance([
            { name: 'b', kind: 'wallet', points: 1200 },
            { name: 'a', kind: 'coupon_fixed', points: 500 },
        ]);
        expect(balance).toBe(780);
        const rows = rewardRows(
            [
                { name: 'b', kind: 'wallet', points: 1200 },
                { name: 'a', kind: 'coupon_fixed', points: 500 },
            ],
            balance,
        );
        expect(rows.map((r) => [r.name, r.short])).toEqual([
            ['a', 0],
            ['b', 420],
        ]);
    });

    it('el avance de nivel es el de MemberStatus: desde el umbral actual y máximo 99 %', () => {
        const value = sampleProgressValue(tiers);
        expect(value).toBe(1025000);
        expect(tierProgress(value, tiers)).toMatchObject({ current: { name: 'Plata' }, next: { name: 'Oro' }, pct: 35 });
        expect(tierProgress(1999999.99, tiers).pct).toBe(99);
        expect(tierProgress(3000000, tiers)).toMatchObject({ current: { name: 'Oro' }, next: null, pct: 100 });
        expect(tierProgress(-1, tiers)).toMatchObject({ current: null, next: { name: 'Bronce' } });
        expect(sampleProgressValue(tiers.slice(0, 2))).toBe(320000);
    });

    it('beneficios y formas de ganar en el orden del widget, sin lo que está en cero', () => {
        expect(tierBenefits(bronce)).toEqual([]);
        expect(tierBenefits(oro).map((b) => b.key)).toEqual(['multiplier', 'free_shipping', 'early_access', 'gifts']);
        const ways = earnWays({ pointsPer: 1, amountPer: 1000, fixed: { signup: 100, birthday: 0, review: 50 }, rewards: [], tiers: [] });
        expect(ways).toEqual([
            { key: 'per_amount', points: 1, amount: 1000 },
            { key: 'signup', points: 100 },
            { key: 'review', points: 50 },
        ]);
    });

    it('medallas: bronce, plata y oro; con dos niveles, plata y oro', () => {
        expect([0, 1, 2].map((i) => tierTone(i, 3))).toEqual(['bronze', 'silver', 'gold']);
        expect([0, 1].map((i) => tierTone(i, 2))).toEqual(['silver', 'gold']);
        expect(tierTone(0, 1)).toBe('gold');
        expect(tierTone(7, 8)).toBe('diamond');
    });
});

describe('cifras del resumen', () => {
    it('cuánto más compra un miembro y qué parte de las ventas son suyas', () => {
        const lift = memberLift({ days: 90, members: { revenue: '400000.00', orders: 2, customers: 1 }, others: { revenue: '300000.00', orders: 3, customers: 2 } });
        expect(lift).toMatchObject({ member: 400000, other: 150000 });
        expect(lift?.ratio).toBeCloseTo(2.6667, 3);
        expect(lift?.share).toBeCloseTo(0.5714, 3);
        expect(memberLift({ days: 90, members: { revenue: '0', orders: 0, customers: 0 }, others: { revenue: '0', orders: 0, customers: 0 } })).toMatchObject({ ratio: null, share: null });
        expect(memberLift(undefined)).toBeNull();
    });

    it('el cambio contra el periodo anterior no se inventa si antes era cero', () => {
        expect(change(120, 100)).toBeCloseTo(0.2);
        expect(change(5, 0)).toBeNull();
    });
});

describe('asistente', () => {
    it('reglas sugeridas a partir del monto por defecto', () => {
        expect(earnPresets({ amount_per: '1000' })).toEqual([
            { key: 'generous', points: 2, amount: 1000 },
            { key: 'balanced', points: 1, amount: 1000 },
            { key: 'conservative', points: 1, amount: 2000 },
        ]);
        expect(earnPresets({ amount_per: '' })[0]?.amount).toBe(1000);
    });

    it('qué tan generosa es una recompensa', () => {
        expect(returnBand(0)).toBeNull();
        expect(returnBand(0.01)).toBe('low');
        expect(returnBand(0.04)).toBe('balanced');
        expect(returnBand(0.1)).toBe('balanced');
        expect(returnBand(0.15)).toBe('generous');
    });

    it('nombre sugerido según el tipo y plantillas en proporción a la regla', () => {
        const t = ((key: string, o?: Record<string, unknown>) => `${key}:${JSON.stringify(o ?? {})}`) as never;
        const money = (v: number) => `$${v}`;
        expect(suggestedRewardName(t, { kind: 'coupon_fixed', value: '20000' }, money)).toBe('loyalty.wizard.defaultReward:{"amount":"$20000"}');
        expect(suggestedRewardName(t, { kind: 'coupon_percent', value: '10' }, money)).toBe('loyalty.wizard.percentReward:{"pct":10}');
        expect(suggestedRewardName(t, { kind: 'free_shipping', value: '0' }, money)).toBe('loyalty.rewards.kinds.free_shipping:{}');
        const tpl = rewardTemplates({ amount_per: '1' });
        expect(tpl.map((r) => [r.kind, r.points_cost, r.value])).toEqual([
            ['coupon_fixed', '500', '20'],
            ['free_shipping', '300', '0'],
            ['coupon_percent', '800', '10'],
            ['wallet', '1200', '50'],
        ]);
    });
});
