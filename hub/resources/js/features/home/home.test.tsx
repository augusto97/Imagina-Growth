import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { Toaster } from '@/components/ui/toaster';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { agentNeedRows, awayHasNews, compactMoney, conversationsMode, firstWeekOpen, funnelSteps, mobileStrip, nightHasNews, salesSplit, savedTime, visibleToday } from './api';
import { HomePage } from './HomePage';
import type { Home, HomeConversations } from './types';

/* El Inicio de la 0.15.0 «Enfoque» (docs/diseno/enfoque-v3.md §4): conversaciones primero y cada cifra se abre. */

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

const workspace = {
    id: 'ws_1',
    name: 'Tienda Café',
    slug: 'cafe',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'viewDashboards', 'useInbox', 'manageInbox', 'viewAllContacts', 'manageMarketing'],
    requires_two_factor: false,
    business_type: 'store',
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Ana Gómez', email: 'ana@cafe.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const conversations = (patch: Partial<HomeConversations> = {}): HomeConversations => ({
    available: true,
    channel: { connected: true, whatsapp: 'active' },
    agent: { enabled: true, mode: 'auto', on: true, when: 'always' },
    waiting: {
        count: 4,
        oldest_since: '2026-12-06T13:00:00Z',
        top: [
            { id: 'cnv_1', name: 'Laura Pérez', channel: 'whatsapp', since: '2026-12-06T13:00:00Z', handoff: true },
            { id: 'cnv_2', name: 'Carlos Ruiz', channel: 'whatsapp', since: '2026-12-06T14:00:00Z', handoff: false },
            { id: 'cnv_3', name: 'Marta Díaz', channel: 'web', since: '2026-12-06T14:30:00Z', handoff: false },
        ],
    },
    today: { attended: 18, resolved_alone: 12, replies: 40 },
    sales: {
        currency: 'COP',
        from: '2026-12-01',
        to: '2026-12-31',
        total: '1500000.00',
        orders: 6,
        ai: { revenue: '900000.00', orders: 4 },
        team: { revenue: '450000.00', orders: 1 },
        leads: { revenue: '150000.00', orders: 1 },
        store_total: '6000000.00',
        share_pct: 25,
        window_days: 5,
        previous: { total: '1000000.00', orders: 4, from: '2026-11-01', to: '2026-11-10' },
        change_pct: 50,
    },
    funnel: { chats: 120, attended: 90, resolved_alone: 60, bought: 6, revenue: '1500000.00' },
    time_saved: { minutes: 270, replies: 135, minutes_per_reply: 2, measured: true, samples: 48 },
    services: null,
    ...patch,
});

const home = (patch: Partial<Home> = {}): Home => ({
    workspace: { name: 'Tienda Café', currency: 'COP', timezone: 'America/Bogota' },
    greeting: { name: 'Ana' },
    period: { key: 'month', from: '2026-12-01', to: '2026-12-31' },
    business_type: 'store',
    setup: { status: 'completed', visible: false, current_step: 'done', completed: 6, total: 6, welcome_seen: true },
    alerts: [{ key: 'templates_rejected', to: 'plantillas', count: 2 }],
    conversations: conversations(),
    away: { from: '2026-12-05T22:00:00Z', attended: 7, resolved_alone: 5, sales: { total: '300000.00', orders: 2 }, waiting: 1, new_chats: 9 },
    night: null,
    agent_needs: { questions: 2, proposals: 1, lessons: 0, gaps: 3, total: 6 },
    first_week: {
        steps: [
            { key: 'channel', done: true, to: 'configurar' },
            { key: 'profile', done: false, count: 3, target: 5, to: 'bandeja/agente?tab=sabe' },
            { key: 'reviews', done: false, count: 4, target: 10, to: 'bandeja/agente?seccion=revisar' },
        ],
        completed: 1,
        total: 3,
    },
    money: {
        total: '2000000.00',
        orders: 9,
        store_total: '6000000.00',
        share_pct: 33,
        previous: { total: '0.00', orders: 0, share_pct: 0, from: '2026-11-01', to: '2026-11-30' },
        change_pct: null,
        breakdown: [],
        parts: {
            chats: {
                revenue: '1500000.00',
                orders: 6,
                ai: { revenue: '900000.00', orders: 4 },
                team: { revenue: '450000.00', orders: 1 },
                leads: { revenue: '150000.00', orders: 1 },
            },
            flows: { revenue: '400000.00', orders: 2 },
            campaigns: { revenue: '0.00', orders: 0 },
            other: { revenue: '100000.00', orders: 1 },
        },
        low: false,
    },
    potential: null,
    today: [
        {
            kind: 'insight',
            key: 'insight:ins_1',
            group: 'insight',
            title: 'Tus clientes de Medellín compran menos',
            why: 'Bajaron un 30 % este mes.',
            action: 'Ver la recomendación',
            to: 'hallazgos/ins_1',
            priority: 55,
            strategy: null,
            dismissible: true,
        },
    ],
    strategies: { active: [], suggested: [] },
    kpis: {
        kind: 'store',
        available: true,
        period: { from: '2026-12-01', to: '2026-12-06', timezone: 'America/Bogota', granularity: 'day', compare: null },
        applicable: [],
        definitions: {},
        metrics: {},
        series_keys: [],
        series: [],
        lead_sources: [],
    },
    health: [],
    can: { open_chats: true, open_sales: true, see_names: true, manage_agent: true },
    ...patch,
});

