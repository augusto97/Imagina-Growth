import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { useOutcome } from '@/features/outcome/store';
import { TodayPage } from './TodayPage';
import { TODAY_KINDS, type TodayItem, type TodayKind, type TodayResponse } from './types';

/*
 * «Hoy» con muchos pendientes (0.84.0, K22): el filtro decía 73 y no dejaba llegar a ellos, o quedaba en blanco. Cada motivo
 * trae los suyos y «Ver más» llega hasta el último.
 */

const workspace = { id: 'ws_1', name: 'Clínica', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', role: 'owner', abilities: ['viewWorkspace', 'useLeads', 'viewAllContacts'], business_type: 'services' } as unknown as Workspace;

const item = (kind: TodayKind, n: number): TodayItem => ({
    key: `${kind}:${n}`,
    kind,
    since: '2026-12-01T10:00:00Z',
    due_at: null,
    days: 20,
    overdue: false,
    lead: { id: `ld_${kind}_${n}`, name: null, city: null, service: null, stage: 'new', stage_label: 'Nuevo', temperature: 'cold', brief_temperature: null, score: 10, next_step: null },
    task: null,
    owner: null,
    contact: { id: `ct_${kind}_${n}`, name: `${kind} ${n}`, phone: null },
    last_message: null,
    appointment: null,
});

/** Lo que falta por atender de cada motivo; el servidor manda los primeros 10 de cada uno, o los de uno solo. */
let left: Partial<Record<TodayKind, TodayItem[]>>;
const asked: string[] = [];

function respond(url: string): TodayResponse {
    const params = new URL(url, 'http://localhost').searchParams;
    const kind = params.get('kind') as TodayKind | null;
    const limit = Number(params.get('limit') ?? 10);
    const items = TODAY_KINDS.filter((k) => kind === null || k === kind).flatMap((k) => (left[k] ?? []).slice(0, limit));
    return { items, counts: Object.fromEntries(TODAY_KINDS.map((k) => [k, left[k]?.length ?? 0])), stale_days: 7, owner: 'all', can_see_all: true };
}

function mount(wide = false) {
    vi.stubGlobal('matchMedia', (query: string) => ({ matches: wide && query.includes('min-width: 1280px'), media: query, addEventListener: () => undefined, removeEventListener: () => undefined }));
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.includes('/leads/today')) {
            asked.push(url);
            return Promise.resolve(respond(url));
        }
        return Promise.resolve({ data: [] });
    });
    vi.spyOn(api, 'post').mockResolvedValue({ text: null, source: 'fallback', reach: { mode: 'none', channel: null, reason: 'no_channel' } });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={['/w/ws_1/hoy']}>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <Routes>
                        <Route path="/w/:id/hoy" element={<TodayPage />} />
                    </Routes>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

const many = (kind: TodayKind, n: number) => Array.from({ length: n }, (_, i) => item(kind, i + 1));

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    asked.length = 0;
});

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

