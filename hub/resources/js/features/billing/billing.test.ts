import { describe, expect, it } from 'vitest';
import esCO from '@/locales/es-CO/billing.json';
import type { PlanInfo, PlatformReturn } from './api';
import { annualPrice, billingBanner, comparablePlans, extraClientPrice, formatTimes, limitCell, meterState, meterWidth, nextPlan, planGridClass, planHighlights, planPrice, returnHeadline, returnSources, splitMeters, usagePending, visibleCounts } from './model';

const plan = (id: string, metric: 'orders' | 'contacts', usd: string, cop: string | null = null): PlanInfo => ({
    id,
    name: id,
    metric,
    included: 100,
    modules: [],
    limits: {},
    price_usd: usd,
    price_cop: cop,
});

describe('plan y facturación', () => {
    it('marca los umbrales del 80 % y el 100 %', () => {
        expect(meterState(null)).toBe('ok');
        expect(meterState(79)).toBe('ok');
        expect(meterState(80)).toBe('warning');
        expect(meterState(99)).toBe('warning');
        expect(meterState(100)).toBe('critical');
        expect(meterState(140)).toBe('critical');
    });

    it('la barra no pasa del 100 % ni baja de 0', () => {
        expect(meterWidth({ value: 150, limit: 100 })).toBe(1);
        expect(meterWidth({ value: 40, limit: 100 })).toBe(0.4);
        expect(meterWidth({ value: 5, limit: null })).toBe(0);
        expect(meterWidth({ value: 5, limit: 0 })).toBe(0);
    });

    it('separa los medidores con límite de los conteos', () => {
        const { limited, counts } = splitMeters([
            { metric: 'orders', value: 1, limit: 10, pct: 10, state: 'ok' },
            { metric: 'sms', value: 3, limit: null, pct: null, state: 'ok' },
        ]);
        expect(limited.map((m) => m.metric)).toEqual(['orders']);
        expect(counts.map((m) => m.metric)).toEqual(['sms']);
    });

    it('muestra la franja de gracia, de suspensión o de prueba por vencer', () => {
        const now = new Date('2026-11-18T12:00:00Z');
        expect(billingBanner('active', null, null, now)).toBeNull();
        expect(billingBanner('grace', '2026-11-25T00:00:00Z', null, now)).toEqual({
            tone: 'warning',
            kind: 'grace',
            until: '2026-11-25T00:00:00Z',
        });
        expect(billingBanner('suspended', null, null, now)?.tone).toBe('critical');
        expect(billingBanner('trial', null, '2026-11-20T00:00:00Z', now)?.kind).toBe('trial');
        expect(billingBanner('trial', null, '2026-12-20T00:00:00Z', now)).toBeNull();
    });

    it('cobra en COP si el plan tiene precio en COP; si no, en USD', () => {
        expect(planPrice(plan('a', 'orders', '49', '199000'), 'COP')).toEqual({
            amount: '199000',
            currency: 'COP',
        });
        expect(planPrice(plan('a', 'orders', '49', null), 'COP')).toEqual({
            amount: '49',
            currency: 'USD',
        });
        expect(planPrice(plan('a', 'orders', '49', '199000'), 'MXN')).toEqual({
            amount: '49',
            currency: 'USD',
        });
    });

    it('compara solo planes de la misma métrica, del más barato al más caro', () => {
        const all = [plan('pro', 'orders', '349'), plan('serv', 'contacts', '39'), plan('inicio', 'orders', '49')];
        expect(comparablePlans(all, all[2] ?? null).map((p) => p.id)).toEqual(['inicio', 'pro']);
        expect(comparablePlans(all, null).map((p) => p.id)).toEqual(['serv', 'inicio', 'pro']);
    });

    it('el plan de entrada «Conversaciones» se compara también en una tienda (se mide por contactos)', () => {
        const all = [plan('pro', 'orders', '349'), plan('conversaciones', 'contacts', '59'), plan('serv', 'contacts', '39'), plan('inicio', 'orders', '49')];
        expect(comparablePlans(all, all[3] ?? null).map((p) => p.id)).toEqual(['inicio', 'conversaciones', 'pro']);
    });

    it('los planes para todos se comparan con cualquiera y los de agencia van al final (0.72.0)', () => {
        const either = (id: string, usd: string): PlanInfo => ({ ...plan(id, 'orders', usd), either: true });
        const agency: PlanInfo = { ...either('agencias', '112'), clients_included: 3, extra_client_usd: '29.00', extra_client_cop: '99000.00' };
        const all = [agency, either('pro', '287'), plan('inicio', 'contacts', '43'), either('crecimiento', '145'), plan('viejo_servicios', 'contacts', '39')];
        expect(comparablePlans(all, plan('tienda_inicio', 'orders', '49')).map((p) => p.id)).toEqual(['inicio', 'crecimiento', 'pro', 'agencias']);
        // Con un plan para todos se ven todos: ya no hay «planes de tienda» y «de servicios».
        expect(comparablePlans(all, all[3] ?? null)).toHaveLength(5);
        expect(extraClientPrice({ ...agency, price_cop: '390000.00' }, 'COP')).toEqual({ amount: '99000.00', currency: 'COP' });
        expect(extraClientPrice(agency, 'MXN')).toEqual({ amount: '29.00', currency: 'USD' });
        expect(extraClientPrice(either('pro', '287'), 'COP')).toBeNull();
    });

    it('el pago anual muestra lo que sale al mes y el total del año con el descuento', () => {
        expect(annualPrice('149000.00', 20)).toEqual({ month: 119200, year: 1430400 });
        expect(annualPrice('100', 0)).toEqual({ month: 100, year: 1200 });
    });

    it('en «Comparar planes» dice «Sin límite» donde no hay tope, nunca «0» (E20)', () => {
        expect(limitCell('included', 0)).toEqual({ kind: 'unlimited' });
        expect(limitCell('included', 300)).toEqual({ kind: 'number', value: 300 });
        expect(limitCell('users', undefined)).toEqual({ kind: 'unlimited' });
        expect(limitCell('emails', undefined)).toEqual({ kind: 'unlimited' });
        expect(limitCell('users', 3)).toEqual({ kind: 'number', value: 3 });
        // Correos en 0: el plan no incluye envío por la plataforma.
        expect(limitCell('emails', 0)).toEqual({ kind: 'notIncluded' });
        // Sin clave, la IA y la API usan el valor de la plataforma.
        expect(limitCell('ai_budget_usd', undefined)).toEqual({ kind: 'platform' });
        expect(limitCell('api_requests_per_minute', undefined)).toEqual({ kind: 'platform' });
        expect(limitCell('ai_budget_usd', 15)).toEqual({ kind: 'money', value: 15 });
        expect(esCO.billing.compare.unlimited).toBe('Sin límite');
    });

    it('los planes van en una fila en pantalla ancha, sin dejar uno solo abajo (0.59.0)', () => {
        expect(planGridClass(5)).toContain('@5xl:grid-cols-5');
        expect(planGridClass(4)).toContain('@4xl:grid-cols-4');
        expect(planGridClass(3)).toContain('grid-cols-3');
        expect(planGridClass(2)).toBe('igr:@xl:grid-cols-2');
    });

    it('tiene texto para cada métrica, estado y módulo que manda el servidor', () => {
        const b = esCO.billing;
        for (const m of ['orders', 'contacts', 'emails', 'wa_marketing', 'wa_utility', 'wa_service', 'sms', 'events', 'ai_cost_usd']) expect(b.metric).toHaveProperty(m);
        for (const s of ['trial', 'active', 'grace', 'suspended']) expect(b.status).toHaveProperty(s);
        for (const s of ['draft', 'sent', 'paid', 'overdue', 'void']) expect(b.invoiceStatus).toHaveProperty(s);
        for (const m of ['onsite', 'loyalty', 'referrals', 'reviews', 'inbox', 'ai', 'ai_agent', 'services', 'bookings', 'quotes', 'api', 'mcp', 'agency_reports', 'white_label'])
            expect(b.module).toHaveProperty(m);
    });
});