function json(body: unknown, status = 200) {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

/** Un `fetch` que responde por URL y anota cada llamada. */
function server(data: Home) {
    const calls: { url: string; method: string; body?: unknown }[] = [];
    const fetchMock = vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
        const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
        const method = init?.method ?? 'GET';
        calls.push({ url, method, body: typeof init?.body === 'string' ? JSON.parse(init.body) : undefined });
        if (url.includes('csrf-cookie')) return Promise.resolve(new Response(null, { status: 204 }));
        if (url.includes('/home/detail?metric=sales')) {
            return Promise.resolve(
                json({
                    kind: 'sales',
                    metric: 'sales',
                    period: 'month',
                    from: '2026-12-01T05:00:00Z',
                    currency: 'COP',
                    total: 3,
                    parts: [
                        { kind: 'order', total: '300000.00', count: 2 },
                        { kind: 'charge', total: '80000.00', count: 1 },
                    ],
                    rows: [{ kind: 'order', id: 'ord_1', number: '1001', amount: '300000.00', at: '2026-12-03T15:00:00Z', by: 'direct', contact: null, conversation_id: null }],
                }),
            );
        }
        if (url.includes('/home/detail')) {
            return Promise.resolve(
                json({
                    kind: 'conversations',
                    metric: 'attended',
                    period: 'today',
                    from: '2026-12-06T05:00:00Z',
                    currency: 'COP',
                    total: 1,
                    rows: [{ id: 'cnv_9', name: 'Pedro Lara', channel: 'whatsapp', status: 'open', handoff: false, at: '2026-12-06T14:00:00Z', waiting_since: null }],
                }),
            );
        }
        if (url.includes('/home/today/dismiss')) return Promise.resolve(json({ key: 'insight:ins_1', until: '2027-01-05T00:00:00Z' }));
        if (url.includes('/home')) return Promise.resolve(json(data));
        if (url.includes('connections/alerts')) return Promise.resolve(json({ data: [] }));
        return Promise.resolve(json({}));
    });
    vi.stubGlobal('fetch', fetchMock);
    return calls;
}

function wrap(node: ReactNode, platformAdmin = false, extra: string[] = []) {
    const ws = { ...workspace, abilities: [...workspace.abilities, ...extra] } as typeof workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const who = platformAdmin ? { ...me, user: { ...me.user, is_platform_admin: true } } : me;
    return (
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter initialEntries={['/w/ws_1']}>
                    <WorkspaceContext.Provider value={{ workspace: ws, me: who }}>
                        {node}
                        <Toaster />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>
    );
}

