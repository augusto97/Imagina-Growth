import { describe, expect, it } from 'vitest';
import { heroMode, homeDetailUrl, isBlocking, kpiBetter, kpiSeries, moneyPartRows, moneyTrend, todayLink } from './api';
import { greetingKey, hourIn, monthName, stretchLabel } from './greeting';
import type { HomeMoney, HomePotential, MoneyParts } from './types';

const zero = { revenue: '0.00', orders: 0 };
const parts = (p: Partial<MoneyParts> = {}): MoneyParts => ({
    chats: { ...zero, ai: zero, team: zero, leads: zero },
    flows: zero,
    campaigns: zero,
    other: zero,
    ...p,
});

const money = (overrides: Partial<HomeMoney> = {}): HomeMoney => ({
    total: '0.00',
    orders: 0,
    store_total: '0.00',
    share_pct: 0,
    previous: { total: '0.00', orders: 0, share_pct: 0, from: '2026-10-01', to: '2026-10-31' },
    change_pct: null,
    breakdown: [],
    parts: parts(),
    low: true,
    ...overrides,
});

const potential: HomePotential = {
    strategy: 'abandoned_cart',
    name: 'Recupera carritos abandonados',
    status: 'available',
    kind: 'abandoned_carts',
    count: 37,
    value: '4200000.00',
    estimated: '210000.00',
    rate: 0.05,
    rate_key: 'cart_recovery_rate',
    window_days: 30,
    summary: 'En los últimos 30 días hubo 37 carritos abandonados por $4.200.000.',
};