describe('lo que te devolvió la plataforma (0.29.0)', () => {
    const ret = (over: Partial<PlatformReturn> = {}, current: Partial<PlatformReturn['current']> = {}): PlatformReturn => ({
        currency: 'COP',
        plan: { id: 'tienda_pro', name: 'Tienda · Pro' },
        price: 1399000,
        price_source: { amount: 1399000, currency: 'COP' },
        reason: null,
        current: {
            from: '2026-12-01',
            to: '2026-12-31',
            generated: 3899400,
            orders: 12,
            ratio: 2.8,
            sources: [
                { key: 'campaigns', revenue: 899400, orders: 3 },
                { key: 'ai_agent', revenue: 3000000, orders: 9 },
            ],
            ...current,
        },
        previous: { from: '2026-11-01', to: '2026-11-30', generated: 2798000, orders: 8, ratio: 2 },
        change_pct: null,
        in_progress: true,
        ...over,
    });

    it('con precio dice las veces; sin precio, solo lo generado y por qué', () => {
        expect(returnHeadline(ret())).toEqual({ kind: 'ratio', reason: null });
        expect(returnHeadline(ret({ price: null, reason: 'free' }, { ratio: null }))).toEqual({ kind: 'generated', reason: 'free' });
        expect(returnHeadline(ret({ price: null, reason: 'no_rate' }, { ratio: null }))).toEqual({ kind: 'generated', reason: 'no_rate' });
        expect(returnHeadline(ret({ price: null, reason: 'no_plan' }, { ratio: null }))).toEqual({ kind: 'generated', reason: null });
        expect(returnHeadline(ret({}, { generated: 0, ratio: 0, sources: [] })).kind).toBe('empty');
    });

    it('escribe las veces con un decimal solo si hace falta', () => {
        expect(formatTimes(2.8)).toBe('2,8');
        expect(formatTimes(3)).toBe('3');
        expect(formatTimes(12.5)).toBe('12,5');
    });

    it('ordena las fuentes por lo que aportaron, con su parte del total', () => {
        expect(returnSources(ret()).map((s) => [s.key, s.share])).toEqual([
            ['ai_agent', 76.9],
            ['campaigns', 23.1],
        ]);
    });

    it('tiene el nombre de cada fuente del dinero generado', () => {
        const names = (esCO as { billing: { return: { sources: Record<string, string> } } }).billing.return.sources;
        for (const key of ['affiliates', 'referrals', 'flows', 'campaigns', 'ai_agent', 'inbox', 'widgets', 'recovered_carts', 'messages', 'leads', 'bookings', 'quotes']) {
            expect(names[key]).toBeTruthy();
        }
    });
});