describe('«Hoy» con muchos pendientes', () => {
    it('el filtro de un motivo pide los suyos y «Ver más» llega hasta el último', async () => {
        left = { reply: many('reply', 60), stale: many('stale', 33) };
        mount();
        await userEvent.click(await screen.findByRole('button', { name: /Leads quietos/ }));
        const group = await screen.findByRole('region', { name: /Leads quietos/ });
        expect(within(group).getByText('stale 1')).toBeTruthy();
        expect(await within(group).findByText('stale 15')).toBeTruthy();

        await userEvent.click(within(group).getByRole('button', { name: 'Ver 10 más (quedan 18)' }));
        expect(await within(group).findByText('stale 25')).toBeTruthy();
        expect(asked.some((url) => url.includes('kind=stale') && url.includes('limit=25'))).toBe(true);
        await userEvent.click(within(group).getByRole('button', { name: 'Ver 8 más' }));
        expect(await within(group).findByText('stale 33')).toBeTruthy();
        expect(within(group).queryByRole('button', { name: /Ver \d+ más/ })).toBeNull();
    });

    it('en «Todo», cada grupo dice cuántos quedan de verdad y se abre ahí mismo', async () => {
        left = { reply: many('reply', 60), task: many('task', 5) };
        mount();
        const replies = await screen.findByRole('region', { name: /Esperan tu respuesta/ });
        expect(within(replies).getAllByText(/^reply \d+$/)).toHaveLength(5);
        await userEvent.click(within(replies).getByRole('button', { name: 'Ver 10 más (quedan 55)' }));
        await waitFor(() => expect(within(replies).getAllByText(/^reply \d+$/)).toHaveLength(15));
        // Las tareas siguen en su sitio, aunque haya 60 respuestas pendientes.
        expect(within(screen.getByRole('region', { name: /Tareas y llamadas/ })).getAllByText(/^task \d+$/)).toHaveLength(5);
    });

    it('al terminar un motivo vuelve a mostrar todo en vez de quedar en blanco', async () => {
        left = { reply: many('reply', 2), task: many('task', 1) };
        mount();
        await userEvent.click(await screen.findByRole('button', { name: /Tareas y llamadas/ }));
        await waitFor(() => expect(screen.queryByRole('region', { name: /Esperan tu respuesta/ })).toBeNull());
        left = { ...left, task: [] };
        await userEvent.click(within(screen.getByRole('region', { name: /Tareas y llamadas/ })).getByRole('button', { name: 'Hecho' }));
        expect(await screen.findByRole('region', { name: /Esperan tu respuesta/ })).toBeTruthy();
    });

    it('en el escritorio, la lista de la izquierda también llega hasta el último y dice el total', async () => {
        left = { stale: many('stale', 30) };
        mount(true);
        const list = await screen.findByRole('list', { name: 'Pendientes de hoy en orden de urgencia' });
        expect(within(list).getAllByText(/^stale \d+$/)).toHaveLength(8);
        expect(screen.getByText('1 de 30')).toBeTruthy();
        await userEvent.click(within(list).getByRole('button', { name: 'Ver 16 más (quedan 22)' }));
        await waitFor(() => expect(within(list).getAllByText(/^stale \d+$/)).toHaveLength(24));
        await userEvent.click(within(list).getByRole('button', { name: 'Ver 6 más' }));
        await waitFor(() => expect(within(list).getAllByText(/^stale \d+$/)).toHaveLength(30));
    });
});

describe('«¿Cómo te fue?» al marcar hecha una tarea (0.92.0)', () => {
    const task = (n: number): TodayItem => ({ ...item('task', n), key: `task:ltk_${n}`, task: { id: `ltk_${n}`, kind: 'call', title: `Llamar ${n}`, source: 'user' } });

    it('pregunta por esa tarea; si aquí no se pregunta, dice que quedó hecha', async () => {
        useOutcome.setState({ open: null, busy: false });
        useToasts.setState({ toasts: [] });
        left = { task: [task(1), task(2)], reply: many('reply', 1) };
        mount();
        const get = vi.mocked(api.get).getMockImplementation();
        const about: string[] = [];
        vi.mocked(api.get).mockImplementation((url: string) => {
            if (!url.includes('/leads/outcome')) return get?.(url) ?? Promise.resolve({ data: [] });
            about.push(url);
            return Promise.resolve({ ask: url.endsWith('ltk_1') ? { key: 'task:ltk_1' } : null });
        });
        const tasks = await screen.findByRole('region', { name: /Tareas y llamadas/ });
        await userEvent.click(within(tasks).getAllByRole('button', { name: 'Hecho' })[0] as HTMLElement);
        await waitFor(() => expect(useOutcome.getState().open?.ask.key).toBe('task:ltk_1'));
        expect(useToasts.getState().toasts).toHaveLength(0);
        await userEvent.click(within(tasks).getAllByRole('button', { name: 'Hecho' })[1] as HTMLElement);
        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(1));
        expect(about).toEqual(['/api/w/ws_1/leads/outcome?task=ltk_1', '/api/w/ws_1/leads/outcome?task=ltk_2']);
        // Lo que no es una tarea sigue igual.
        await userEvent.click(within(screen.getByRole('region', { name: /Esperan tu respuesta/ })).getByRole('button', { name: 'Hecho' }));
        await waitFor(() => expect(useToasts.getState().toasts).toHaveLength(2));
        expect(about).toHaveLength(2);
    });
});