describe('lógica del Inicio de conversaciones', () => {
    it('decide qué va primero, qué se muestra y cómo se reparten las cifras', () => {
        expect(conversationsMode(null)).toBe('hidden');
        expect(conversationsMode({ available: false })).toBe('connect');
        expect(conversationsMode({ available: true })).toBe('live');

        expect(awayHasNews(null)).toBe(false);
        expect(awayHasNews({ from: 'x', attended: 0, resolved_alone: 0, sales: { total: '0', orders: 0 }, waiting: 0, new_chats: 0 })).toBe(false);
        expect(awayHasNews({ from: 'x', attended: 0, resolved_alone: 0, sales: { total: '0', orders: 0 }, waiting: 1, new_chats: 0 })).toBe(true);

        expect(agentNeedRows({ questions: 2, proposals: 0, lessons: 1, gaps: 0, total: 3 })).toEqual([
            { key: 'questions', count: 2, to: 'bandeja/agente?seccion=revisar&parte=preguntas' },
            { key: 'lessons', count: 1, to: 'bandeja/agente?seccion=revisar&parte=reglas' },
        ]);
        expect(agentNeedRows({ questions: 0, proposals: 0, lessons: 0, gaps: 0, total: 0 })).toEqual([]);

        expect(firstWeekOpen({ steps: [], completed: 3, total: 3 })).toBe(false);
        expect(firstWeekOpen({ steps: [], completed: 1, total: 3 })).toBe(true);

        expect(funnelSteps({ chats: 100, attended: 50, resolved_alone: 0, bought: 1, revenue: '0' }).map((s) => s.pct)).toEqual([100, 50, 0, 4]);
        expect(savedTime(135)).toEqual({ hours: 2, minutes: 15 });
        expect(salesSplit({ ai: { revenue: '600', orders: 1 }, team: { revenue: '300', orders: 1 }, leads: { revenue: '100', orders: 1 } })).toEqual({
            ai: 60,
            team: 30,
            leads: 10,
        });
        expect(salesSplit({ ai: { revenue: '0', orders: 0 }, team: { revenue: '0', orders: 0 }, leads: { revenue: '0', orders: 0 } })).toBeNull();
        // Las partes siempre suman 100 y una en $ 0 queda en 0 (0,5% y 99,5% redondeaban a 101).
        expect(salesSplit({ ai: { revenue: '1', orders: 1 }, team: { revenue: '199', orders: 1 }, leads: { revenue: '0', orders: 0 } })).toEqual({
            ai: 1,
            team: 99,
            leads: 0,
        });
    });
});