describe('Inicio', () => {
    it('la tarjeta héroe muestra el dinero, o el potencial si todavía no hay', () => {
        expect(heroMode({ money: money({ total: '300000.00', low: false }), potential: null })).toBe('money');
        expect(heroMode({ money: money(), potential })).toBe('potential');
        expect(heroMode({ money: money(), potential: null })).toBe('empty');
        expect(heroMode({ money: money({ total: '5000.00' }), potential: null })).toBe('money');
        // Con ventas desde los chats, el dinero aunque sea poco: la cifra que guía no se esconde tras el potencial (0.29.0).
        const chats = { revenue: '80000.00', orders: 1, ai: { revenue: '80000.00', orders: 1 }, team: zero, leads: zero };
        expect(heroMode({ money: money({ total: '80000.00', parts: parts({ chats }) }), potential })).toBe('money');
    });

    it('«Generado este mes» en sus partes: los chats primero con la IA y el equipo, solo lo que vendió (0.29.0, R2)', () => {
        expect(moneyPartRows(undefined)).toEqual([]);
        expect(moneyPartRows(parts())).toEqual([]);
        const rows = moneyPartRows(
            parts({
                chats: { revenue: '1000.00', orders: 3, ai: { revenue: '700.00', orders: 2 }, team: { revenue: '300.00', orders: 1 }, leads: zero },
                campaigns: { revenue: '2000.00', orders: 1 },
                other: { revenue: '10.00', orders: 1 },
            }),
        );
        expect(rows.map((r) => [r.key, r.metric, r.bar])).toEqual([
            ['chats', 'conversation_sales', 50],
            ['campaigns', 'campaign_sales', 100],
            ['other', 'other_sales', 4],
        ]);
        expect(rows[0]?.sub.map((s) => [s.key, s.metric, s.revenue])).toEqual([
            ['ai', 'ai_sales', '700.00'],
            ['team', 'team_sales', '300.00'],
        ]);
        expect(rows[1]?.sub).toEqual([]);
        expect(rows.map((r) => r.label)).toEqual(['home.money.parts.chats', 'home.money.parts.campaigns', 'home.money.parts.other']);
    });

    it('lo demás dice de dónde salió: un módulo da su nombre, varios van debajo y, si es lo único, cada uno es su fila (0.59.0)', () => {
        const quotes = { key: 'quotes', revenue: '5090000.00', orders: 1 };
        const leads = { key: 'leads', revenue: '9290000.00', orders: 1 };
        // Un negocio de servicios: todo cae en lo demás; nada de «Lo demás» al 100 %.
        const alone = moneyPartRows(parts({ other: { revenue: '14380000.00', orders: 2, modules: [leads, quotes] } }));
        expect(alone.map((r) => [r.label, r.revenue, r.bar, r.metric])).toEqual([
            ['home.money.parts.module.leads', '9290000.00', 100, 'other_sales'],
            ['home.money.parts.module.quotes', '5090000.00', 55, 'other_sales'],
        ]);
        // Con otra parte: lo demás lleva sus módulos debajo.
        const mixed = moneyPartRows(parts({ flows: { revenue: '100.00', orders: 1 }, other: { revenue: '14380000.00', orders: 2, modules: [leads, quotes] } }));
        expect(mixed.map((r) => r.label)).toEqual(['home.money.parts.flows', 'home.money.parts.other']);
        expect(mixed[1]?.sub.map((s) => s.label)).toEqual(['home.money.parts.module.leads', 'home.money.parts.module.quotes']);
        // Un solo módulo: la fila lleva su nombre y nada debajo.
        const one = moneyPartRows(parts({ other: { revenue: '5090000.00', orders: 1, modules: [quotes] } }));
        expect(one.map((r) => [r.label, r.sub.length])).toEqual([['home.money.parts.module.quotes', 0]]);
    });

    it('la tendencia frente al mes anterior', () => {
        expect(moneyTrend(money({ change_pct: 12.5 }))).toBe('up');
        expect(moneyTrend(money({ change_pct: -3 }))).toBe('down');
        expect(moneyTrend(money({ change_pct: 0 }))).toBe('flat');
        expect(moneyTrend(money())).toBeNull();
    });

    it('conectar la web o un canal bloquea lo demás', () => {
        expect(isBlocking({ kind: 'connect_site' })).toBe(true);
        expect(isBlocking({ kind: 'insight' })).toBe(false);
    });

    it('mientras el asistente no termine, conectar la web o un canal abre su paso del asistente', () => {
        expect(todayLink({ kind: 'connect_site', to: 'sitios?conectar=1' }, true)).toBe('configurar?paso=connect');
        expect(todayLink({ kind: 'connect_channel', to: 'canales' }, true)).toBe('configurar?paso=channels');
        expect(todayLink({ kind: 'connect_site', to: 'sitios?conectar=1' }, false)).toBe('sitios?conectar=1');
        expect(todayLink({ kind: 'insight', to: 'hallazgos' }, true)).toBe('hallazgos');
    });

    it('los KPI: la primera respuesta es mejor cuanto menor, y la minigráfica sale de la serie que manda el servidor', () => {
        expect(kpiBetter('first_response_minutes')).toBe('down');
        expect(kpiBetter('revenue')).toBe('up');
        const kpis = { series_keys: ['leads' as const], series: [{ date: '2026-11-01', leads: 2 }, { date: '2026-11-02' }] };
        expect(kpiSeries(kpis, 'leads')).toEqual([2, 0]);
        expect(kpiSeries(kpis, 'won_value')).toBeUndefined();
        expect(kpiSeries({ series_keys: ['leads'], series: [{ date: '2026-11-01', leads: 0 }] }, 'leads')).toBeUndefined();
    });

    it('el saludo según la hora del negocio y el nombre del mes', () => {
        expect(greetingKey(7)).toBe('morning');
        expect(greetingKey(15)).toBe('afternoon');
        expect(greetingKey(22)).toBe('evening');
        expect(greetingKey(3)).toBe('evening');
        expect(hourIn('America/Bogota', new Date('2026-11-20T15:00:00Z'))).toBe(10);
        expect(monthName('2026-10-01', 'es-CO')).toBe('octubre');
        expect(monthName('2026-11-01', 'es-CO', true)).toBe('noviembre de 2026');
    });

    it('dice contra qué tramo del mes anterior compara (0.26.1)', () => {
        // El 10 de diciembre se compara con el 1 al 10 de noviembre, no con noviembre completo.
        expect(stretchLabel('2026-11-01', '2026-11-10', 'es-CO')).toBe('1–10 nov.');
        expect(stretchLabel('2026-11-01', '2026-11-01', 'es-CO')).toBe('1 nov.');
        // El mes completo (el 31 de marzo contra todo febrero) va con el nombre del mes.
        expect(stretchLabel('2026-02-01', '2026-02-28', 'es-CO')).toBe('febrero');
        expect(stretchLabel('2026-10-28', '2026-11-03', 'es-CO')).toBe('28 oct. – 3 nov.');
        expect(stretchLabel('no', 'sirve', 'es-CO')).toBe('no');
    });
});

describe('homeDetailUrl (0.33.0, R6)', () => {
    it('con las fechas de Resultados las manda; en el Inicio, solo el periodo', () => {
        expect(homeDetailUrl('ws_1', 'replied', 'range', { from: '2026-11-01', to: '2026-11-20' })).toBe('/api/w/ws_1/home/detail?metric=replied&period=range&from=2026-11-01&to=2026-11-20');
        expect(homeDetailUrl('ws_1', 'ai_sales', 'month', { from: '2026-11-01', to: '2026-11-20' })).toBe('/api/w/ws_1/home/detail?metric=ai_sales&period=month');
    });
});
