import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import '@/lib/i18n';
import { api } from '@/lib/api';
import { aBrief, aDetail } from './cases.fixtures';
import { CaseStrip } from './CaseStrip';
import { ContactCases } from './ContactCases';
import type { CaseBrief } from './types';

/* Los casos a la vista donde se atiende (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.3): la franja sobre el chat y el apartado de la ficha. */

function Where() {
    const { pathname, search } = useLocation();
    return <p data-testid="donde">{pathname + search}</p>;
}
const place = () => screen.getByTestId('donde').textContent;

function show(node: ReactNode, { abilities = ['useInbox', 'viewAllContacts'], cases = true }: { abilities?: string[]; cases?: boolean } = {}) {
    const workspace = { id: 'ws_1', name: 'Bolsos Sol', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities, connections: { cases } } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={['/w/ws_1/bandeja/conv_1']}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                        {node}
                        <Where />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

let list: CaseBrief[] = [];
beforeEach(() => {
    list = [];
    vi.useFakeTimers({ toFake: ['Date'], now: new Date('2026-12-24T15:00:00Z') });
    vi.spyOn(api, 'get').mockImplementation((path) => Promise.resolve({ data: path.includes('/cases/for') ? list : aDetail() }));
    vi.spyOn(api, 'post').mockResolvedValue({ read: 0 });
});
afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('La franja sobre el chat', () => {
    it('dice en qué va y hasta cuándo; un toque lo abre a un lado sin salir del chat', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        show(<CaseStrip chat="conv_1" cases={[aBrief({ news: 'added' }), aBrief({ id: 'case_2', number: 1050, tone: 'late', left: -1, due_on: '2026-12-22' })]} />);
        const strip = screen.getByRole('list', { name: 'Casos de esta persona' });
        const [first, second] = within(strip).getAllByRole('button');
        expect(first).toHaveTextContent('Caso 1042 · En revisión · hasta el 14 de eneroAgregó algo');
        expect(second).toHaveTextContent('Caso 1050 · Se venció hace 1 día hábil');
        await user.click(first as HTMLElement);
        expect(place()).toBe('/w/ws_1/bandeja/conv_1?caso=case_1');
        expect(await screen.findByRole('dialog', { name: 'El bolso llegó con la correa rota' })).toBeInTheDocument();
    });

    it('el que lleva otra persona dice quién lo tiene y no se abre', () => {
        show(<CaseStrip chat="conv_1" cases={[aBrief({ id: null, title: '', contact: null })]} />);
        expect(screen.getByText(/Lo tiene Luisa Ortiz/)).toBeTruthy();
        expect(screen.queryByRole('button')).toBeNull();
    });

    it('si volvió a escribir después de la respuesta, lo dice: puede ser por lo mismo', () => {
        show(<CaseStrip chat="conv_1" cases={[aBrief({ status: 'resolved', tone: null, left: null, resolved_at: '2026-12-22T15:00:00+00:00', reopen_until: '2026-12-29' })]} />);
        expect(screen.getByRole('button')).toHaveTextContent('El caso 1042 se respondió el 22 de diciembre. ¿Escribe por lo mismo?');
    });

    it('sin casos no ocupa nada', () => {
        show(<CaseStrip chat="conv_1" cases={[]} />);
        expect(screen.queryByRole('list')).toBeNull();
        expect(screen.queryByRole('dialog')).toBeNull();
    });
});

describe('Los casos en la ficha', () => {
    it('los abiertos a la vista y los demás detrás de un botón', async () => {
        list = [aBrief(), aBrief({ id: 'case_0', number: 1001, status: 'resolved', tone: null, left: null, resolved_at: '2026-10-22T15:00:00+00:00', on_time: true, took: 3, title: 'Cobro doble' })];
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        let asked = 0;
        show(<ContactCases contact="ct_1" onNew={() => asked++} />);
        expect(await screen.findByRole('button', { name: /Caso 1042 · El bolso llegó con la correa rota/ })).toBeTruthy();
        expect(screen.queryByText(/Cobro doble/)).toBeNull();
        await user.click(screen.getByRole('button', { name: 'Ver 1 más' }));
        expect(screen.getByRole('button', { name: /Caso 1001 · Cobro doble/ })).toHaveTextContent('A tiempo, en 3 días hábiles');
        await user.click(screen.getByRole('button', { name: 'Abrir un caso' }));
        expect(asked).toBe(1);
    });

    it('si ninguno está abierto queda el último, que es de lo que va a preguntar', async () => {
        list = [aBrief({ status: 'resolved', tone: null, left: null }), aBrief({ id: 'case_0', number: 1001, status: 'cancelled', tone: null, left: null })];
        show(<ContactCases contact="ct_1" />);
        expect(await screen.findByRole('button', { name: /Caso 1042/ })).toBeTruthy();
        expect(screen.queryByRole('button', { name: /Caso 1001/ })).toBeNull();
    });

    it('quien no ha tenido ninguno no ve el apartado, y un negocio que no los usa ni pregunta', async () => {
        show(<ContactCases contact="ct_1" />);
        await waitFor(() => expect(vi.mocked(api.get)).toHaveBeenCalledTimes(1));
        expect(screen.queryByText('Casos')).toBeNull();
        cleanup();
        vi.mocked(api.get).mockClear();
        show(<ContactCases contact="ct_1" />, { cases: false });
        show(<ContactCases contact="ct_1" />, { abilities: ['viewAllContacts'] });
        expect(vi.mocked(api.get)).not.toHaveBeenCalled();
    });
});
