import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useEffect } from 'react';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { DropdownMenu, DropdownMenuContent, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { CarryItem, CarryNotice } from './Carry';
import type { CarryAnswer, CarryTemplate } from './types';

/* «¿Lo llevas también a tus otros clientes?» en el editor de cada pieza (0.94.0). */

const known = (over: Partial<CarryTemplate> = {}): CarryTemplate => ({ id: 'atp_1', name: 'Recordatorio de cita', kind: 'flow', version: 2, behind: false, installed: 4, news: true, ...over });

let where = '';
function Where() {
    const { pathname } = useLocation();
    useEffect(() => {
        where = pathname;
    }, [pathname]);
    return null;
}

function show(answer: CarryAnswer, { agency = true, node }: { agency?: boolean; node?: React.ReactNode } = {}) {
    const get = vi.spyOn(api, 'get').mockResolvedValue(answer);
    const post = vi.spyOn(api, 'post').mockResolvedValue({ template: { id: 'atp_1' } });
    const workspace = { id: 'ws_dental', name: 'Consultorio', locale: 'es-CO', currency: 'COP', timezone: 'America/Bogota', abilities: agency ? ['viewAgency'] : [] } as unknown as Workspace;
    const tree = (content: React.ReactNode) => (
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me: { user: {} } as unknown as Me }}>
                <MemoryRouter>
                    <Where />
                    {content}
                </MemoryRouter>
            </WorkspaceContext.Provider>
        </QueryClientProvider>
    );
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const notice = (saved: unknown, busy = false) => <CarryNotice kind="flow" id="fl_1" saved={saved} busy={busy} />;
    const view = render(tree(node ?? notice('uno')));
    return { get, post, change: (saved: unknown, busy = false) => view.rerender(tree(notice(saved, busy))) };
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('el aviso', () => {
    it('sale si la pieza tiene algo que su plantilla todavía no, y la lleva como una mejora', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const { post } = show({ others: 12, templates: [known()] });
        expect(await screen.findByText('¿Lo llevas también a tus otros 12 clientes?')).toBeInTheDocument();
        expect(screen.getByText(/tu plantilla «Recordatorio de cita» todavía no/)).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Llevar a mis clientes' }));
        await waitFor(() => expect(where).toBe('/w/ws_dental/agencia/plantillas/atp_1'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/api/w/ws_dental/agency/templates/atp_1/versions', { source_workspace: 'ws_dental', id: 'fl_1' });
    });

    it('nunca le habla de otros clientes a quien no es de la agencia: ni pregunta', async () => {
        const { get } = show({ others: 12, templates: [known()] }, { agency: false });
        await Promise.resolve();
        expect(get).not.toHaveBeenCalled();
        expect(screen.queryByText(/otros/)).toBeNull();
    });

    it('la que no está en ninguna plantilla pregunta solo al guardarla, y nunca con cambios sin guardar', async () => {
        const { get, change } = show({ others: 1, templates: [] });
        await waitFor(() => expect(get).toHaveBeenCalledTimes(1));
        expect(screen.queryByText(/otro cliente/)).toBeNull();
        change('dos', true);
        await waitFor(() => expect(get).toHaveBeenCalledTimes(2));
        expect(screen.queryByText(/otro cliente/)).toBeNull();
        change('dos');
        expect(await screen.findByText('¿Lo llevas también a tu otro cliente?')).toBeInTheDocument();
    });

    it('no sale si ya está al día o si la agencia no tiene más clientes', async () => {
        const { get } = show({ others: 12, templates: [known({ news: false })] });
        await waitFor(() => expect(get).toHaveBeenCalled());
        expect(screen.queryByRole('button', { name: 'Llevar a mis clientes' })).toBeNull();
        cleanup();
        const alone = show({ others: 0, templates: [known()] });
        await waitFor(() => expect(alone.get).toHaveBeenCalled());
        expect(screen.queryByRole('button', { name: 'Llevar a mis clientes' })).toBeNull();
    });

    it('al cerrarlo no insiste con lo mismo, pero sí con la siguiente mejora', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const { change } = show({ others: 12, templates: [known()] });
        await user.click(await screen.findByRole('button', { name: 'Cerrar' }));
        expect(screen.queryByText(/otros 12 clientes/)).toBeNull();
        cleanup();
        show({ others: 12, templates: [known()] });
        await waitFor(() => expect(screen.queryByText(/otros 12 clientes/)).toBeNull());
        cleanup();
        const again = show({ others: 12, templates: [known()] });
        again.change('otra mejora');
        expect(await screen.findByText('¿Lo llevas también a tus otros 12 clientes?')).toBeInTheDocument();
        expect(change).toBeDefined();
    });
});

describe('«Llevar a mis clientes» en «Más acciones»', () => {
    const menu = (
        <DropdownMenu defaultOpen>
            <DropdownMenuTrigger>Más</DropdownMenuTrigger>
            <DropdownMenuContent>
                <CarryItem kind="segment" id="sg_1" />
            </DropdownMenuContent>
        </DropdownMenu>
    );

    it('guarda en las plantillas la que no estaba en ninguna y abre a quién llevársela', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const { post } = show({ others: 3, templates: [] }, { node: menu });
        await user.click(await screen.findByRole('menuitem', { name: 'Llevar a mis clientes' }));
        await waitFor(() => expect(where).toBe('/w/ws_dental/agencia/plantillas/atp_1'));
        expect(post).toHaveBeenCalledExactlyOnceWith('/api/w/ws_dental/agency/templates', { source_workspace: 'ws_dental', kind: 'segment', id: 'sg_1' });
    });

    it('se ve que la está guardando, y aunque cierren el menú a la mitad igual la abre', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const { post } = show({ others: 3, templates: [] }, { node: menu });
        let saved: (value: unknown) => void = () => undefined;
        post.mockReturnValue(new Promise((resolve) => (saved = resolve)));
        await user.click(await screen.findByRole('menuitem', { name: 'Llevar a mis clientes' }));
        await waitFor(() => expect(screen.getByRole('menuitem', { name: 'Llevar a mis clientes' })).toHaveAttribute('aria-disabled', 'true'));
        await user.keyboard('{Escape}');
        await waitFor(() => expect(screen.queryByRole('menuitem')).toBeNull());
        saved({ template: { id: 'atp_1' } });
        await waitFor(() => expect(where).toBe('/w/ws_dental/agencia/plantillas/atp_1'));
    });

    it('si la plantilla ya está al día, no guarda nada: solo la abre', async () => {
        const user = userEvent.setup({ pointerEventsCheck: 0 });
        const { post } = show({ others: 3, templates: [known({ id: 'atp_7', kind: 'segment', news: false })] }, { node: menu });
        await user.click(await screen.findByRole('menuitem', { name: 'Llevar a mis clientes' }));
        await waitFor(() => expect(where).toBe('/w/ws_dental/agencia/plantillas/atp_7'));
        expect(post).not.toHaveBeenCalled();
    });

    it('sin acceso de agencia no aparece', () => {
        show({ others: 3, templates: [] }, { agency: false, node: menu });
        expect(screen.queryByRole('menuitem')).toBeNull();
    });
});
