import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { Toaster } from '@/components/ui/toaster';
import { TooltipProvider } from '@/components/ui/tooltip';
import type { BriefPoint } from '@/features/brief/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { homeKeys, useHome } from './api';
import { ForToday } from './ForToday';
import type { Home } from './types';

/* «Para hoy» (0.89.0, docs/diseno/se-mantiene-solo.md §2.1): una sola lista, tres puntos como mucho y cada uno con su botón. */

const workspace = { id: 'ws_1', name: 'Clínica Sonrisa', currency: 'COP', timezone: 'America/Bogota', locale: 'es-CO', role: 'owner', abilities: ['viewDashboards'] } as unknown as Workspace;

const point = (key: string, patch: Partial<BriefPoint> = {}): BriefPoint => ({
    key,
    group: 'insights',
    urgency: 'gain',
    title: `Punto ${key}`,
    why: 'Por qué importa.',
    action: `Arreglar ${key}`,
    fix: { kind: 'link', to: `lugar/${key}` },
    dismissible: true,
    seen: false,
    requested_by: null,
    ...patch,
});

const today = (patch: Partial<Home['today']> = {}): Home['today'] => ({ points: [], more: [], quiet: null, importing: null, ...patch });
const setup = (visible = false) => ({ visible }) as Home['setup'];

function Address() {
    const { pathname, search, hash } = useLocation();
    return <output data-testid="address">{pathname + search + hash}</output>;
}

function Live({ setupOpen }: { setupOpen: boolean }) {
    const home = useHome('ws_1');
    return home.data ? <ForToday home={{ today: home.data.today, setup: setup(setupOpen) }} base="/w/ws_1" /> : null;
}