describe('el Inicio en el celular (0.29.0, R5)', () => {
    it('la franja dice lo vendido por los chats, cuántos esperan y abre el que más espera', () => {
        const conv = conversations();
        expect(mobileStrip(conv, true)).toEqual({ sold: '1500000.00', waiting: 4, next: conv.waiting.top[0] });
        // Sin permiso de la bandeja no hay «Atender»; sin ventas, nada de «$0».
        expect(mobileStrip(conv, false).next).toBeNull();
        const quiet = conversations({ waiting: { count: 0, oldest_since: null, top: [] }, sales: { ...conv.sales, total: '0.00', orders: 0 } });
        expect(mobileStrip(quiet, true)).toEqual({ sold: null, waiting: 0, next: null });
        expect(compactMoney('2190000.00', 'COP', 'es-CO')).toBe('$2,19\u00a0M');
        expect(compactMoney(850000, 'COP', 'es-CO')).toMatch(/^\$850/);
    });

    it('los que esperan se dicen una vez: «Para hoy» y «Mientras no estabas» no los repiten', () => {
        const reply = { kind: 'reply_conversations', key: 'reply', group: 'conversations', title: 'Responde 4 chats', why: '', action: 'Responder', to: 'bandeja', priority: 85, strategy: null } as const;
        expect(visibleToday([reply], true)).toEqual([]);
        expect(visibleToday([reply], false)).toEqual([reply]);
        const away = { from: 'x', attended: 0, resolved_alone: 0, sales: { total: '0', orders: 0 }, waiting: 2, new_chats: 0 };
        expect(awayHasNews(away, false)).toBe(false);
        expect(awayHasNews(away)).toBe(true);
    });

    it('lo que ya dice un aviso o «Mientras dormías» no se repite más abajo (0.59.0)', () => {
        const agent = { kind: 'strategy_attention', key: 'strategy_attention:ai_sales', group: 'strategy', title: 'Revisa el agente', why: '', action: 'Revisar', to: 'estrategias/ai_sales', priority: 95, strategy: null, problem: 'ai_unavailable' } as const;
        const channel = { ...agent, key: 'strategy_attention:abandoned_cart', problem: 'channel_down' } as const;
        // Con el aviso rojo de la IA arriba, la estrategia del agente no dice lo mismo; otro problema sí sale.
        expect(visibleToday([agent, channel], false, [{ key: 'ai_off' }])).toEqual([channel]);
        expect(visibleToday([agent, channel], false, [{ key: 'ai_budget' }])).toEqual([channel]);
        expect(visibleToday([agent, channel], false, [{ key: 'ai_own_error' }])).toEqual([channel]);
        expect(visibleToday([agent, channel], false, [{ key: 'whatsapp_down' }])).toEqual([agent, channel]);
        const night = { from: 'a', to: 'b', attended: 6, resolved_alone: 3, sales: { total: '0', orders: 0 }, minutes_saved: 3 };
        const away = { from: 'x', attended: 6, resolved_alone: 3, sales: { total: '0', orders: 0 }, waiting: 0, new_chats: 0 };
        // Las mismas cifras de la noche: una sola franja. Con algo más (un chat nuevo, una venta), las dos.
        expect(awayHasNews(away, false, night)).toBe(false);
        expect(awayHasNews(away, false, null)).toBe(true);
        expect(awayHasNews({ ...away, new_chats: 2 }, false, night)).toBe(true);
        expect(awayHasNews({ ...away, attended: 9 }, false, night)).toBe(true);
        expect(awayHasNews({ ...away, waiting: 1 }, true, night)).toBe(true);
    });

    it('arriba va la franja en lugar del saludo, con «Atender» al chat que más espera', async () => {
        server(home());
        render(wrap(<HomePage />));

        const strip = await screen.findByRole('region', { name: /, Ana$/ });
        expect(strip).toHaveTextContent(/\$1,5\s?M.*vendidos por chats este mes · 4 esperan/);
        expect(within(strip).getByRole('link', { name: 'Atender el chat de Laura Pérez, el que más espera' })).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_1');
        // El saludo y sus dos botones quedan para el escritorio.
        const header = screen.getAllByRole('heading', { level: 1 }).find((h) => !strip.contains(h));
        expect(header?.closest('header')).toHaveClass('igr:max-lg:hidden');
        // «Mientras no estabas» ya no dice cuántos esperan: lo dice el bloque de conversaciones.
        const away = screen.getByRole('heading', { name: /^Mientras no estabas/ }).closest('section');
        expect(away).not.toHaveTextContent('espera a una persona');
        // El conteo del bloque de conversaciones queda en el escritorio; en el celular lo dice la franja.
        expect(screen.getByText('chats esperan a una persona').closest('p')).toHaveClass('igr:max-lg:hidden');
    });

    it('sin nada hoy, una frase en lugar de ceros sueltos', async () => {
        server(home({ conversations: conversations({ today: { attended: 0, resolved_alone: 0, replies: 0 } }) }));
        render(wrap(<HomePage />));

        expect(await screen.findByText(/Hoy la IA todavía no atendió chats/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Ver los chats que atendió la IA hoy/ })).toBeNull();
    });
});