describe('«Hoy» sin mouse (0.92.0)', () => {
    it.each([true, false])('al terminar con uno, el foco queda en el siguiente (escritorio ancho: %s)', async (wide) => {
        const user = userEvent.setup();
        left = { reply: many('reply', 3) };
        mount(wide);
        const first = await screen.findByRole('link', { name: 'reply 1' });
        first.focus();
        const done = screen.getAllByRole('button', { name: 'Hecho' })[0] as HTMLElement;
        while (document.activeElement !== done) await user.tab();
        left = { reply: many('reply', 3).slice(1) };
        await user.keyboard('{Enter}');
        await waitFor(() => expect(screen.getByRole('link', { name: 'reply 2' })).toHaveFocus());
        expect(screen.queryByRole('link', { name: 'reply 1' })).toBeNull();
    });
});

describe('«Hoy» se lee de un vistazo (0.84.0)', () => {
    const lead = (kind: TodayKind, n: number, over: Partial<NonNullable<TodayItem['lead']>> = {}): TodayItem => {
        const base = item(kind, n);
        return { ...base, lead: { ...(base.lead as NonNullable<TodayItem['lead']>), service: 'Diseño de sonrisa', ...over } };
    };

    beforeEach(() => vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-23T15:00:00Z') }));
    afterEach(() => vi.useRealTimers());

    it('el contador del panel es sobre todos los pendientes, también los plegados', async () => {
        left = { reply: many('reply', 20), stale: many('stale', 30) };
        mount(true);
        const list = await screen.findByRole('list', { name: 'Pendientes de hoy en orden de urgencia' });
        expect(screen.getByText('1 de 50')).toBeTruthy();
        await userEvent.click(within(list).getByText('stale 1'));
        expect(screen.getByText('21 de 50')).toBeTruthy();
    });

    it('cada fila dice solo lo que cambia: ni la frase del grupo ni su ícono otra vez', async () => {
        left = { first_contact: [lead('first_contact', 1, { temperature: 'hot' })], stale: [lead('stale', 1), lead('stale', 2)] };
        mount(true);
        const list = await screen.findByRole('list', { name: 'Pendientes de hoy en orden de urgencia' });
        const hot = within(list).getByRole('button', { name: /first_contact 1/ });
        expect(hot).toHaveTextContent('Llegó el 1 de diciembre · Diseño de sonrisa');
        expect(hot).not.toHaveTextContent('Está muy interesado');
        expect(hot.querySelectorAll('svg')).toHaveLength(0);
        expect(within(list).getByRole('button', { name: /stale 1/ })).toHaveTextContent('20 días en «Nuevo» · Diseño de sonrisa');
        // Los quietos empiezan por los que más vale la pena retomar, y se dice.
        expect(within(list).getByText('Primero los más recientes')).toBeTruthy();
    });

    it('el nombre abre el lead y a la vista quedan las cuatro acciones; posponer va en «Más»', async () => {
        const one = lead('stale', 1);
        left = { stale: [{ ...one, contact: { id: 'ct_1', name: 'Andrea Ruiz', phone: '+573001234567' } }] };
        mount(true);
        const name = await screen.findByRole('link', { name: 'Andrea Ruiz' });
        expect(name).toHaveAttribute('href', '/w/ws_1/leads?lead=ld_stale_1');
        expect(screen.getByRole('link', { name: 'Abrir chat' })).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Llamar a Andrea Ruiz' })).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Hecho' })).toBeTruthy();
        expect(screen.queryByRole('button', { name: 'Posponer' })).toBeNull();
        expect(screen.queryByRole('link', { name: 'Abrir el lead' })).toBeNull();

        await userEvent.click(screen.getByRole('button', { name: 'Más acciones de Andrea Ruiz' }));
        const post = vi.mocked(api.post);
        post.mockClear();
        post.mockImplementation((url: string) => Promise.resolve(url.endsWith('/snooze') ? { until: '2026-12-26T10:00:00Z' } : { text: null, source: 'fallback', reach: { mode: 'none', channel: null, reason: 'no_channel' } }));
        await userEvent.click(await screen.findByRole('menuitem', { name: 'Posponer 3 días' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith(expect.stringContaining('/leads/today/snooze'), expect.objectContaining({ key: 'stale:1', days: 3 })));
    });
});
