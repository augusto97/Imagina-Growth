import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { inboxKeys } from '../api';
import type { InboxSettings } from '../types';
import { OutcomesCard } from './OutcomesCard';
import type { OutcomeRow, OutcomeSettings } from './types';

/* Los ajustes «Al cerrar un chat» (0.88.0, docs/diseno/equipo-en-orden.md §4). */

const row = (key: string, name: string, color: OutcomeRow['color'], over: Partial<OutcomeRow> = {}): OutcomeRow => ({ key, name, color, archived: false, factory: true, factory_name: name, used: false, ...over });

const SAVED: OutcomeSettings = {
    mode: 'ask',
    outcomes: [
        row('sold', 'Vendido', 'green', { used: true }),
        row('quoted', 'Cotizado', 'blue'),
        row('own1', 'Agendó cita', 'pink', { factory: false, factory_name: null, used: true }),
        row('own2', 'Pidió hora', 'red', { factory: false, factory_name: null }),
        row('expensive', 'Muy caro', 'orange', { archived: true, used: true }),
    ],
    colors: ['gray', 'blue', 'green', 'yellow', 'orange', 'red', 'purple', 'pink'],
    limits: { active: 8, name: 24 },
};

const workspace = { id: 'ws_1', locale: 'es-CO', abilities: ['manageInbox', 'useInbox'] } as unknown as Workspace;
const PATH = '/api/w/ws_1/inbox/outcomes';

async function show(saved: OutcomeSettings = SAVED) {
    vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path === PATH ? saved : { data: [] }));
    const put = vi.spyOn(api, 'put').mockImplementation(() => Promise.resolve(saved));
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    client.setQueryData(inboxKeys.settings('ws_1'), { auto_assign: false });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace } as never}>
                    <TooltipProvider>
                        <OutcomesCard />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    await screen.findByRole('radio', { name: /Preguntar cómo terminó/ });
    return { put, client };
}

