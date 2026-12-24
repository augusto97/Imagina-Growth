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
import { compactMoney } from '@/lib/format';
import { agentNeedRows, awayHasNews, conversationsMode, firstWeekOpen, funnelSteps, mobileStrip, nightHasNews, salesSplit, savedTime } from './api';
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
            { id: 'cnv_1', name: 'Laura Pérez', channel: 'whatsapp', since: '2026-12-06T13:00:00Z', handoff: true, last: { text: '¿Me cambian la talla?', type: 'text' } },
            { id: 'cnv_2', name: 'Carlos Ruiz', channel: 'whatsapp', since: '2026-12-06T14:00:00Z', handoff: false, last: { text: null, type: 'image' } },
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

/** Un `fetch` que responde por URL y anota cada llamada. `down`: el Inicio responde 502 (una actualización, mala señal). */
function server(data: Home, down: () => boolean = () => false, connectionAlerts: unknown[] = []) {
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
                    total: 2,
                    rows: [
                        { id: 'cnv_8', name: 'Rosa Díaz', channel: 'whatsapp', status: 'open', handoff: false, asks: true, at: '2026-12-06T14:00:00Z', waiting_since: null },
                        { id: 'cnv_9', name: 'Pedro Lara', channel: 'whatsapp', status: 'open', handoff: false, at: '2026-12-06T14:00:00Z', waiting_since: null },
                    ],
                }),
            );
        }
        if (url.includes('/home/today/dismiss')) return Promise.resolve(json({ key: 'insight:ins_1', until: '2027-01-05T00:00:00Z' }));
        if (url.includes('/home')) return Promise.resolve(down() ? json({ message: 'Bad Gateway' }, 502) : json(data));
        if (url.includes('connections/alerts')) return Promise.resolve(json({ data: connectionAlerts }));
        return Promise.resolve(json({}));
    });
    vi.stubGlobal('fetch', fetchMock);
    return calls;
}

const newClient = () => new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });

function wrap(node: ReactNode, platformAdmin = false, extra: string[] = [], client = newClient()) {
    const ws = { ...workspace, abilities: [...workspace.abilities, ...extra] } as typeof workspace;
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
        // Una acción con fallas (0.87.0) va primero y lleva a las acciones, no a «Por revisar».
        expect(agentNeedRows({ actions: 1, questions: 2, proposals: 0, lessons: 0, gaps: 0, total: 3 })).toEqual([
            { key: 'actions', count: 1, to: 'bandeja/agente?seccion=atiende&parte=acciones' },
            { key: 'questions', count: 2, to: 'bandeja/agente?seccion=revisar&parte=preguntas' },
        ]);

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

    it('los que esperan se dicen una vez: «Mientras no estabas» no los repite', () => {
        const away = { from: 'x', attended: 0, resolved_alone: 0, sales: { total: '0', orders: 0 }, waiting: 2, new_chats: 0 };
        expect(awayHasNews(away, false)).toBe(false);
        expect(awayHasNews(away)).toBe(true);
    });

    it('lo que ya dice «Mientras dormías» no se repite más abajo (0.59.0)', () => {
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
        const quiet = { today: { attended: 0, resolved_alone: 0, replies: 0 } };
        server(home({ conversations: conversations({ ...quiet, waiting: { count: 0, oldest_since: null, top: [] } }) }));
        render(wrap(<HomePage />));

        expect(await screen.findByText(/Hoy la IA todavía no atendió chats/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Ver los chats que atendió la IA hoy/ })).toBeNull();
        cleanup();

        // Con alguien esperando, lo que importa es quién espera: la frase del día en cero sobra (0.84.0).
        server(home({ conversations: conversations(quiet) }));
        render(wrap(<HomePage />));
        await screen.findByRole('link', { name: 'Atender: Laura Pérez' });
        expect(screen.queryByText(/Hoy la IA todavía no atendió chats/)).toBeNull();
    });

    it('el orden en el celular: quién espera, «Para hoy», el dinero, los chats juntos y lo demás (0.84.0)', async () => {
        server(home({ night: { from: '2026-12-10T23:00:00Z', to: '2026-12-11T13:00:00Z', attended: 6, resolved_alone: 4, sales: { total: '0', orders: 0 }, minutes_saved: 75 } }));
        render(wrap(<HomePage />));
        await screen.findByRole('heading', { name: 'Tus conversaciones hoy' });
        // Cada bloque lleva su lugar en el celular (`max-lg:order-N`): se ordenan como los ve la persona.
        const place = (el: HTMLElement) => Number(/max-lg:order-(\d+)/.exec(el.closest('[class*="max-lg:order-"]')?.className ?? '')?.[1] ?? NaN);
        const heading = (name: RegExp | string) => place(screen.getByRole('heading', { name }));
        expect([
            heading('Tus conversaciones hoy'),
            heading('Para hoy'),
            place(screen.getByText('Generado este mes')),
            heading(/^Mientras dormías/),
            heading(/^Mientras no estabas/),
            heading('Tus chats este mes'),
            heading('Tu agente necesita'),
            heading('La primera semana de tu agente'),
            heading('Tus estrategias'),
        ]).toEqual([1, 2, 3, 4, 4, 5, 6, 6, 7]);
    });

    it('lo que frena el negocio va arriba: un sitio que no manda datos o un canal caído; lo que solo avisa queda al final (0.84.0)', async () => {
        const cause = { key: 'no_events', severity: 'error', params: {} };
        server(
            home({
                alerts: [{ key: 'whatsapp_down', to: 'canales' }],
                health: [
                    { site_id: 'st_1', host: 'tienda.co', state: 'no_data', causes: [cause] },
                    { site_id: 'st_2', host: 'mayoristas.co', state: 'lagging', causes: [cause] },
                ],
            }),
            () => false,
            [
                { kind: 'channel', id: 'ch_1', provider: 'meta_whatsapp', subject: 'whatsapp', state: 'disconnected', name: '+57 300 123 4567', expires_at: null, message: 'Meta dejó de compartir la cuenta.' },
                { kind: 'connection', id: 'con_2', provider: 'google', subject: 'workspace', state: 'expires_7d', name: 'Google', expires_at: '2026-12-20T00:00:00Z', message: null },
            ],
        );
        render(wrap(<HomePage />, false, ['manageWorkspace']));
        const chats = await screen.findByRole('heading', { name: 'Tus conversaciones hoy' });
        const before = (el: HTMLElement) => (el.compareDocumentPosition(chats) & Node.DOCUMENT_POSITION_FOLLOWING) !== 0;
        expect(before(await screen.findByText(/\+57 300 123 4567/))).toBe(true);
        expect(before(screen.getByText(/^Google vence el/))).toBe(false);
        expect(before(screen.getByText('No están llegando datos de tienda.co'))).toBe(true);
        expect(before(screen.getByText('mayoristas.co está enviando datos con retraso'))).toBe(false);
        // El número caído se dice una vez: el aviso de la conexión ya dice cuál es y por qué.
        expect(screen.queryByText('Tu WhatsApp está desconectado')).toBeNull();
        // Todo lo que hay que arreglar va en una sola tarjeta, con la misma fila y su botón cada uno.
        const now = screen.getByRole('region', { name: 'Lo que hay que arreglar ahora' });
        expect(within(now).getAllByRole('alert')).toHaveLength(1);
        expect(within(now).getAllByRole('listitem')).toHaveLength(2);
        expect(within(now).getByRole('link', { name: 'Reconectar' })).toHaveAttribute('href', '/w/ws_1/conexiones?tarjeta=whatsapp');
        expect(within(now).getByRole('link', { name: 'Ver qué hacer' })).toHaveAttribute('href', '/w/ws_1/sitios/st_1');
    });

    it('con muchos avisos se ven los primeros y un botón trae el resto (0.84.0)', async () => {
        const down = (n: number) => ({ kind: 'channel', id: `ch_${n}`, provider: 'meta_whatsapp', subject: 'whatsapp', state: 'disconnected', name: `Número ${n}`, expires_at: null, message: null });
        server(home({ alerts: [] }), () => false, [1, 2, 3, 4, 5].map(down));
        render(wrap(<HomePage />, false, ['manageWorkspace']));
        const now = await screen.findByRole('region', { name: 'Lo que hay que arreglar ahora' });
        expect(within(now).getAllByRole('listitem')).toHaveLength(3);
        await userEvent.click(within(now).getByRole('button', { name: 'Ver 2 avisos más' }));
        expect(within(now).getAllByRole('listitem')).toHaveLength(5);
        expect(within(now).queryByRole('button', { name: /avisos más/ })).toBeNull();
    });
});

