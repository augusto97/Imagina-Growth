import { describe, expect, it } from 'vitest';
import { cardAction, filterCatalog, goalCounts, hiddenCount, monthRevenue, relevantGoals, revenueChange, revenueShare, sharedBlocker, statusBadge, statusGroup, strategyStyle, yourStrategies } from './presentation';
import type { StrategyCatalog, StrategyRequirement, StrategyStatus, StrategySummary } from './types';

function strategy(key: StrategySummary['key'], goal: StrategySummary['goal'], status: StrategyStatus, extra: Partial<StrategySummary> = {}): StrategySummary {
    return {
        key,
        goal,
        audience: 'store',
        business_types: ['store'],
        verticals: 'all',
        relevant: true,
        recommended: false,
        recommended_rank: null,
        available: status !== 'coming_soon',
        unavailable_reason: null,
        name: key,
        promise: '',
        status,
        problems: [],
        modules: [],
        plans: [],
        requirements: [],
        abilities: ['manageMarketing'],
        potential: null,
        result: null,
        manage_to: null,
        activated_at: null,
        paused_at: null,
        ...extra,
    };
}

const catalog: Pick<StrategyCatalog, 'goals' | 'data'> = {
    goals: [
        { key: 'recover_sales', name: 'Recuperar ventas', description: '' },
        { key: 'services', name: 'Servicios', description: '' },
        { key: 'ads', name: 'Anuncios', description: '' },
    ],
    data: [
        strategy('payment_pending', 'recover_sales', 'needs_setup', { recommended_rank: 3 }),
        strategy('abandoned_cart', 'recover_sales', 'active', { result: { revenue: '300000.00', orders: 2, conversions: null, messages: 10 } }),
        strategy('cod_confirm', 'recover_sales', 'available', { recommended_rank: 2 }),
        strategy('lead_nurture', 'services', 'coming_soon', { relevant: false }),
        strategy('service_lead', 'services', 'paused', { relevant: false, result: { revenue: '50000.00', orders: 1, conversions: null, messages: 3 } }),
    ],
};

describe('presentación de las estrategias', () => {
    it('cada estado tiene su insignia, su grupo de filtro y la acción de su tarjeta', () => {
        expect(statusBadge('active')).toBe('success');
        expect(statusBadge('attention')).toBe('warning');
        expect(statusBadge('not_in_plan')).toBe('info');
        expect(statusBadge('coming_soon')).toBe('outline');
        expect(statusGroup('attention')).toBe('on');
        expect(statusGroup('paused')).toBe('ready');
        expect(statusGroup('not_in_plan')).toBe('setup');
        expect(cardAction({ status: 'available' })).toBe('activate');
        expect(cardAction({ status: 'needs_setup' })).toBe('fix');
        expect(cardAction({ status: 'paused' })).toBe('resume');
        expect(cardAction({ status: 'coming_soon' })).toBe('soon');
        // Esperando que Meta apruebe sus mensajes de WhatsApp: está prendida y se ve, no se prende otra vez.
        expect(statusBadge('waiting')).toBe('info');
        expect(statusGroup('waiting')).toBe('on');
        expect(cardAction({ status: 'waiting' })).toBe('view');
    });

    it('el ícono es el de la estrategia y el color el de su objetivo', () => {
        expect(strategyStyle({ key: 'cod_confirm', goal: 'recover_sales' }).tone).toBe('orange');
        expect(strategyStyle({ key: 'service_lead', goal: 'services' }).tone).toBe('emerald');
    });

    it('agrupa por objetivo: primero las prendidas, después las listas, las que piden algo y las de «Próximamente»', () => {
        const groups = filterCatalog(catalog, { goal: 'all', status: 'all', showAll: false });
        expect(groups.map((g) => g.goal.key)).toEqual(['recover_sales']);
        expect(groups[0]?.items.map((s) => s.key)).toEqual(['abandoned_cart', 'cod_confirm', 'payment_pending']);
        const all = filterCatalog(catalog, { goal: 'all', status: 'all', showAll: true });
        expect(all.map((g) => g.goal.key)).toEqual(['recover_sales', 'services']);
        expect(all[1]?.items.map((s) => s.key)).toEqual(['service_lead', 'lead_nurture']);
    });

    it('filtra por objetivo y por estado, y cuenta las que no aplican al negocio', () => {
        expect(filterCatalog(catalog, { goal: 'recover_sales', status: 'on', showAll: false })[0]?.items.map((s) => s.key)).toEqual(['abandoned_cart']);
        expect(filterCatalog(catalog, { goal: 'ads', status: 'all', showAll: true })).toEqual([]);
        expect(relevantGoals(catalog, false).map((g) => g.key)).toEqual(['recover_sales']);
        expect(hiddenCount(catalog)).toBe(2);
    });

    it('suma lo que generaron este mes, también la que se pausó después de vender', () => {
        expect(monthRevenue(catalog.data)).toBe(350000);
    });
});

