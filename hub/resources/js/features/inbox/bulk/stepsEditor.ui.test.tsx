import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { QuickRepliesCard } from '../QuickReplies';
import type { QuickReply } from '../types';

/* «Y además» al crear o editar una respuesta rápida (0.88.0): qué se hace con el chat, con lo que ya no se puede a la vista. */

const workspace = (modules: string[] | undefined) =>
    ({ id: 'ws_1', name: 'Óptica Ver', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', role: 'owner', abilities: ['useInbox', 'manageInbox', 'useLeads'], modules }) as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', locale: 'es-CO' }, workspaces: [], require_two_factor: false } as never;
const person = (id: string, name: string) => ({ id, name, online: true, status: 'available', back_at: null, version: 'v1' });

const old: QuickReply = {
    id: 'qr_9', shortcut: 'mayorista', title: 'Mayorista', body: 'Hola, te paso con ventas por mayor.', attachment: null, location: null,
    steps: [{ type: 'labels', add: ['Mayorista'], remove: [] }, { type: 'assign', user: 'usr_9' }],
    does: [{ type: 'labels', text: 'etiqueta Mayorista', problem: null }, { type: 'assign', text: 'pasa a Carolina Ruiz', problem: 'Carolina Ruiz ya no está en el equipo' }],
};
const only: QuickReply = {
    id: 'qr_8', shortcut: 'logistica', title: 'Pasar a Logística', body: '', attachment: null, location: null,
    steps: [{ type: 'assign', team: 'itm_1' }], does: [{ type: 'assign', text: 'pasa a Logística', problem: null }],
};

const SOLD = { key: 'sold', name: 'Vendido', color: 'green' };
const RESOLVED = { key: 'resolved', name: 'Resuelto', color: 'teal' };
const EXPENSIVE = { key: 'expensive', name: 'Muy caro', color: 'orange' };

let replies: QuickReply[] = [];
let asks: 'ask' | 'skip' | 'required' = 'ask';

function mount(modules?: string[]) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace: workspace(modules), me }}>
                        <QuickRepliesCard />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>,
    );
    return userEvent.setup();
}