/** El hub devuelve la lista sin lo que se quitó, con el siguiente punto en su lugar. */
function show(answer: Home['today'], { setupOpen = false, next = answer, fails = false, at = '/w/ws_1' }: { setupOpen?: boolean; next?: Home['today']; fails?: boolean; at?: string } = {}) {
    const calls: { url: string; method: string; body?: unknown }[] = [];
    let current = answer;
    vi.stubGlobal(
        'fetch',
        vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
            const method = init?.method ?? 'GET';
            if (url.includes('csrf-cookie')) return Promise.resolve(new Response(null, { status: 204 }));
            calls.push({ url, method, body: typeof init?.body === 'string' ? JSON.parse(init.body) : undefined });
            const json = (body: unknown, status = 200) => Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
            if (url.includes('/home/today/dismiss')) {
                if (fails) return json({ message: 'Error' }, 500);
                current = method === 'DELETE' ? answer : next;
                const days = { later: 3, done: 30, not_relevant: 90 }[(calls.at(-1)?.body as { reason?: 'later' } | undefined)?.reason ?? 'later'];
                return json({ key: 'x', until: new Date(Date.now() + days * 86_400_000).toISOString() });
            }
            return json({ today: current });
        }),
    );
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter initialEntries={[at]}>
                    <WorkspaceContext.Provider value={{ workspace, me: {} as never }}>
                        <Live setupOpen={setupOpen} />
                        <Address />
                        <Toaster />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return { calls, client, user: userEvent.setup() };
}

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('«Para hoy» en el Inicio', () => {
    it('cada punto dice qué pasa, por qué importa y tiene un botón: el arreglo listo o la pantalla donde se resuelve', async () => {
        show(
            today({
                points: [
                    point('payments_review', { group: 'money', urgency: 'losing', title: '2 pagos por revisar', why: 'Míralos antes de entregar.', action: 'Ver los pagos', fix: { kind: 'link', to: 'cobros?estado=revisar' } }),
                    point('insight:ins_1', { title: '49 clientes valiosos llevan más de lo normal sin comprar', action: 'Dejar lista la campaña', fix: { kind: 'campaign', to: 'hallazgos/ins_1' }, requested_by: 'Marta Ruiz' }),
                    // De un módulo que el panel no conoce: se ve igual.
                    point('otro:1', { group: 'recien_llegado', fix: { kind: 'flow_change', to: 'automatizaciones/flw_1' } }),
                ],
            }),
        );

        expect(await screen.findByRole('heading', { name: 'Para hoy' })).toBeInTheDocument();
        const rows = screen.getAllByRole('listitem');
        expect(rows.map((r) => within(r).getAllByRole('link').length)).toEqual([1, 1, 1]);
        expect(within(rows[0] as HTMLElement).getByText('2 pagos por revisar')).toBeInTheDocument();
        expect(within(rows[0] as HTMLElement).getByText('Míralos antes de entregar.')).toBeInTheDocument();
        const links = rows.map((r) => within(r).getByRole('link'));
        expect(links.map((l) => [l.textContent, l.getAttribute('href')])).toEqual([
            ['Ver los pagos', '/w/ws_1/cobros?estado=revisar'],
            ['Dejar lista la campaña', '/w/ws_1?punto=insight%3Ains_1'],
            ['Arreglar otro:1', '/w/ws_1?punto=otro%3A1'],
        ]);
        // Un solo botón lleno: por ahí se empieza. Y cada uno dice de qué punto es.
        expect(links.map((l) => l.classList.contains('igr:bg-primary'))).toEqual([true, false, false]);
        expect(links[1]).toHaveAccessibleDescription('49 clientes valiosos llevan más de lo normal sin comprar');
        expect(within(rows[1] as HTMLElement).getByText('Marta Ruiz lo dejó para quien administra.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /^Ver los otros/ })).toBeNull();
    });

    it('muestra tres como mucho y «Ver los otros 2» abre el resto', async () => {
        const { user } = show(today({ points: ['a', 'b', 'c'].map((k) => point(k)), more: ['d', 'e'].map((k) => point(k)) }));
        expect(await screen.findAllByRole('listitem')).toHaveLength(3);
        const more = screen.getByRole('button', { name: 'Ver los otros 2' });
        expect(more).toHaveAttribute('aria-expanded', 'false');
        await user.click(more);
        expect(screen.getAllByRole('listitem')).toHaveLength(5);
        await user.click(screen.getByRole('button', { name: 'Ver menos' }));
        expect(screen.getAllByRole('listitem')).toHaveLength(3);
    });

    it('quien toca «Ver los otros 2» en «Pregúntale a la IA» llega a la lista ya abierta, y la puede plegar', async () => {
        const { user } = show(today({ points: ['a', 'b', 'c'].map((k) => point(k)), more: ['d', 'e'].map((k) => point(k)) }), { at: '/w/ws_1#para-hoy' });
        expect(await screen.findAllByRole('listitem')).toHaveLength(5);
        expect(document.getElementById('para-hoy')).toContainElement(screen.getByRole('heading', { name: 'Para hoy' }));
        // El ancla se gasta al llegar: con ella, cerrar un arreglo volvería a bajar la página y a abrir la lista.
        await waitFor(() => expect(screen.getByTestId('address')).toHaveTextContent(/^\/w\/ws_1$/));
        expect(screen.getAllByRole('listitem')).toHaveLength(5);
        await user.click(screen.getByRole('button', { name: 'Ver menos' }));
        expect(screen.getAllByRole('listitem')).toHaveLength(3);
    });

    it('sin nada por arreglar lo dice, con una línea de cómo fue ayer', async () => {
        show(today({ quiet: { date: '2026-12-23', text: 'Ayer la IA atendió 12 chats y resolvió 9 sola.' } }));
        expect(await screen.findByText('Hoy no hay nada por arreglar')).toBeInTheDocument();
        expect(screen.getByText('Ayer la IA atendió 12 chats y resolvió 9 sola.')).toBeInTheDocument();
        expect(screen.queryByRole('listitem')).toBeNull();
        cleanup();

        // Un negocio nuevo no tiene un ayer que contar.
        show(today({ quiet: { date: '2026-12-23', text: '' }, importing: { progress: 45, to: 'sitios/st_1' } }));
        expect(await screen.findByText(/^Cuando algo necesite tu atención/)).toBeInTheDocument();
        expect(screen.getByText(/^Tu historial está llegando: va en el 45\s?%\.$/)).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ver cómo va' })).toHaveAttribute('href', '/w/ws_1/sitios/st_1');
    });

    it('un punto se quita con su motivo, dice cuándo vuelve, entra el que sigue y «Deshacer» lo devuelve', async () => {
        const first = point('insight:ins_1', { title: 'Tus clientes de Medellín compran menos' });
        const { user, calls } = show(today({ points: [first, point('b'), point('c')], more: [point('d')] }), { next: today({ points: [point('b'), point('c'), point('d')] }) });

        await user.click(await screen.findByRole('button', { name: 'Quitar «Tus clientes de Medellín compran menos» de la lista' }));
        expect(screen.getAllByRole('menuitem').map((i) => i.textContent)).toEqual(['Más tarde', 'Ya lo hice', 'No me interesa']);
        await user.click(screen.getByRole('menuitem', { name: 'No me interesa' }));

        await waitFor(() => expect(screen.queryByText('Tus clientes de Medellín compran menos')).toBeNull());
        expect(calls.find((c) => c.method === 'POST')).toMatchObject({ url: '/api/w/ws_1/home/today/dismiss', body: { key: 'insight:ins_1', reason: 'not_relevant' } });
        expect(await screen.findByText('No te lo mostramos por 90 días.')).toBeInTheDocument();
        expect(await screen.findByText('Punto d')).toBeInTheDocument();

        await user.click(screen.getByRole('button', { name: 'Deshacer' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'DELETE' && c.url.includes('/home/today/dismiss?key=insight%3Ains_1'))).toBe(true));
        expect(await screen.findByText('Tus clientes de Medellín compran menos')).toBeInTheDocument();
    });

    it('«Más tarde» vuelve en 3 días; si no se pudo quitar, sigue en la lista y se dice', async () => {
        const { user } = show(today({ points: [point('a')] }), { next: today() });
        await user.click(await screen.findByRole('button', { name: /^Quitar/ }));
        await user.click(screen.getByRole('menuitem', { name: 'Más tarde' }));
        expect(await screen.findByText('Te lo volvemos a mostrar en 3 días.')).toBeInTheDocument();
        cleanup();

        const failing = show(today({ points: [point('a')] }), { fails: true });
        await failing.user.click(await screen.findByRole('button', { name: /^Quitar/ }));
        await failing.user.click(screen.getByRole('menuitem', { name: 'Ya lo hice' }));
        expect(await screen.findByText('No pudimos quitarlo de la lista. Inténtalo de nuevo.')).toBeInTheDocument();
        expect(screen.getByText('Punto a')).toBeInTheDocument();
    });

    it('lo que está fallando no se quita: se arregla', async () => {
        show(today({ points: [point('connect_channel', { group: 'setup', urgency: 'losing', dismissible: false })] }));
        await screen.findByText('Punto connect_channel');
        expect(screen.queryByRole('button', { name: /^Quitar/ })).toBeNull();
    });

    it('un negocio nuevo no ve una lista vacía: lo que sigue lo dice la tarjeta de su configuración', async () => {
        const { client } = show(today({ quiet: { date: '2026-12-23', text: '' } }), { setupOpen: true });
        await waitFor(() => expect(client.getQueryData(homeKeys.home('ws_1'))).toBeDefined());
        expect(screen.queryByRole('heading', { name: 'Para hoy' })).toBeNull();
        cleanup();

        // Con algo por hacer o con un ayer que contar, sí.
        show(today({ points: [point('a')] }), { setupOpen: true });
        expect(await screen.findByText('Punto a')).toBeInTheDocument();
        cleanup();
        show(today({ quiet: { date: '2026-12-23', text: 'Ayer la IA atendió 12 chats.' } }), { setupOpen: true });
        expect(await screen.findByText('Ayer la IA atendió 12 chats.')).toBeInTheDocument();
    });

    it('se ve también lo que otra persona ya resolvió: la lista se renueva sola', async () => {
        const { client } = show(today({ points: [point('a')] }), { next: today() });
        await screen.findByText('Punto a');
        client.setQueryData(homeKeys.home('ws_1'), { today: today() });
        expect(await screen.findByText('Hoy no hay nada por arreglar')).toBeInTheDocument();
    });
});