describe('«Tus estrategias» con su dinero (0.34.0, A7)', () => {
    const result = (revenue: string, orders = 0) => ({ revenue, orders, conversions: null, messages: null });

    it('van las prendidas y las que generaron algo, de la que más trajo a la que menos', () => {
        const list = yourStrategies([
            strategy('abandoned_cart', 'recover_sales', 'active', { result: result('120000.00', 2) }),
            strategy('second_purchase', 'sell_again', 'active', { result: result('0.00') }),
            strategy('winback', 'sell_again', 'paused', { result: result('450000.00', 3) }),
            strategy('review_request', 'reputation', 'paused', { result: result('0.00') }),
            strategy('birthday', 'loyalty', 'available'),
        ]);
        expect(list.map((s) => s.key)).toEqual(['winback', 'abandoned_cart', 'second_purchase']);
    });

    it('el cambio frente al mes anterior no inventa una flecha si antes fue 0', () => {
        expect(revenueChange(150, '100.00')).toBeCloseTo(0.5);
        expect(revenueChange(50, 100)).toBeCloseTo(-0.5);
        expect(revenueChange(150, '0.00')).toBeNull();
        expect(revenueChange(150, undefined)).toBeNull();
    });
});

describe('lo que frena a varias, dicho una vez (0.61.0)', () => {
    const channel: StrategyRequirement = { key: 'channel', met: false, required: true, label: 'WhatsApp o correo conectado', hint: null, action: 'Conectar un canal', to: 'conexiones' };
    const ai: StrategyRequirement = { key: 'ai', met: false, required: true, label: 'La IA disponible', hint: null, action: null, to: null };
    const met: StrategyRequirement = { ...channel, met: true };

    it('encuentra el requisito que más se repite entre las que le sirven al negocio', () => {
        const list = [
            strategy('winback', 'sell_again', 'needs_setup', { requirements: [channel] }),
            strategy('birthday', 'loyalty', 'needs_setup', { requirements: [met, channel] }),
            strategy('nps', 'reputation', 'needs_setup', { requirements: [ai] }),
            strategy('referrals', 'loyalty', 'needs_setup', { relevant: false, requirements: [channel] }),
            strategy('abandoned_cart', 'recover_sales', 'active', { requirements: [channel] }),
        ];
        expect(sharedBlocker(list)).toEqual({ requirement: channel, count: 2 });
    });

    it('no dice nada si solo frena a una o si no hay adónde ir a resolverlo', () => {
        expect(sharedBlocker([strategy('winback', 'sell_again', 'needs_setup', { requirements: [channel] })])).toBeNull();
        expect(sharedBlocker([strategy('nps', 'reputation', 'needs_setup', { requirements: [ai] }), strategy('birthday', 'loyalty', 'needs_setup', { requirements: [ai] })])).toBeNull();
        expect(sharedBlocker([strategy('winback', 'sell_again', 'needs_setup', { requirements: [{ ...channel, required: false }] }), strategy('birthday', 'loyalty', 'needs_setup', { requirements: [channel] })])).toBeNull();
    });

    it('cuenta las estrategias de cada objetivo con los filtros', () => {
        expect(goalCounts(catalog, { status: 'all', showAll: false })).toEqual({ all: 3, recover_sales: 3, services: 0, ads: 0 });
        expect(goalCounts(catalog, { status: 'all', showAll: true })).toEqual({ all: 5, recover_sales: 3, services: 2, ads: 0 });
        expect(goalCounts(catalog, { status: 'on', showAll: true })).toEqual({ all: 1, recover_sales: 1, services: 0, ads: 0 });
    });

    it('la barra de cada estrategia es su parte frente a la que más trajo', () => {
        expect(revenueShare(300000, catalog.data)).toBe(1);
        expect(revenueShare(50000, catalog.data)).toBeCloseTo(1 / 6);
        expect(revenueShare(0, [])).toBe(0);
    });
});