describe('el Inicio (enfoque v3 §4)', () => {
    it('pone primero lo que frena ventas y las conversaciones, con «Atender» y las ventas desde conversaciones', async () => {
        server(home());
        render(wrap(<HomePage />));

        await screen.findByRole('heading', { name: 'Tus conversaciones hoy' });
        expect(screen.getByRole('alert')).toHaveTextContent('Meta rechazó 2 plantillas de WhatsApp');
        expect(screen.getByRole('heading', { name: /^Mientras no estabas/ })).toBeInTheDocument();

        // El orden: conversaciones, «Tu dinero del mes», tus chats y después «Para hoy».
        const headings = screen.getAllByRole('heading', { level: 2 }).map((h) => h.textContent);
        const at = (name: string) => headings.indexOf(name);
        expect(at('Tus conversaciones hoy')).toBeGreaterThan(-1);
        expect(at('Tus conversaciones hoy')).toBeLessThan(at('Tus chats este mes'));
        expect(at('Tus chats este mes')).toBeLessThan(at('Para hoy'));
        const eyebrow = screen.getByText('Tu dinero del mes');
        expect(eyebrow.compareDocumentPosition(screen.getByRole('heading', { name: 'Tus chats este mes' })) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
        expect(headings).toContain('Tu agente necesita');
        expect(headings).toContain('La primera semana de tu agente');

        // Quién espera, con «Atender» al chat (la que pasó la IA va marcada).
        expect(screen.getByRole('link', { name: 'Atender: Laura Pérez' })).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_1');
        // El chat de la web se nombra como en la bandeja, no con la clave técnica «web».
        expect(screen.getByText(/^Chat de la web/)).toBeTruthy();
        expect(screen.getByText('Te la pasó la IA')).toBeInTheDocument();

        // «Tu dinero del mes» en sus partes (0.29.0, R2): los chats con la IA y el equipo debajo, las automatizaciones y
        // lo demás; sin campañas que vendieran, no aparecen. Cada cifra abre sus ventas.
        expect(screen.getAllByText('Desde tus chats').length).toBeGreaterThan(0);
        expect(screen.getAllByRole('button', { name: /\$\s?1\.500\.000.*Ver las ventas desde conversaciones/ }).length).toBeGreaterThan(0);
        expect(screen.getAllByRole('button', { name: /\$\s?900\.000.*Ver las ventas que cerró la IA/ }).length).toBeGreaterThan(0);
        expect(screen.getAllByText('Automatizaciones').length).toBeGreaterThan(0);
        expect(screen.queryByText('Campañas')).toBeNull();
        expect(screen.getByRole('button', { name: /\$\s?2\.000\.000.*Ver todo el dinero generado este mes/ })).toBeInTheDocument();

        // «Tus chats este mes» no repite el dinero: cuántas ventas, la comparación con el mismo tramo del mes anterior
        // (0.26.1) y el tiempo ahorrado con su supuesto.
        expect(screen.getByRole('heading', { name: 'Tus chats este mes' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /6 ventas desde tus chats/ })).toBeInTheDocument();
        expect(screen.getByText(/el 25% de tus ventas del mes/)).toBeInTheDocument();
        expect(screen.getByText(/50% vs\. 1–10 nov\./)).toBeInTheDocument();
        expect(screen.getByText('4 h 30 min')).toBeInTheDocument();
        expect(screen.getByText(/135 respuestas de la IA este mes, a 2 min cada una: lo que tarda tu equipo en responder.*48 respuestas/)).toBeInTheDocument();

        // «Tu agente necesita» lleva a cada parte de «Por revisar».
        expect(screen.getByRole('link', { name: '2 preguntas para ti' })).toHaveAttribute('href', '/w/ws_1/bandeja/agente?seccion=revisar&parte=preguntas');
    });

    it('sin IA el agente prendido no «atiende al instante» y el aviso dice el motivo con su acción solo a quien la resuelve (0.26.1)', async () => {
        const noAi = home({
            conversations: conversations({ agent: { enabled: true, mode: 'auto', on: true, when: 'always', ai_unavailable: 'disabled' } }),
            alerts: [{ key: 'ai_off', to: 'plataforma?pestana=ajustes&seccion=ai' }],
        });
        server(noAi);
        render(wrap(<HomePage />));

        await screen.findByRole('heading', { name: 'Tus conversaciones hoy' });
        expect(screen.getByText('Tu agente con IA está prendido, pero no puede responder: tu equipo responde todo.')).toBeInTheDocument();
        expect(screen.queryByText(/atiende al instante/)).toBeNull();
        const alert = screen.getByRole('alert');
        expect(alert).toHaveTextContent('Tu agente con IA no puede responder');
        expect(alert).toHaveTextContent('Pídele al administrador de la plataforma que la active.');
        expect(alert.textContent).not.toMatch(/Anthropic|clave/);
        expect(within(alert).queryByRole('link')).toBeNull();
        cleanup();

        // El administrador de la plataforma ve qué pasa y el botón a sus ajustes.
        server(noAi);
        render(wrap(<HomePage />, true));
        const admin = await screen.findByRole('alert');
        expect(admin).toHaveTextContent('La IA de la plataforma está apagada o le falta su clave.');
        expect(within(admin).getByRole('link', { name: 'Ir a Plataforma → Ajustes → IA' })).toHaveAttribute('href', '/w/ws_1/plataforma?pestana=ajustes&seccion=ai');
    });

    it('si falta la clave de IA, Inicio ofrece conectar la del negocio a quien lo administra (0.81.0)', async () => {
        server(home({ conversations: conversations({ agent: { enabled: true, mode: 'auto', on: true, when: 'always', ai_unavailable: 'own_key' } }), alerts: [{ key: 'ai_own_key', to: 'ia' }] }));
        render(wrap(<HomePage />, false, ['manageWorkspace']));
        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent('Falta conectar una clave de IA');
        expect(alert).not.toHaveTextContent('pídeselo');
        expect(within(alert).getByRole('link', { name: 'Conectar mi clave de IA' })).toHaveAttribute('href', '/w/ws_1/ia');
        cleanup();

        // A quien no administra el negocio le dice a quién pedírselo, sin un botón que no puede usar.
        render(wrap(<HomePage />));
        const asked = await screen.findByRole('alert');
        expect(asked).toHaveTextContent('Lo hace el dueño o un administrador de tu negocio');
        expect(within(asked).queryByRole('link')).toBeNull();
    });

    it('cada cifra abre sus chats en una hoja lateral', async () => {
        const user = userEvent.setup();
        const calls = server(home());
        render(wrap(<HomePage />));

        await user.click(await screen.findByRole('button', { name: /Ver los chats que atendió la IA hoy/ }));
        const sheet = await screen.findByRole('dialog', { name: 'Chats que atendió la IA' });
        expect(calls.some((c) => c.url.includes('/home/detail?metric=attended&period=today'))).toBe(true);
        expect(await within(sheet).findByRole('link', { name: /Pedro Lara/ })).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_9');
    });

    it('«Ventas» de «Tu negocio» se abre y dice de qué está hecha: pedidos y cobros por enlace (0.76.0)', async () => {
        const user = userEvent.setup();
        const calls = server(
            home({
                kpis: {
                    ...home().kpis,
                    applicable: ['revenue'],
                    definitions: { revenue: { label: 'Ventas', help: 'Todo lo que te pagaron este mes.', unit: 'money' } },
                    metrics: { revenue: { value: 380000, previous: 250000, change_pct: 52 } },
                },
            }),
        );
        render(wrap(<HomePage />));

        await user.click(await screen.findByRole('button', { name: /380\.000.*Ver de qué están hechas tus ventas del mes/ }));
        const sheet = await screen.findByRole('dialog', { name: 'Tus ventas' });
        expect(calls.some((c) => c.url.includes('/home/detail?metric=sales&period=month'))).toBe(true);
        expect((await within(sheet).findByText('2 pedidos')).closest('div')).toHaveTextContent('300.000');
        expect(within(sheet).getByText('1 cobro por enlace').closest('div')).toHaveTextContent('80.000');
        expect(within(sheet).getByText('Directa')).toBeInTheDocument();
    });

    it('sin la bandeja la cifra de chats no se abre, pero la de ventas sí', async () => {
        server(home({ can: { open_chats: false, open_sales: true, see_names: false, manage_agent: false } }));
        render(wrap(<HomePage />));

        await screen.findByRole('heading', { name: 'Tus conversaciones hoy' });
        expect(screen.queryByRole('button', { name: /Ver los chats que atendió la IA hoy/ })).toBeNull();
        expect(screen.getAllByRole('button', { name: /Ver las ventas que cerró la IA/ }).length).toBeGreaterThan(0);
        expect(screen.queryByRole('link', { name: /Atender/ })).toBeNull();
        expect(screen.queryByRole('heading', { name: 'Tu agente necesita' })).toBeNull();
    });

    it('sin un canal de conversación invita a conectar WhatsApp primero', async () => {
        server(home({ conversations: conversations({ available: false }), alerts: [], away: null }));
        render(wrap(<HomePage />));

        expect(await screen.findByRole('heading', { name: 'Conecta tu WhatsApp para que tu agente empiece a atender' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Conectar WhatsApp/ })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=whatsapp');
        expect(screen.queryByRole('heading', { name: 'Tus conversaciones hoy' })).toBeNull();
    });

    it('descarta una sugerencia de «Para hoy» con su motivo y la devuelve con «Deshacer»', async () => {
        const user = userEvent.setup();
        const calls = server(home());
        render(wrap(<HomePage />));

        await user.click(await screen.findByRole('button', { name: 'Descartar «Tus clientes de Medellín compran menos»' }));
        await user.click(await screen.findByRole('menuitem', { name: 'No aplica a mi negocio' }));
        await waitFor(() => expect(screen.queryByText('Tus clientes de Medellín compran menos')).toBeNull());
        const post = calls.find((c) => c.url.includes('/home/today/dismiss') && c.method === 'POST');
        expect(post?.body).toEqual({ key: 'insight:ins_1', reason: 'not_relevant' });

        await user.click(await screen.findByRole('button', { name: 'Deshacer' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'DELETE' && c.url.includes('/home/today/dismiss?key=insight%3Ains_1'))).toBe(true));
    });
});

describe('«Mientras dormías» y el tiempo ahorrado (0.33.0, R10)', () => {
    const night = { from: '2026-12-10T23:00:00Z', to: '2026-12-11T13:00:00Z', attended: 6, resolved_alone: 4, sales: { total: '250000.00', orders: 2 }, minutes_saved: 75 };

    it('solo aparece si la IA atendió o vendió algo fuera de horario', () => {
        expect(nightHasNews(null)).toBe(false);
        expect(nightHasNews({ ...night, attended: 0, resolved_alone: 0, sales: { total: '0', orders: 0 } })).toBe(false);
        expect(nightHasNews({ ...night, attended: 0, resolved_alone: 0 })).toBe(true);
    });

    it('dice lo que atendió, resolvió y vendió la IA fuera de horario, con el tiempo ahorrado; cada cifra abre su tramo', async () => {
        server(home({ night }));
        render(wrap(<HomePage />));

        const card = (await screen.findByRole('heading', { name: /^Mientras dormías/ })).closest('section') as HTMLElement;
        expect(card).toHaveTextContent(/fuera de tu horario, de .* a /);
        expect(within(card).getByRole('button', { name: /6.*Ver los chats que atendió la IA fuera de tu horario/ })).toBeInTheDocument();
        expect(within(card).getByRole('button', { name: /4.*Ver los chats que la IA resolvió sola fuera de tu horario/ })).toBeInTheDocument();
        expect(within(card).getByRole('button', { name: /\$\s?250\.000.*Ver las ventas que cerró la IA fuera de tu horario/ })).toBeInTheDocument();
        expect(card).toHaveTextContent('1 h 15 min');
        expect(card).toHaveTextContent('ahorrados a tu equipo');
        // Va antes de «Mientras no estabas».
        const away = screen.getByRole('heading', { name: /^Mientras no estabas/ });
        expect(card.compareDocumentPosition(away) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });

    it('sin respuestas del equipo para medir, el tiempo ahorrado dice que es un supuesto', async () => {
        server(home({ conversations: conversations({ time_saved: { minutes: 135, replies: 135, minutes_per_reply: 1, measured: false, samples: 3 } }) }));
        render(wrap(<HomePage />));

        expect(await screen.findByText(/135 respuestas de la IA este mes, a 1 min cada una: un supuesto/)).toBeInTheDocument();
    });
});

describe('sin ceros sueltos en el Inicio (0.33.0, R13)', () => {
    it('el embudo no se arma sin chats y, si la IA no atendió ninguno, va de los chats a las ventas', () => {
        expect(funnelSteps({ chats: 0, attended: 0, resolved_alone: 0, bought: 0, revenue: '0' })).toEqual([]);
        expect(funnelSteps({ chats: 40, attended: 0, resolved_alone: 0, bought: 3, revenue: '0' }).map((s) => s.key)).toEqual(['chats', 'bought']);
        expect(funnelSteps({ chats: 40, attended: 10, resolved_alone: 0, bought: 3, revenue: '0' }).map((s) => s.key)).toEqual(['chats', 'attended', 'resolved_alone', 'bought']);
    });

    it('sin chats ni respuestas de la IA, frases en lugar de «0» y «0 min»', async () => {
        server(
            home({
                conversations: conversations({
                    funnel: { chats: 0, attended: 0, resolved_alone: 0, bought: 0, revenue: '0.00' },
                    time_saved: { minutes: 0, replies: 0, minutes_per_reply: 2, measured: false, samples: 0 },
                }),
            }),
        );
        render(wrap(<HomePage />));

        expect(await screen.findByText(/Todavía nadie te escribió este mes/)).toBeInTheDocument();
        expect(screen.getByText(/Cuando la IA responda chats, aquí verás el tiempo/)).toBeInTheDocument();
        expect(screen.queryByText('0 min')).toBeNull();
        expect(screen.queryByText('Te escribieron')).toBeNull();
    });
});
