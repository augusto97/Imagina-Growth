import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { Toaster } from '@/components/ui/toaster';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { dropUnsaved, hasUnsaved } from '@/lib/unsaved';
import { useToasts } from '@/stores/toast';
import { goingOut, unmarkedDays } from './unmarked';
import type { UnmarkedList, UnmarkedVisit } from './unmarkedApi';
import { UnmarkedNotice } from './UnmarkedNotice';

/* Las citas que ya pasaron y nadie marcó (0.94.0): todas en un minuto, sabiendo qué le sale a cada quien y con «Deshacer». */

const visit = (id: string, name: string, over: Partial<UnmarkedVisit> = {}): UnmarkedVisit => ({ id, starts_at: '2026-12-22T15:30:00Z', contact: { id: `ct_${id}`, name }, service: 'Valoración', staff: 'Dra. Ruiz', by_app: false, old: false, ...over });
const list = (over: Partial<UnmarkedList> = {}): UnmarkedList => ({
    data: [visit('ap_1', 'Ana Pérez'), visit('ap_2', 'Luis Mora', { by_app: true }), visit('ap_3', 'Sara Gil', { starts_at: '2026-12-10T16:00:00Z', old: true })],
    total: 3, old_days: 7, markable_days: 60, sends: { arrived: [{ kind: 'survey', name: 'csat' }, { kind: 'flow', name: 'Pide la reseña' }], missed: [] }, ...over,
});

function show(data: UnmarkedList, at = '/w/ws_1/agenda?sin-marcar=1') {
    const get = vi.spyOn(api, 'get').mockResolvedValue(data as never);
    const post = vi.spyOn(api, 'post').mockImplementation((url: string) => Promise.resolve(url.endsWith('/undo') ? { undone: 2 } : { marked: 2, skipped: 0, undo: 'sello' }) as never);
    const workspace = { id: 'ws_1', name: 'Clínica Sonrisa', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities: ['useLeads'] } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as unknown as Me }}>
                <TooltipProvider>
                    <MemoryRouter initialEntries={[at]}>
                        <UnmarkedNotice />
                        <Toaster />
                    </MemoryRouter>
                </TooltipProvider>
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return { get, post };
}

beforeEach(() => window.localStorage.clear());
afterEach(() => {
    cleanup();
    dropUnsaved();
    useToasts.setState({ toasts: [] });
    vi.restoreAllMocks();
});

describe('qué le sale a cada quien', () => {
    const { data, sends } = list();
    const [ana, , sara] = data as [UnmarkedVisit, UnmarkedVisit, UnmarkedVisit];

    it('a las de hace más de una semana no se les escribe si no se pide', () => {
        expect(goingOut([ana], { ap_1: true }, sends, false)).toMatchObject({ arrived: sends.arrived, missed: [], askOld: false, silent: false });
        expect(goingOut([sara], { ap_3: true }, sends, false)).toMatchObject({ arrived: [], askOld: true, silent: true });
        expect(goingOut([sara], { ap_3: true }, sends, true)).toMatchObject({ arrived: sends.arrived, silent: false });
        // Si no sale nada a quienes no llegaron, no hay nada que preguntar.
        expect(goingOut([sara], { ap_3: false }, sends, false)).toMatchObject({ askOld: false, silent: false });
    });

    it('van por día, en la fecha del negocio', () => {
        expect(unmarkedDays([visit('a', 'A', { starts_at: '2026-12-23T03:00:00Z' }), ana, sara], 'America/Bogota').map((d) => [d.day, d.visits.length])).toEqual([['2026-12-22', 2], ['2026-12-10', 1]]);
    });
});

describe('la hoja', () => {
    it('se marcan varias a la vez, dice qué les sale y se puede deshacer', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const { post } = show(list());
        const sheet = await screen.findByRole('dialog', { name: '¿Quiénes llegaron?' });
        const ana = await within(sheet).findByRole('radiogroup', { name: '¿Llegó Ana Pérez?' });
        expect(within(sheet).getByRole('button', { name: 'Guardar cambios' })).toBeDisabled();
        await user.click(within(ana).getByRole('radio', { name: 'Llegó' }));
        await user.click(within(within(sheet).getByRole('radiogroup', { name: '¿Llegó Luis Mora?' })).getByRole('radio', { name: 'No llegó' }));
        expect(within(sheet).getByText('A quienes llegaron les sale la encuesta de satisfacción y «Pide la reseña».')).toBeInTheDocument();
        expect(within(sheet).queryByRole('switch')).toBeNull();
        expect(hasUnsaved()).toBe(true);
        await user.click(within(sheet).getByRole('button', { name: 'Guardar 2 citas' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/bookings/unmarked', { marks: [{ id: 'ap_1', arrived: true }, { id: 'ap_2', arrived: false }], write_old: false });
        expect(await screen.findByText('2 citas marcadas')).toBeInTheDocument();
        // Quedaba una sin elegir: la hoja sigue abierta.
        expect(screen.getByRole('dialog', { name: '¿Quiénes llegaron?' })).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Deshacer' }));
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/bookings/unmarked/undo', { undo: 'sello' });
        expect(await screen.findByText('2 citas volvieron a quedar sin marcar')).toBeInTheDocument();
    });

    it('«Todas llegaron» las marca de una vez, pregunta por las viejas y al guardarlas se cierra', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const { post } = show(list());
        await user.click(await screen.findByRole('button', { name: 'Todas llegaron' }));
        await user.click(screen.getByRole('switch', { name: 'Escribirles también a las de hace más de una semana' }));
        await user.click(screen.getByRole('button', { name: 'Guardar 3 citas' }));
        expect(post.mock.calls[0]?.[1]).toMatchObject({ marks: [{ arrived: true }, { arrived: true }, { arrived: true }], write_old: true });
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(hasUnsaved()).toBe(false);
    });

    it('si marcarlas no le escribe a nadie, lo dice', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show(list({ sends: { arrived: [], missed: [] } }));
        await user.click(await screen.findByRole('button', { name: 'Todas llegaron' }));
        expect(screen.getByText('Marcarlas no le escribe a nadie.')).toBeInTheDocument();
        expect(screen.queryByRole('switch')).toBeNull();
    });
});

describe('el aviso en la agenda', () => {
    it('sale desde tres, abre la lista y quitarlo lo deja quieto hoy', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show(list({ total: 12 }), '/w/ws_1/agenda');
        expect(await screen.findByText('12 citas ya pasaron y falta decir si la persona llegó')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Cerrar' }));
        expect(screen.queryByText(/12 citas ya pasaron/)).toBeNull();
        cleanup();
        show(list({ total: 12 }), '/w/ws_1/agenda');
        await waitFor(() => expect(vi.mocked(api.get)).toHaveBeenCalled());
        expect(screen.queryByText(/12 citas ya pasaron/)).toBeNull();
    });

    it('con una o dos no estorba', async () => {
        const { get } = show(list({ total: 2 }), '/w/ws_1/agenda');
        await waitFor(() => expect(get).toHaveBeenCalled());
        expect(screen.queryByText(/ya pas/)).toBeNull();
    });
});