describe('el plan en palabras (0.34.0, A13)', () => {
    const meter = (metric: string, value: number) => ({ metric, value, limit: null, pct: null, state: 'ok' as const });

    it('no muestra conteos internos ni ceros sueltos', () => {
        const shown = visibleCounts([meter('orders', 120), meter('events', 50_000), meter('ai_tokens', 9_000), meter('ai_cost_usd', 2), meter('sms', 0), meter('emails', 30)]);
        expect(shown.map((m) => m.metric)).toEqual(['orders', 'emails']);
    });

    it('sin cálculo del mes dice que aún no se calculó', () => {
        expect(usagePending({ computed_at: null })).toBe(true);
        expect(usagePending({ computed_at: '2026-12-11 10:00:00' })).toBe(false);
    });

    it('los textos no dicen «Periodo» con la fecha técnica', () => {
        expect(esCO.billing.usage.title).not.toMatch(/Periodo/);
        expect(esCO.billing.usage.calculating).toBe('Estamos calculando tu uso de este mes…');
    });
});

describe('tarjetas de planes (0.61.0)', () => {
    it('dice lo que suma cada plan frente al anterior', () => {
        const a = { ...plan('Inicio', 'contacts', '10'), modules: ['analytics', 'segments'] };
        const b = { ...plan('Pro', 'contacts', '50'), modules: ['analytics', 'segments', 'flows', 'inbox'] };
        expect(planHighlights([a, b])).toEqual([
            { id: 'Inicio', previous: null, added: ['analytics', 'segments'] },
            { id: 'Pro', previous: 'Inicio', added: ['flows', 'inbox'] },
        ]);
        expect(planHighlights([])).toEqual([]);
    });
});

describe('el siguiente plan (0.84.0)', () => {
    const with_ = (id: string, usd: string, modules: string[], clients: number | null = null): PlanInfo => ({ ...plan(id, 'contacts', usd), modules, clients_included: clients });
    const small = with_('a', '10', ['inbox']);
    const big = with_('b', '50', ['inbox', 'reviews']);
    const agency = with_('g', '30', ['inbox', 'reviews', 'white_label'], 3);
    const agencyBig = with_('h', '90', ['inbox', 'reviews', 'white_label'], 10);

    it('es el más barato que suma y nunca uno que quite funciones', () => {
        const plans = [small, with_('c', '20', ['reviews']), big, agency];
        expect(nextPlan({ plan: small, plans })?.id).toBe('b');
        expect(nextPlan({ plan: big, plans })).toBeNull();
        expect(nextPlan({ plan: null, plans })).toBeNull();
    });

    it('a una agencia no se le ofrece un plan de un solo negocio', () => {
        expect(nextPlan({ plan: agency, plans: [small, big, agency] })).toBeNull();
        expect(nextPlan({ plan: agency, plans: [small, big, agency, agencyBig] })?.id).toBe('h');
    });
});
