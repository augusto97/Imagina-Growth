import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import '@/lib/i18n';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { aRow } from './cases.fixtures';
import { CasesPage } from './CasesPage';
import type { CaseRow, CasesPageData, CaseState } from './types';

/*
 * «Conversaciones → Casos» (0.91.0): primero lo que se vence, con sus cifras, sus filtros en la dirección y el buscador; qué ve quien no tiene
 * ninguno o no tiene permiso, y el caso que se abre a un lado.
 */

const totals = (over: Partial<Record<CaseState, number>> = {}): Record<CaseState, number> => ({ open: 2, mine: 1, unassigned: 0, soon: 0, late: 1, waiting: 0, resolved: 25, all: 27, ...over });
const page = (data: CaseRow[], over: Partial<CasesPageData> = {}): CasesPageData => ({ data, next_page: null, totals: totals(), figures: { open: 2, late: 1, resolved: 25, on_time: 23, days: 4.2 }, any: true, ...over });

let asked: string[] = [];
let reply: (path: string) => unknown;

function Where() {
    const { pathname, search } = useLocation();
    return <p data-testid="donde">{pathname + search}</p>;
}
const place = () => screen.getByTestId('donde').textContent;

function show(url = '/w/ws_1/casos', abilities = ['useInbox', 'manageInbox', 'exportContacts']) {
    const workspace = { id: 'ws_1', name: 'Bolsos Sol', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, role: 'owner', abilities, connections: {} } as unknown as Workspace;
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter initialEntries={[url]}>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>
                        <CasesPage />
                        <Where />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(() => {
    asked = [];
    reply = () => page([aRow({ tone: 'late', left: -2, due_on: '2026-12-22', title: 'La correa llegó rota' }), aRow({ id: 'case_2', number: 1043, kind: 'request', owner: null, title: 'Certificado de compra' })]);
    vi.spyOn(api, 'get').mockImplementation((path) => {
        asked.push(path);
        return Promise.resolve(reply(path));
    });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const lists = () => asked.filter((p) => p.startsWith('/api/w/ws_1/cases?'));

describe('La lista de casos', () => {
    it('dice qué pasó, para cuándo y quién lo tiene, y las cuatro cifras', async () => {
        show();
        const row = await screen.findByRole('row', { name: /1042/ });
        expect(within(row).getByText('La correa llegó rota')).toBeTruthy();
        expect(within(row).getByText(/Reclamo/)).toBeTruthy();
        expect(within(row).getByText('Ana Rojas')).toBeTruthy();
        expect(within(row).getByText('Luisa Ortiz')).toBeTruthy();
        expect(within(row).getByText('Se venció hace 2 días hábiles')).toBeTruthy();
        expect(within(screen.getByRole('row', { name: /1043/ })).getByText('Sin responsable')).toBeTruthy();

        const figures = screen.getByLabelText('Los casos en cifras');
        expect(figures.textContent).toContain('Abiertos21 vencido');
        expect(figures.textContent).toContain('Resueltos25');
        expect(figures.textContent).toContain('92%');
        expect(figures.textContent).toContain('23 de 25');
        expect(figures.textContent).toContain('4,2');
        expect(lists()[0]).toBe('/api/w/ws_1/cases?state=open&days=30');
    });

    it('si todos se resolvieron el día que llegaron, lo dice así y no «0 días»', async () => {
        reply = () => page([aRow()], { figures: { open: 1, late: 0, resolved: 1, on_time: 1, days: 0 } });
        show();
        const figures = await screen.findByLabelText('Los casos en cifras');
        expect(figures.textContent).toContain('Lo que tardanEl mismo día');
        expect(figures.textContent).not.toContain('días hábiles');
    });

    it('los filtros quedan en la dirección; al buscar mira en todos', async () => {
        const user = userEvent.setup();
        show();
        await user.click(await screen.findByRole('button', { name: /^Vencidos/ }));
        expect(place()).toBe('/w/ws_1/casos?estado=late');
        await user.click(screen.getByRole('button', { name: /^Abiertos/ }));
        expect(place()).toBe('/w/ws_1/casos');
        await user.type(screen.getByRole('searchbox'), '1042');
        await waitFor(() => expect(lists().at(-1)).toBe('/api/w/ws_1/cases?state=all&days=30&q=1042'));
        await waitFor(() => expect(place()).toBe('/w/ws_1/casos?q=1042'));
        // Un filtro elegido manda, también al buscar.
        await user.click(screen.getByRole('button', { name: /^Resueltos/ }));
        await waitFor(() => expect(lists().at(-1)).toBe('/api/w/ws_1/cases?state=resolved&days=30&q=1042'));
    });

    it('volver a «Todos» mientras se busca no se queda en los abiertos', async () => {
        const user = userEvent.setup();
        show('/w/ws_1/casos?q=1042');
        await user.click(await screen.findByRole('button', { name: /^Abiertos/ }));
        await waitFor(() => expect(lists().at(-1)).toBe('/api/w/ws_1/cases?state=open&days=30&q=1042'));
        expect(place()).toContain('estado=open');
        await user.click(screen.getByRole('button', { name: /^Todos/ }));
        await waitFor(() => expect(lists().at(-1)).toBe('/api/w/ws_1/cases?state=all&days=30&q=1042'));
    });

    it('sin ninguno explica para qué sirve y deja abrir el primero', async () => {
        reply = () => page([], { any: false, totals: totals({ open: 0, mine: 0, late: 0, resolved: 0, all: 0 }), figures: { open: 0, late: 0, resolved: 0, on_time: 0, days: null } });
        show();
        expect(await screen.findByText('Todavía no hay casos')).toBeTruthy();
        expect(screen.getAllByRole('button', { name: 'Abrir un caso' }).length).toBeGreaterThan(0);
        expect(screen.queryByRole('searchbox')).toBeNull();
        expect(screen.queryByLabelText('Los casos en cifras')).toBeNull();
        expect(screen.getByRole('link', { name: 'Tu página para recibirlos' }).getAttribute('href')).toBe('/w/ws_1/casos/formulario');
    });

    it('sin resultados lo dice, y sin nada vencido lo celebra', async () => {
        reply = () => page([], { totals: totals({ late: 0 }) });
        show('/w/ws_1/casos?estado=late');
        expect(await screen.findByText('Ninguno está vencido')).toBeTruthy();
        cleanup();
        show('/w/ws_1/casos?q=zzz');
        expect(await screen.findByText('Ningún caso coincide con «zzz»')).toBeTruthy();
    });

    it('quien no administra no ve los ajustes ni la descarga; quien no atiende, por qué no puede entrar', async () => {
        show('/w/ws_1/casos', ['useInbox']);
        await screen.findByRole('row', { name: /1042/ });
        expect(screen.queryByRole('link', { name: /Descargar el registro/ })).toBeNull();
        expect(screen.queryByRole('link', { name: /Ajustes/ })).toBeNull();
        cleanup();
        asked = [];
        show('/w/ws_1/casos', []);
        expect(await screen.findByText('Los casos son del equipo que atiende')).toBeTruthy();
        expect(lists()).toEqual([]);
    });

    it('el registro se descarga con el periodo que se está mirando', async () => {
        show('/w/ws_1/casos?dias=365');
        expect((await screen.findByRole('link', { name: 'Descargar el registro' })).getAttribute('href')).toBe('/api/w/ws_1/cases/export?days=365');
    });

    it('uno que nadie ha abierto dice «Nuevo», y lo que escribió sin que se encontrara el pedido no se le llama pedido', async () => {
        reply = () => page([aRow({ news: 'new', order: null, reference: 'FV-88' }), aRow({ id: 'case_2', number: 1043, news: 'added' })]);
        show();
        const row = await screen.findByRole('row', { name: /1042/ });
        expect(within(row).getByText('Nuevo')).toBeTruthy();
        expect(row).toHaveTextContent('Reclamo · ref. FV-88');
        expect(within(screen.getByRole('row', { name: /1043/ })).getByText('Agregó algo')).toBeTruthy();
    });

    it('el que ya no atiende sale marcado, para que alguien lo tome', async () => {
        reply = () => page([aRow({ owner: { id: 'usr_9', name: 'Pedro Gil', here: false } })]);
        show();
        const row = await screen.findByRole('row', { name: /1042/ });
        expect(within(row).getByText('Pedro Gil')).toBeTruthy();
        expect(within(row).getByText('Ya no atiende')).toBeTruthy();
    });
});