type User = ReturnType<typeof userEvent.setup>;
const press = (user: User, name: string) => user.click(screen.getByRole('button', { name }));
const addStep = async (user: User, name: string) => {
    await press(user, 'Agregar');
    await user.click(await screen.findByRole('menuitem', { name }));
};
const save = () => screen.getByRole<HTMLButtonElement>('button', { name: /Guardar/ });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    replies = [];
    asks = 'ask';
    Element.prototype.scrollIntoView = vi.fn();
    vi.spyOn(api, 'get').mockImplementation((path: string) => {
        if (path.endsWith('/inbox/quick-replies')) return Promise.resolve({ data: replies, meta: { variables: ['contacto.nombre'], max_bytes: 1024 } });
        if (path.endsWith('/inbox/agents')) return Promise.resolve({ data: [person('usr_2', 'Laura Restrepo'), person('usr_3', 'Mateo Cano')] });
        if (path.endsWith('/inbox/teams')) return Promise.resolve({ data: [{ id: 'itm_1', name: 'Logística', method: 'round_robin', mine: false, waiting: 0, members: [] }], max: 10 });
        if (path.endsWith('/inbox/labels')) return Promise.resolve({ data: ['Demorado', 'VIP'] });
        if (path.endsWith('/inbox/settings')) return Promise.resolve({ close: { mode: asks, outcomes: [SOLD, RESOLVED], archived: [EXPENSIVE] } });
        if (path.endsWith('/leads/settings')) {
            const stages = [{ key: 'new', label: 'Nuevo', kind: 'open' }, { key: 'offer', label: 'Cotización enviada', kind: 'open' }, { key: 'won', label: 'Ganado', kind: 'won' }, { key: 'lost', label: 'Perdido', kind: 'lost' }];
            return Promise.resolve({ pipelines: [{ id: 'lpl_1', name: 'Pacientes', is_default: true, stages }] });
        }
        return Promise.resolve(path === '/api/me' ? me : { data: [] });
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('«Y además» en Respuestas rápidas', () => {
    it('una respuesta sin mensaje se guarda con lo que hace: etiqueta, etapa, a quién pasa y cuándo vuelve', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(only);
        const user = mount(['services']);
        await press(user, 'Agregar respuesta');
        fireEvent.change(screen.getByLabelText('Atajo'), { target: { value: 'cotizado' } });
        expect(save()).toBeDisabled(); // ni mensaje ni nada que hacer

        await addStep(user, 'Poner etiquetas');
        const labels = await screen.findByRole('dialog', { name: 'Poner etiquetas' });
        await user.click(await within(labels).findByRole('checkbox', { name: 'VIP' }));
        await user.type(within(labels).getByRole('textbox'), 'Cotizado{Enter}{Escape}');
        const group = screen.getByRole('group', { name: 'Poner etiquetas' });
        expect(within(group).getAllByRole('listitem').map((li) => li.textContent)).toEqual(['VIP', 'Cotizado']);
        await user.click(within(group).getByRole('button', { name: 'Quitar VIP' }));

        await addStep(user, 'Cambiar la etapa');
        const stage = screen.getByRole('combobox', { name: 'Cambiar la etapa' });
        await waitFor(() => expect(within(stage).queryByRole('option', { name: 'Cotización enviada' })).not.toBeNull());
        // Ganado y perdido se marcan en el chat: piden el valor o el motivo.
        expect(within(stage).queryByRole('option', { name: 'Ganado' })).toBeNull();
        expect(save()).toBeDisabled(); // falta elegir la etapa
        await user.selectOptions(stage, 'Cotización enviada');

        await addStep(user, 'Pasar el chat');
        const who = screen.getByRole('combobox', { name: 'Pasar el chat' });
        await waitFor(() => expect(within(who).queryByRole('option', { name: 'Laura Restrepo' })).not.toBeNull());
        await user.selectOptions(who, 'Logística');

        await addStep(user, 'Cerrar el chat');
        expect(screen.getByRole('combobox', { name: 'Cerrar el chat' })).toBeInTheDocument();
        await addStep(user, 'Posponer el chat'); // uno u otro
        expect(screen.queryByRole('combobox', { name: 'Cerrar el chat' })).toBeNull();
        await user.selectOptions(screen.getByRole('combobox', { name: 'Posponer el chat' }), 'El lunes a las 9');

        await user.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post.mock.calls[0]?.[1]).toEqual({
            shortcut: 'cotizado', title: 'cotizado', body: '', location: null,
            steps: [
                { type: 'labels', add: ['Cotizado'], remove: [] },
                { type: 'stage', pipeline: 'lpl_1', stage: 'offer' },
                { type: 'assign', team: 'itm_1' },
                { type: 'snooze', preset: 'monday_9' },
            ],
        });
    });

    it('la lista dice qué hace cada una y cuál hay que revisar', async () => {
        replies = [only, old];
        mount();
        const row = async (title: string) => (await screen.findByText(title)).closest('li') as HTMLElement;
        expect(within(await row('/logistica · Pasar a Logística')).getByText('Sin mensaje: pasa a Logística')).toBeInTheDocument();
        const wholesale = await row('/mayorista · Mayorista');
        expect(within(wholesale).getByText('Y además: etiqueta Mayorista')).toBeInTheDocument();
        expect(within(wholesale).getByText('Revisa esta respuesta: Carolina Ruiz ya no está en el equipo')).toBeInTheDocument();
    });

    it('al editar dice qué falla; corregir el texto no exige tocarlo, y al cambiarlo se guarda', async () => {
        replies = [old];
        const put = vi.spyOn(api, 'put').mockResolvedValue(old);
        const user = mount();
        await user.click(await screen.findByRole('button', { name: 'Editar /mayorista' }));
        const who = screen.getByRole<HTMLSelectElement>('combobox', { name: 'Pasar el chat' });
        const steps = screen.getByRole('group', { name: 'Y además' });
        expect(within(steps).getByText('Carolina Ruiz ya no está en el equipo')).toBeInTheDocument();
        await waitFor(() => expect(within(who).queryByRole('option', { name: 'Mateo Cano' })).not.toBeNull());
        expect(who.value).toBe(''); // no aparece otra persona como si fuera la elegida

        fireEvent.change(screen.getByLabelText('Texto'), { target: { value: 'Hola, ya te atienden.' } });
        await user.click(save());
        await waitFor(() => expect(put).toHaveBeenCalledTimes(1));
        expect(put.mock.calls[0]?.[1]).toEqual({ shortcut: 'mayorista', title: 'Mayorista', body: 'Hola, ya te atienden.', location: null });

        await user.click(await screen.findByRole('button', { name: 'Editar /mayorista' }));
        const again = screen.getByRole('combobox', { name: 'Pasar el chat' });
        await user.selectOptions(again, 'Mateo Cano');
        expect(within(screen.getByRole('group', { name: 'Y además' })).queryByText('Carolina Ruiz ya no está en el equipo')).toBeNull();
        await press(user, 'Quitar «Poner etiquetas»');
        await user.click(save());
        await waitFor(() => expect(put).toHaveBeenCalledTimes(2));
        expect(put.mock.calls[1]?.[1]).toMatchObject({ steps: [{ type: 'assign', user: 'usr_3' }] });
    });

    it('con un archivo nuevo, los pasos van en la misma petición; sin embudo en el plan, no se ofrece la etapa', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(only);
        const user = mount(['inbox']);
        await press(user, 'Agregar respuesta');
        fireEvent.change(screen.getByLabelText('Atajo'), { target: { value: 'catalogo' } });
        fireEvent.change(screen.getByTestId('qr-file'), { target: { files: [new File(['%PDF-1.4'], 'catalogo.pdf', { type: 'application/pdf' })] } });
        await press(user, 'Agregar');
        expect(screen.getAllByRole('menuitem').map((m) => m.textContent)).toEqual(['Poner etiquetas', 'Quitar etiquetas', 'Pasar el chat', 'Posponer el chat', 'Cerrar el chat']);
        await user.click(screen.getByRole('menuitem', { name: 'Cerrar el chat' }));
        await user.click(save());
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        const form = post.mock.calls[0]?.[1] as FormData;
        expect(JSON.parse(form.get('steps') as string)).toEqual([{ type: 'close' }]);
    });

    it('cerrar puede decir cómo terminó; si el negocio lo pide, no se guarda sin elegirlo', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue(only);
        const user = mount();
        await press(user, 'Agregar respuesta');
        fireEvent.change(screen.getByLabelText('Atajo'), { target: { value: 'gracias' } });
        fireEvent.change(screen.getByLabelText('Texto'), { target: { value: 'Gracias por tu compra.' } });
        await addStep(user, 'Cerrar el chat');
        const ending = screen.getByRole('combobox', { name: 'Cerrar el chat' });
        await waitFor(() => expect(within(ending).getAllByRole('option').map((o) => o.textContent)).toEqual(['Sin decir cómo terminó', 'Vendido', 'Resuelto']));
        expect(save()).toBeEnabled();
        await user.selectOptions(ending, 'Vendido');
        await user.click(save());
        await waitFor(() => expect(post.mock.calls[0]?.[1]).toMatchObject({ steps: [{ type: 'close', outcome: 'sold' }] }));

        cleanup();
        asks = 'required';
        const again = mount();
        await press(again, 'Agregar respuesta');
        fireEvent.change(screen.getByLabelText('Atajo'), { target: { value: 'cerrar' } });
        await addStep(again, 'Cerrar el chat');
        const must = screen.getByRole<HTMLSelectElement>('combobox', { name: 'Cerrar el chat' });
        await waitFor(() => expect(within(must).queryByRole('option', { name: 'Elige cómo termina' })).not.toBeNull());
        expect(must.value).toBe('');
        expect(save()).toBeDisabled();
        await again.selectOptions(must, 'Resuelto');
        expect(save()).toBeEnabled();
    });

    it('la que cierra con un resultado archivado dice cuál es y deja escoger otro', async () => {
        replies = [{ ...old, steps: [{ type: 'close', outcome: 'expensive' }], does: [{ type: 'close', text: 'se cierra como Muy caro', problem: 'El resultado Muy caro ya no está en la lista' }] }];
        const user = mount();
        await user.click(await screen.findByRole('button', { name: 'Editar /mayorista' }));
        const ending = screen.getByRole<HTMLSelectElement>('combobox', { name: 'Cerrar el chat' });
        await waitFor(() => expect(within(ending).getAllByRole('option').map((o) => o.textContent)).toEqual(['Sin decir cómo terminó', 'Vendido', 'Resuelto', 'Muy caro']));
        expect(ending.value).toBe('expensive');
        expect(screen.getByText('El resultado Muy caro ya no está en la lista')).toBeInTheDocument();
        await user.selectOptions(ending, 'Vendido');
        expect(screen.queryByText('El resultado Muy caro ya no está en la lista')).toBeNull();
    });
});