describe('el Inicio (enfoque v3 §4)', () => {
    it('pone primero lo que frena ventas y las conversaciones, con «Atender» y las ventas por tus chats', async () => {
        server(home());
        render(wrap(<HomePage />));

        await screen.findByRole('heading', { name: 'Tus conversaciones hoy' });
        expect(screen.getByRole('alert')).toHaveTextContent('Meta rechazó 2 plantillas de WhatsApp');
        expect(screen.getByRole('heading', { name: /^Mientras no estabas/ })).toBeInTheDocument();

        const headings = screen.getAllByRole('heading', { level: 2 }).map((h) => h.textContent);
        const at = (name: string) => headings.indexOf(name);
        expect(at('Tus conversaciones hoy')).toBeGreaterThan(-1);
        expect(headings).toContain('Tu agente necesita');
        expect(headings).toContain('La primera semana de tu agente');
        // «Para hoy» es lo primero de su columna (0.84.0): antes iba debajo de «Tu agente necesita» y «La primera semana».
        expect(at('Para hoy')).toBeLessThan(at('Tu agente necesita'));
        expect(at('Tu agente necesita')).toBeLessThan(at('La primera semana de tu agente'));

        // Quién espera, con «Atender» al chat (la que pasó la IA va marcada).
        expect(screen.getByRole('link', { name: 'Atender: Laura Pérez' })).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_1');
        // El chat de la web se nombra como en la bandeja, no con la clave técnica «web».
        expect(screen.getByText(/^Chat de la web/)).toBeTruthy();
        expect(screen.getByText('Te la pasó la IA')).toBeInTheDocument();
        // Y lo último que escribió, para saber qué quiere sin abrir el chat (0.84.0); sin ese dato, la fila sigue igual.
        expect(screen.getByText('«¿Me cambian la talla?»')).toBeInTheDocument();
        expect(screen.getByText('Mandó una foto')).toBeInTheDocument();

        // «Generado este mes» en sus partes (0.29.0, R2): los chats con la IA y el equipo debajo, las automatizaciones y
        // lo demás; sin campañas que vendieran, no aparecen. Cada cifra abre sus ventas.
        expect(screen.getAllByText('Por tus chats').length).toBeGreaterThan(0);
        expect(screen.getAllByRole('button', { name: /\$\s?1\.500\.000.*Ver las ventas por tus chats/ }).length).toBeGreaterThan(0);
        expect(screen.getAllByRole('button', { name: /\$\s?900\.000.*Ver las ventas que cerró la IA/ }).length).toBeGreaterThan(0);
        expect(screen.getAllByText('Automatizaciones').length).toBeGreaterThan(0);
        expect(screen.queryByText('Campañas')).toBeNull();
        expect(screen.getByRole('button', { name: /\$\s?2\.000\.000.*Ver todo lo generado este mes/ })).toBeInTheDocument();

        // «Tus chats este mes» no repite el dinero: cuántas ventas, la comparación con el mismo tramo del mes anterior
        // (0.26.1) y el tiempo ahorrado con su supuesto.
        expect(screen.getByRole('heading', { name: 'Tus chats este mes' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /6 ventas por tus chats/ })).toBeInTheDocument();
        expect(screen.getByText(/el 25% de tus ventas del mes/)).toBeInTheDocument();
        expect(screen.getByText(/50% vs\. 1–10 nov\./)).toBeInTheDocument();
        expect(screen.getByText('4 h 30 min')).toBeInTheDocument();
        expect(screen.getByText(/135 respuestas de la IA este mes, a 2 min cada una: lo que tarda tu equipo en responder.*48 respuestas/)).toBeInTheDocument();

        // «Tu agente necesita» lleva a cada parte de «Por revisar».
        expect(screen.getByRole('link', { name: '2 preguntas para ti' })).toHaveAttribute('href', '/w/ws_1/bandeja/agente?seccion=revisar&parte=preguntas');
    });

    it('si lo que espera es una pregunta de la IA, lo dice y «Responder» deja el cursor en la respuesta (0.87.0)', async () => {
        const base = conversations();
        const [laura, ...others] = base.waiting.top.map((c) => ({ ...c, handoff: false }));
        server(home({ conversations: { ...base, waiting: { ...base.waiting, questions: 1, top: laura ? [{ ...laura, asks: true }, ...others] : [] } } }));
        const some = render(wrap(<HomePage />));
        expect(await screen.findByText('· en 1 la IA te pregunta algo')).toBeInTheDocument();
        expect(screen.getByText('La IA te pregunta')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Responder: Laura Pérez' })).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_1?accion=contestar');
        expect(screen.getByRole('link', { name: 'Atender: Carlos Ruiz' })).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_2');
        // En el celular, el botón de la franja abre el mismo chat igual.
        const strip = screen.getByRole('link', { name: 'Responderle a la IA en el chat de Laura Pérez' });
        expect(strip).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_1?accion=contestar');
        expect(strip).toHaveTextContent('Responder');
        some.unmount();

        // Si todos son preguntas, se dice una vez.
        server(home({ conversations: { ...base, waiting: { ...base.waiting, count: 1, questions: 1, top: laura ? [{ ...laura, asks: true }] : [] } } }));
        render(wrap(<HomePage />));
        expect(await screen.findByText('· la IA te pregunta algo')).toBeInTheDocument();
        expect(screen.queryByText('La IA te pregunta')).toBeNull();
    });

    it('quien no ve los contactos sabe cuántos esperan y desde cuándo, sin nombres (0.84.0)', async () => {
        const base = conversations();
        server(home({ conversations: { ...base, waiting: { ...base.waiting, top: [] } } }));
        render(wrap(<HomePage />));

        await screen.findByRole('heading', { name: 'Tus conversaciones hoy' });
        expect(screen.getByText('chats esperan a una persona')).toBeInTheDocument();
        expect(screen.getByText(/^Quien más lleva esperando escribió /)).toBeInTheDocument();
        expect(screen.queryByText('Laura Pérez')).toBeNull();
        expect(screen.queryByRole('link', { name: /^Atender:/ })).toBeNull();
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
        // Donde la IA pregunta algo lo dice, y el cursor queda en la respuesta (0.87.0).
        expect(within(sheet).getByRole('link', { name: /Rosa Díaz.*La IA te pregunta/ })).toHaveAttribute('href', '/w/ws_1/bandeja/cnv_8?accion=contestar');
    });

    it('«Ventas» de «Tu negocio» se abre y dice de qué está hecha: pedidos y cobros (0.76.0)', async () => {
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
        expect(within(sheet).getByText('1 cobro').closest('div')).toHaveTextContent('80.000');
        expect(within(sheet).getByText('Directa')).toBeInTheDocument();
    });

    it('una tasa se compara en puntos, con la misma cifra que Resultados, no en porcentaje de un porcentaje (0.84.0, R36)', async () => {
        server(
            home({
                kpis: {
                    ...home().kpis,
                    kind: 'services',
                    applicable: ['close_rate', 'leads'],
                    definitions: {
                        close_rate: { label: 'Tasa de cierre', help: 'Ganados entre los que cerraron.', unit: 'percent' },
                        leads: { label: 'Contactos nuevos', help: 'Los que llegaron.', unit: 'count' },
                    },
                    metrics: { close_rate: { value: 33.3, previous: 57.1, change_pct: -41.7 }, leads: { value: 30, previous: 40, change_pct: -25 } },
                },
            }),
        );
        render(wrap(<HomePage />));

        expect(await screen.findByText('−23,8 puntos')).toBeInTheDocument();
        expect(screen.getByText(/^33,3\s?%$/)).toBeInTheDocument();
        expect(screen.queryByText(/42/)).toBeNull();
        expect(screen.getByText(/^−25\s?%$/)).toBeInTheDocument();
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

describe('una actualización que falla no borra el Inicio (0.84.0)', () => {
    it('con los datos en pantalla, se quedan y una línea avisa; al volver la conexión, el aviso se va', async () => {
        let down = false;
        server(home(), () => down);
        const client = newClient();
        render(wrap(<HomePage />, false, [], client));
        await screen.findByRole('heading', { name: 'Tus conversaciones hoy' });

        down = true;
        await client.invalidateQueries();
        expect(await screen.findByText('Sin conexión, reintentando…')).toBeInTheDocument();
        expect(screen.getByText(/^Ves lo de las /)).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Tus conversaciones hoy' })).toBeInTheDocument();
        expect(screen.queryByText('Algo salió mal')).toBeNull();

        down = false;
        await client.invalidateQueries();
        await waitFor(() => expect(screen.queryByText('Sin conexión, reintentando…')).toBeNull());
    });

    it('si nunca llegó nada, el error con «Reintentar»', async () => {
        server(home(), () => true);
        render(wrap(<HomePage />));
        expect(await screen.findByText('Algo salió mal')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Reintentar/ })).toBeInTheDocument();
        expect(screen.queryByText('Sin conexión, reintentando…')).toBeNull();
    });
});

describe('«Cómo va el mes» dice lo mismo que la flecha (0.84.0)', () => {
    it('compara con lo que llevaba el mes pasado a esta hora', async () => {
        const base = home();
        server(
            home({
                money: {
                    ...base.money,
                    total: '300000.00',
                    previous: { total: '200000.00', orders: 2, share_pct: 0, from: '2026-11-01', to: '2026-11-03' },
                    change_pct: 50,
                    daily: { current: [100000, 100000, 100000], previous: [50000, 100000, 550000, 80000], days_in_month: 31 },
                },
            }),
        );
        render(wrap(<HomePage />));
        const sentence = await screen.findByText(/^Vas /);
        expect(sentence).toHaveTextContent(/^Vas \$\s?100\.000 por encima del mes pasado: el día 3 a esta hora llevaba \$\s?200\.000\.$/);
    });
});