const names = () => within(screen.getByRole('list', { name: 'Cómo puede terminar' })).getAllByRole('textbox').map((i) => (i as HTMLInputElement).value);
const sent = (put: { mock: { lastCall?: unknown[] } }) => put.mock.lastCall?.[1] as { mode: string; outcomes: { key?: string; name: string; color: string; archived: boolean }[] };

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('«Al cerrar un chat»', () => {
    it('dice si se pregunta, con qué lista y cuándo propone cada uno; sin cambios no hay nada que guardar', async () => {
        await show();
        expect(screen.getByRole('radio', { name: /Preguntar cómo terminó/ })).toBeChecked();
        expect(names()).toEqual(['Vendido', 'Cotizado', 'Agendó cita', 'Pidió hora']);
        expect(screen.getByRole('textbox', { name: 'Nombre del resultado 1' })).toHaveAccessibleDescription('La app lo propone cuando el cliente paga desde el chat.');
        expect(screen.getByText('«Vendido» no suma ventas: esas salen de tus pedidos y tus cobros.')).toBeInTheDocument();
        expect(screen.getByText('1 archivado')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Guardar cambios' })).toBeNull();
    });

    it('el nombre, el orden, el color y si es obligatorio se guardan juntos, y el chat los usa enseguida', async () => {
        const { put, client } = await show();
        await userEvent.click(screen.getByRole('radio', { name: /Obligatorio/ }));
        await userEvent.clear(screen.getByRole('textbox', { name: 'Nombre del resultado 1' }));
        await userEvent.type(screen.getByRole('textbox', { name: 'Nombre del resultado 1' }), 'Compró');
        await userEvent.click(screen.getByRole('button', { name: 'Subir Agendó cita' }));
        // El foco sigue al que se movió: con el teclado se sube varias veces seguidas.
        expect(screen.getByRole('button', { name: 'Subir Agendó cita' })).toHaveFocus();
        await userEvent.keyboard('{Enter}');
        expect(names()).toEqual(['Agendó cita', 'Compró', 'Cotizado', 'Pidió hora']);
        expect(screen.getByRole('button', { name: 'Bajar Agendó cita' })).toHaveFocus();
        expect(screen.getByText('Agendó cita: 1 de 4')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Color de Agendó cita: Rosado' }));
        await userEvent.click(screen.getByRole('menuitemradio', { name: 'Morado' }));
        put.mockResolvedValueOnce({ ...SAVED, mode: 'required' });
        await userEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(put).toHaveBeenCalledWith(PATH, expect.anything());
        expect(sent(put)).toEqual({
            mode: 'required',
            outcomes: [
                { key: 'own1', name: 'Agendó cita', color: 'purple', archived: false },
                { key: 'sold', name: 'Compró', color: 'green', archived: false },
                { key: 'quoted', name: 'Cotizado', color: 'blue', archived: false },
                { key: 'own2', name: 'Pidió hora', color: 'red', archived: false },
                { key: 'expensive', name: 'Muy caro', color: 'orange', archived: true },
            ],
        });
        await waitFor(() => expect(client.getQueryData<InboxSettings>(inboxKeys.settings('ws_1'))?.close?.mode).toBe('required'));
        expect(client.getQueryData<InboxSettings>(inboxKeys.settings('ws_1'))?.close?.archived).toEqual([{ key: 'expensive', name: 'Muy caro', color: 'orange' }]);
        expect(useToasts.getState().toasts[0]?.title).toBe('Guardado');
    });

    it('quitar uno que ya se usó lo archiva; uno propio que nadie usó se va, y uno archivado se puede volver a usar', async () => {
        const { put } = await show();
        await userEvent.click(screen.getByRole('button', { name: 'Quitar Agendó cita' }));
        expect(screen.getByText('2 archivados')).toBeInTheDocument();
        // El foco queda en la lista, no al comienzo de la página.
        expect(screen.getByRole('button', { name: 'Quitar Pidió hora' })).toHaveFocus();
        await userEvent.click(screen.getByRole('button', { name: 'Quitar Pidió hora' }));
        expect(screen.getByText('2 archivados')).toBeInTheDocument();
        expect(names()).toEqual(['Vendido', 'Cotizado']);
        await userEvent.click(screen.getByText('2 archivados'));
        await userEvent.click(screen.getByRole('button', { name: 'Volver a usar Muy caro' }));
        expect(names()).toEqual(['Vendido', 'Cotizado', 'Muy caro']);
        await userEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        expect(sent(put).outcomes.map((o) => [o.key, o.archived])).toEqual([['sold', false], ['quoted', false], ['expensive', false], ['own1', true]]);
    });

    it('uno nuevo queda listo para escribirle el nombre; con ocho no se ofrece otro y se dice por qué', async () => {
        const { put } = await show();
        for (const name of ['Uno', 'Dos', 'Tres', 'Cuatro']) {
            await userEvent.click(screen.getByRole('button', { name: 'Agregar resultado' }));
            await userEvent.keyboard(name);
        }
        expect(names()).toEqual(['Vendido', 'Cotizado', 'Agendó cita', 'Pidió hora', 'Uno', 'Dos', 'Tres', 'Cuatro']);
        expect(screen.getByRole('button', { name: 'Agregar resultado' })).toBeDisabled();
        expect(screen.getByText('Ya tienes 8, el máximo. Quita uno para agregar otro.')).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        // Sin clave: se la pone el hub. Cada uno empieza con un color que no se está usando.
        expect(sent(put).outcomes[4]).toEqual({ name: 'Uno', color: 'gray', archived: false });
        expect(new Set(sent(put).outcomes.filter((o) => !o.archived).map((o) => o.color)).size).toBe(8);
    });

    it('lo que el hub no acepta se dice en su campo, y se va al corregirlo', async () => {
        const { put } = await show();
        put.mockRejectedValueOnce(new ApiError(422, 'validation', 'Ya hay un resultado «Vendido».', { 'outcomes.1.name': 'Ya hay un resultado «Vendido».' }));
        const field = screen.getByRole('textbox', { name: 'Nombre del resultado 2' });
        await userEvent.clear(field);
        await userEvent.type(field, 'vendido');
        await userEvent.click(screen.getByRole('button', { name: 'Guardar cambios' }));
        await waitFor(() => expect(field).toHaveAccessibleDescription(/Ya hay un resultado «Vendido»\./));
        expect(field).toHaveAttribute('aria-invalid', 'true');
        await userEvent.type(field, ' con abono');
        expect(screen.queryByText('Ya hay un resultado «Vendido».')).toBeNull();
        // «Descartar» deja todo como estaba.
        await userEvent.click(screen.getByRole('button', { name: 'Descartar' }));
        expect(names()).toEqual(['Vendido', 'Cotizado', 'Agendó cita', 'Pidió hora']);
    });
});
