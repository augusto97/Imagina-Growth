import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { type AiPart, type Consumption, budgetTone, channelRow, closingState, dailySeries, historyRows, metaBill, otherChannels, projectFactor, shareOf, tokensOf, whoUsedAi } from './api';
import { ConsumptionPage } from './ConsumptionPage';

/* «Consumo» (0.40.0): la IA y los mensajes del mes, con lo que se paga a cada quien y la proyección al cierre. */

function wrap(node: ReactNode, path = '/w/ws_1/consumo', extra: string[] = []) {
    const workspace = {
        id: 'ws_1',
        name: 'Tienda Café',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role: 'owner',
        abilities: ['viewWorkspace', 'viewDashboards', 'manageMembers', ...extra],
    } as unknown as Workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                    <TooltipProvider>{node}</TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const part = (patch: Partial<AiPart> = {}): AiPart => ({ requests: 0, tokens_in: 0, tokens_out: 0, cache_read: 0, cache_write: 0, cost_usd: 0, ...patch });

function sample(patch: Partial<Consumption> = {}): Consumption {
    return {
        month: '2026-11',
        months: ['2026-11', '2026-10'],
        current: true,
        days: { elapsed: 10, total: 30 },
        currency: 'COP',
        ai: {
            spent_usd: 3,
            spent_local: 12000,
            budget_usd: 25,
            pct: 12,
            configured: true,
            available: true,
            projected_usd: 9,
            projected_local: 36000,
            budget_day: null,
            requests: 76,
            tokens_in: 76000,
            tokens_out: 15200,
            cache_read: 3800,
            cache_write: 0,
            features: [
                { feature: 'sales_agent', ...part({ requests: 30, tokens_in: 30000, cost_usd: 1.5 }) },
                { feature: 'copilot', ...part({ requests: 4, tokens_in: 4000, cost_usd: 0.8 }) },
            ],
            models: [{ model: 'claude-sonnet-5-5', ...part({ requests: 36, cost_usd: 2.9 }) }],
            by_day: [{ date: '2026-11-10', cost_usd: 3 }],
            you: { ...part({ requests: 2, cost_usd: 0.6 }), features: [] },
            others: null,
            automatic: part({ requests: 70, cost_usd: 1.6 }),
            people: [
                { id: 'usr_2', name: 'Sofía Gómez', you: false, ...part({ requests: 4, cost_usd: 0.8 }) },
                { id: 'usr_1', name: 'Andrés', you: true, ...part({ requests: 2, cost_usd: 0.6 }) },
            ],
        },
        whatsapp: {
            connected: true,
            official: true,
            unofficial: true,
            free_service: 1000,
            by_kind: [
                { kind: 'marketing', messages: 6, cost: 300, cost_usd: 0.075 },
                { kind: 'service', messages: 2, cost: 0, cost_usd: 0 },
            ],
            numbers: [
                { id: 'cha_1', name: 'Ventas', identity: '+57 300 0000000', provider: 'meta_cloud', official: true, status: 'active', messages: 4, cost: 103.2, cost_usd: 0.0258 },
                { id: 'cha_2', name: 'Soporte', identity: null, provider: 'imagina_whats', official: false, status: 'active', messages: 1, cost: 0, cost_usd: 0 },
            ],
        },
        channels: [
            { channel: 'whatsapp', messages: 9, cost: 303.2, cost_usd: 0.0758, projected: 909.6 },
            { channel: 'email', messages: 1, cost: 0.4, cost_usd: 0.0001, projected: 1.2 },
        ],
        calls: { made: 3, answered: 2, talk_seconds: 150, cost: 200, currency: 'COP', estimated: true },
        history: [
            { month: '2026-10', ai_usd: 9, messages: 50, messages_usd: 0.0125 },
            { month: '2026-11', ai_usd: 3, messages: 303.2, messages_usd: 0.0758 },
        ],
        meta: { currency: 'COP', estimated: true, fx: { rate: 4000, date: '2026-11-01', source: 'open.er-api.com', manual: false, stale: false }, attribution_url: 'https://www.exchangerate-api.com' },
        ...patch,
    };
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('lógica de Consumo', () => {
    it('cuenta tokens, tonos y partes', () => {
        expect(tokensOf(part({ tokens_in: 10, tokens_out: 5, cache_read: 3, cache_write: 2 }))).toBe(20);
        expect([budgetTone(null), budgetTone(79), budgetTone(80), budgetTone(100)]).toEqual(['ok', 'ok', 'warning', 'critical']);
        expect([shareOf(1, 4), shareOf(5, 4), shareOf(1, 0)]).toEqual([0.25, 1, 0]);
    });

    it('proyecta solo el mes en curso y desde el día 3', () => {
        expect(projectFactor({ current: true, days: { elapsed: 10, total: 30 } })).toBe(3);
        // De hoy cuenta la parte que ya pasó: el día 3 a las 8:00 van 2,33 días, no 3.
        expect(projectFactor({ current: true, days: { elapsed: 3, ran: 2.5, total: 30 } })).toBe(12);
        expect(projectFactor({ current: true, days: { elapsed: 2, total: 30 } })).toBeNull();
        expect(projectFactor({ current: false, days: { elapsed: 31, total: 31 } })).toBeNull();
        expect(projectFactor({ current: true, days: { elapsed: 30, total: 30 } })).toBeNull();
    });

    it('del cierre dice la cifra al ritmo que va, que aún es pronto o que cerró, y nunca «unos $0» (0.59.0)', () => {
        expect(closingState(9, true)).toBe('pace');
        expect(closingState(0, true)).toBe('none');
        expect(closingState(null, true)).toBe('early');
        expect(closingState(9, false)).toBe('closed');
    });

    it('suma lo de Meta (WhatsApp y llamadas) y lo proyecta', () => {
        expect(metaBill(sample())).toEqual({ spent: 503.2, projected: 1509.6 });
        // Sin tasa de cambio no se inventa una cifra.
        expect(metaBill(sample({ channels: [{ channel: 'whatsapp', messages: 1, cost: null, cost_usd: 0.01, projected: null }] }))).toEqual({ spent: null, projected: null });
        expect(metaBill(sample({ calls: null, current: false }))).toEqual({ spent: 303.2, projected: null });
        expect(channelRow(sample({ channels: [] }), 'whatsapp')).toMatchObject({ messages: 0, cost: 0 });
        expect(otherChannels(sample()).map((c) => c.channel)).toEqual(['email']);
    });

    it('ordena quién usó la IA: cada persona con permiso, o tú, los demás y lo automático', () => {
        const ai = sample().ai;
        expect(whoUsedAi(ai).map((r) => [r.kind, r.name])).toEqual([
            ['person', 'Sofía Gómez'],
            ['you', 'Andrés'],
            ['automatic', null],
        ]);
        const mine = whoUsedAi({ ...ai, people: null, others: part({ requests: 4, cost_usd: 0.8 }) });
        expect(mine.map((r) => r.kind)).toEqual(['you', 'others', 'automatic']);
        // Lo que está en cero no aparece.
        expect(whoUsedAi({ ...ai, people: [], automatic: part() })).toEqual([]);
    });
});

describe('gráficas de Consumo (0.61.0)', () => {
    it('llena los días sin IA en cero hasta hoy, o el mes entero si ya cerró', () => {
        const days = dailySeries(sample());
        expect(days).toHaveLength(10);
        expect(days[9]).toEqual({ day: '10', date: '2026-11-10', cost: 3 });
        expect(days[0]?.cost).toBe(0);
        expect(dailySeries(sample({ current: false, days: { elapsed: 30, total: 30 } }))).toHaveLength(30);
    });

    it('ordena la historia del mes más nuevo al más viejo con su parte frente al que más gastó', () => {
        const rows = historyRows(sample().history);
        expect(rows.map((r) => r.month)).toEqual(['2026-11', '2026-10']);
        expect(rows[1]?.share).toBe(1);
        expect(rows[0]?.share).toBeCloseTo(3.0758 / 9.0125, 4);
        expect(rows[1]?.aiShare).toBeCloseTo(9 / 9.0125, 4);
        expect(historyRows([{ month: '2026-10', ai_usd: 0, messages: 0, messages_usd: 0 }])[0]).toMatchObject({ share: 0, aiShare: 0 });
    });
});

describe('pantalla de Consumo', () => {
    it('muestra la IA por función y persona, WhatsApp por tipo y número, y el mes elegido', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(sample());
        render(wrap(<ConsumptionPage />, '/w/ws_1/consumo?mes=2026-11'));
        expect(await screen.findByText('Inteligencia artificial')).toBeTruthy();
        expect(get.mock.calls[0]?.[0]).toBe('/api/w/ws_1/consumption?month=2026-11');
        expect(screen.getByText('Agente de ventas')).toBeTruthy();
        expect(screen.getByText('Crear con IA')).toBeTruthy();
        expect(screen.getByText('Sofía Gómez')).toBeTruthy();
        expect(screen.getByText('Automático (el agente y las tareas solas)')).toBeTruthy();
        expect(screen.getByText('Al ritmo de este mes, cerrarías en unos US$9,00.')).toBeTruthy();
        expect(screen.getByText('Marketing')).toBeTruthy();
        expect(screen.getByText('Respuestas al cliente')).toBeTruthy();
        expect(screen.getByText('Ventas')).toBeTruthy();
        expect(screen.getByText('Sin costo de Meta')).toBeTruthy();
        expect(screen.getByText(/Las respuestas dentro de las 24 horas desde que te escribió son gratis hasta 1\.000/)).toBeTruthy();
        expect(screen.getByText('Otros canales')).toBeTruthy();
        expect(screen.getByText('Mes a mes')).toBeTruthy();
        expect(screen.getByRole<HTMLSelectElement>('combobox', { name: 'Mes' }).value).toBe('2026-11');
    });

    it('pone la cifra de Meta junto al estimado, y dice por qué si Meta no la muestra (0.80.0)', async () => {
        const base = sample();
        const byMeta = { cost: 450, messages: 11, missing: null, synced_at: '2026-11-10T10:43:00Z' };
        const numbers = base.whatsapp.numbers.map((n) => (n.official ? { ...n, meta: { cost: 450, messages: 11 } } : n));
        const get = vi.spyOn(api, 'get').mockResolvedValue(sample({ whatsapp: { ...base.whatsapp, numbers, by_meta: byMeta } }));
        const { unmount } = render(wrap(<ConsumptionPage />, '/w/ws_1/consumo'));
        expect(await screen.findByText('Según Meta')).toBeTruthy();
        expect(screen.getByText('Estimado')).toBeTruthy();
        expect(screen.getByText(/^Según Meta: /).textContent).toContain('450');
        expect(screen.getByText(/manda la factura de Meta/)).toBeTruthy();
        unmount();

        get.mockResolvedValue(sample({ whatsapp: { ...base.whatsapp, by_meta: { ...byMeta, cost: null, missing: 'cost' } } }));
        render(wrap(<ConsumptionPage />, '/w/ws_1/consumo'));
        expect(await screen.findByText(/Meta no muestra el costo de esta cuenta/)).toBeTruthy();
    });

    it('avisa el día en que se llegaría al tope y que la IA aún no se usa', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(sample({ ai: { ...sample().ai, budget_day: 17, projected_usd: 9 } }));
        render(wrap(<ConsumptionPage />));
        expect(await screen.findByText(/llegarías al tope el día 17/)).toBeTruthy();
        cleanup();
        vi.spyOn(api, 'get').mockResolvedValue(sample({ ai: { ...sample().ai, requests: 0, spent_usd: 0, projected_usd: 0, features: [], people: [], automatic: part() } }));
        render(wrap(<ConsumptionPage />));
        expect(await screen.findByText(/Este mes todavía no se ha usado la IA\./)).toBeTruthy();
        // En cero no se proyecta «unos US$0,00».
        expect(screen.queryByText(/cerrarías en unos/)).toBeNull();
    });

    it('sin IA no muestra «US$0 de US$80»: dice qué falta y ofrece la clave propia a quien puede ponerla (0.81.0)', async () => {
        const off = sample();
        off.ai = { ...off.ai, spent_usd: 0, spent_local: 0, budget_usd: 80, pct: 0, configured: false, available: false, reason: 'own_key', projected_usd: null, requests: 0, features: [], models: [], by_day: [], people: [] };
        vi.spyOn(api, 'get').mockResolvedValue(off);
        const view = render(wrap(<ConsumptionPage />));
        expect(await screen.findByText(/falta conectar una clave de IA/)).toBeTruthy();
        expect(view.container.textContent).not.toMatch(/80/);
        expect(screen.getByText(/dueño o un administrador de tu negocio/)).toBeTruthy();
        expect(screen.queryByRole('link', { name: 'Conectar mi clave de IA' })).toBeNull();
        cleanup();

        render(wrap(<ConsumptionPage />, '/w/ws_1/consumo', ['manageWorkspace']));
        expect((await screen.findByRole('link', { name: 'Conectar mi clave de IA' })).getAttribute('href')).toBe('/w/ws_1/ia');
    });

    it('quién paga la IA se dice una vez y sin contradicciones: el plan, tu clave o nadie (0.84.0)', async () => {
        const unused = { spent_usd: 0, spent_local: 0, pct: 0, projected_usd: null, projected_local: null, requests: 0, features: [], models: [], by_day: [], people: [], automatic: part() };
        const show = (ai: Partial<Consumption['ai']>) => {
            cleanup();
            vi.spyOn(api, 'get').mockResolvedValue(sample({ ai: { ...sample().ai, ...unused, ...ai } }));
            return render(wrap(<ConsumptionPage />)).container;
        };

        // La paga el negocio y falta su clave: lo dice el resumen de arriba y nada más. Antes, debajo, «incluida en tu plan».
        let page = show({ configured: false, available: false, reason: 'own_key' });
        expect(await screen.findByText(/falta conectar una clave de IA/)).toBeTruthy();
        expect(page.textContent).not.toMatch(/incluida en tu plan/i);
        expect(screen.queryByText(/Este mes todavía no se ha usado la IA\./)).toBeNull();

        // Con su clave conectada y sin uso todavía.
        page = show({ configured: false, available: true, reason: null });
        expect(await screen.findByText(/Este mes todavía no se ha usado la IA\./)).toBeTruthy();
        expect(page.textContent).toMatch(/Funciona con tu clave: lo que gaste lo pagas a tu proveedor\./);
        expect(page.textContent).not.toMatch(/incluida en tu plan/i);

        // El plan no trae IA: ni «incluida» ni «US$0,00».
        page = show({ configured: true, available: false, budget_usd: 0, reason: 'plan' });
        expect(await screen.findByText('Tu plan no incluye la IA: no hay consumo este mes.')).toBeTruthy();
        expect(page.textContent).not.toMatch(/incluida en tu plan/i);
        expect(screen.queryByText(/Este mes todavía no se ha usado la IA\./)).toBeNull();

        // El plan la incluye.
        page = show({ configured: true, available: true, reason: null });
        expect(await screen.findByText(/Este mes todavía no se ha usado la IA\./)).toBeTruthy();
        expect(page.textContent).toMatch(/incluida en tu plan/i);
    });

    describe('cada dato una vez (0.84.0)', () => {
        const nothing = { spent_usd: 0, spent_local: 0, pct: 0, projected_usd: null, projected_local: null, requests: 0, features: [], models: [], by_day: [], people: [], automatic: part() };
        const base = sample();
        const unofficial = base.whatsapp.numbers.filter((n) => !n.official).map((n) => ({ ...n, messages: 11 }));
        const show = async (patch: Partial<Consumption>) => {
            cleanup();
            vi.spyOn(api, 'get').mockResolvedValue(sample(patch));
            const { container } = render(wrap(<ConsumptionPage />));
            await screen.findByText('Lo cobra Meta');
            return container;
        };

        it('con el mes en cero queda el resumen: ni la tabla por tipo ni la nota de los estimados', async () => {
            const page = await show({
                ai: { ...base.ai, ...nothing, configured: false, available: false, reason: 'own_key' },
                whatsapp: { ...base.whatsapp, official: false, unofficial: true, numbers: unofficial, by_kind: [{ kind: 'service', messages: 11, cost: 0, cost_usd: 0 }] },
                channels: [{ channel: 'whatsapp', messages: 11, cost: 0, cost_usd: 0, projected: 0 }],
                calls: null,
                history: [],
            });
            expect(page.textContent).toMatch(/Sin cobros de Meta este mes/);
            // Por qué no hay cobro, junto a la cifra y una sola vez.
            expect(page.textContent.match(/no pagan a Meta/g)).toHaveLength(1);
            expect(screen.queryByText('Por tipo de mensaje')).toBeNull();
            expect(screen.queryByText('Por número')).toBeNull();
            expect(page.textContent).not.toMatch(/son estimados/);
        });

        it('sin número conectado lo dice arriba con su botón, y no «$0» y la misma falta en otra tarjeta', async () => {
            const page = await show({
                whatsapp: { ...base.whatsapp, connected: false, official: false, unofficial: false, numbers: [], by_kind: [] },
                channels: [],
                calls: null,
            });
            expect(page.textContent.match(/número de WhatsApp conectado/g)).toHaveLength(1);
            expect(screen.getByRole('link', { name: 'Conectar WhatsApp' }).getAttribute('href')).toBe('/w/ws_1/conexiones');
            expect(page.textContent).not.toMatch(/Sin cobros de Meta/);
        });

        it('un mes que ya cerró muestra lo que se cobró aunque el número ya no esté conectado', async () => {
            await show({ current: false, days: { elapsed: 30, total: 30 }, whatsapp: { ...base.whatsapp, connected: false, official: false, unofficial: false, numbers: [] }, calls: null });
            expect(screen.getByText('Por tipo de mensaje')).toBeTruthy();
            expect(screen.queryByText(/Todavía no tienes un número/)).toBeNull();
        });

        it('si la IA se detuvo dice el motivo de verdad y lleva a donde se arregla', async () => {
            await show({ ai: { ...base.ai, pct: 100, available: false, reason: 'budget' } });
            expect(screen.getByText(/Llegaste al tope de este mes/)).toBeTruthy();
            expect(screen.getByRole('link', { name: 'Ver tu plan' }).getAttribute('href')).toBe('/w/ws_1/facturacion');

            // La clave propia sin saldo no es «el tope del plan».
            cleanup();
            vi.spyOn(api, 'get').mockResolvedValue(sample({ ai: { ...base.ai, configured: false, available: false, reason: 'own_error' } }));
            render(wrap(<ConsumptionPage />, '/w/ws_1/consumo', ['manageWorkspace']));
            expect(await screen.findByText(/Tu clave de IA dejó de funcionar/)).toBeTruthy();
            expect(screen.queryByText(/Llegaste al tope/)).toBeNull();
            expect(screen.getByRole('link', { name: 'Ir a Ajustes → IA' }).getAttribute('href')).toBe('/w/ws_1/ia');
        });

        it('cada mes de la historia se abre', async () => {
            await show({});
            expect(screen.getByRole('link', { name: /octubre de 2026/i }).getAttribute('href')).toContain('mes=2026-10');
        });
    });

    it('separa lo de la clave propia por proveedor y avisa el modelo sin precio (0.71.0)', async () => {
        const own = {
            usd: 1.2,
            estimated: true,
            unpriced: [{ provider: 'gemini' as const, model: 'gemini-propio' }],
            projected_usd: 3.6,
            providers: [
                {
                    provider: 'openai' as const,
                    label: 'OpenAI',
                    estimated: true,
                    ...part({ requests: 5, cost_usd: 1.2 }),
                    models: [{ model: 'gpt-5-mini', price: { input: 0.25, output: 2, cache_read: null, source: 'list' as const }, ...part({ requests: 5, cost_usd: 1.2 }) }],
                },
            ],
        };
        vi.spyOn(api, 'get').mockResolvedValue(sample({ ai: { ...sample().ai, own_usd: 1.2, platform_usd: 1.8, own } }));
        render(wrap(<ConsumptionPage />));
        expect(await screen.findByText('Con tu clave')).toBeTruthy();
        expect(screen.getByText('Lo cobra tu proveedor en tu cuenta. Al ritmo que va, cerrarías en unos US$3,60.')).toBeTruthy();
        expect(screen.getByText(/gpt-5-mini · 5 llamadas/)).toBeTruthy();
        expect(screen.getByText('No conocemos el precio de gemini-propio: su costo quedó en $0.')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Poner el precio' }).getAttribute('href')).toBe('/w/ws_1/ia');
    });
});
