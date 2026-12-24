import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import type { LeadRow, Stage } from '../types';
import { useStageMove } from '../useStageMove';
import type { AskField, Asks } from './types';

/* Lo que falta para pasar a una etapa (0.92.0): sale al mover, ya escrito, y nunca traba. */

const workspace = { id: 'ws_1', name: 'Pinturas Andina', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', abilities: ['useLeads'] } as unknown as Workspace;
const STAGES: Stage[] = [
    { key: 'new', label: 'Nuevo', kind: 'open' },
    { key: 'offer', label: 'Propuesta', kind: 'open' },
    { key: 'won', label: 'Compró', kind: 'won' },
];
const lead = { id: 'ld_1', stage: 'new', value: null, won_at: null, contact: { id: 'ct_1', name: 'Andrea Ruiz', city: null } } as LeadRow;
const URL = '/api/w/ws_1/leads/ld_1/stage';

const field = (key: string, label: string, more: Partial<AskField> = {}): AskField => ({ key, label, type: 'text', options: [], must: true, value: null, at: null, quote: null, from: null, ...more });
const needs = (fields: AskField[], errors: Record<string, string> = {}) => {
    const asks: Asks = { stage: 'offer', label: 'Propuesta', kind: 'open', fields };
    return new ApiError(422, 'validation', 'Para pasar a «Propuesta» falta un dato.', { asks: 'Para pasar a «Propuesta» falta un dato.', ...errors }, { asks });
};

const painted = vi.fn();
const back = vi.fn();

function Mover({ optimistic }: { optimistic?: boolean }) {
    const { request, dialog } = useStageMove(
        STAGES,
        optimistic
            ? (l, s) => {
                  painted(l.id, s.key);
                  return back;
              }
            : undefined,
    );
    return (
        <>
            <button onClick={() => request(lead, STAGES[1] as Stage)}>mover</button>
            {dialog}
        </>
    );
}

function open(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return userEvent.setup();
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    painted.mockClear();
    back.mockClear();
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('al mover la tarjeta sale solo lo que falta', () => {
    it('ya escrito con lo que dijo el cliente, su frase debajo, y se confirma con Enter', async () => {
        const post = vi
            .spyOn(api, 'post')
            .mockRejectedValueOnce(needs([field('value', 'Valor', { type: 'money', value: '2500000.00', quote: 'tengo 2 millones y medio', from: 'customer' }), field('city', 'Ciudad', { value: 'Cali', quote: 'es acá en Cali', from: 'customer' })]))
            .mockResolvedValue({});
        const user = open(<Mover optimistic />);
        await user.click(screen.getByRole('button', { name: 'mover' }));

        const sheet = await screen.findByRole('dialog', { name: 'Para pasar a «Propuesta»' });
        // La tarjeta volvió a su lugar mientras se confirma.
        expect(back).toHaveBeenCalledTimes(1);
        expect(within(sheet).getByText('Esto es lo que se sabe de Andrea Ruiz. Revísalo y confirma.')).toBeInTheDocument();
        expect(within(sheet).getByLabelText('Ciudad')).toHaveValue('Cali');
        expect(within(sheet).getByLabelText('Ciudad')).toHaveAccessibleDescription('Dijo: «es acá en Cali»');
        expect(within(sheet).getByRole('button', { name: 'Mover a «Propuesta»' })).toHaveFocus();
        await user.keyboard('{Enter}');

        await waitFor(() => expect(post).toHaveBeenLastCalledWith(URL, { stage: 'offer', value: undefined, lost_reason: undefined, fill: { value: '2500000', city: 'Cali', offered: ['value', 'city'] } }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(painted).toHaveBeenCalledTimes(2);
        expect(useToasts.getState().toasts.at(-1)).toMatchObject({ title: 'Ahora está en «Propuesta»', action: { label: 'Deshacer' } });
    });

    it('lo que prometió el negocio no sale como si lo hubiera dicho el cliente', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(needs([field('next_step', 'Próximo paso', { type: 'step', value: 'Mandarle el plan', quote: 'Mañana te mando el plan' })]));
        open(<Mover />);
        await userEvent.click(screen.getByText('mover'));
        expect(await screen.findByText('En el chat: «Mañana te mando el plan»')).toBeInTheDocument();
        expect(screen.queryByText(/Dijo:/)).toBeNull();
    });

    it('un rango no se vuelve un valor: queda en blanco con la frase, y al guardar vacío dice cómo seguir', async () => {
        const post = vi.spyOn(api, 'post').mockRejectedValueOnce(needs([field('value', 'Valor', { type: 'money', quote: 'entre 2 y 3 palos', from: 'customer' }), field('need', 'Lo que necesita', { must: false })]));
        const user = open(<Mover />);
        await user.click(screen.getByRole('button', { name: 'mover' }));

        const sheet = await screen.findByRole('dialog', { name: 'Para pasar a «Propuesta»' });
        const value = within(sheet).getByLabelText('Valor');
        expect(value).toHaveValue('');
        expect(value).toHaveFocus();
        expect(within(sheet).getByText('Dijo: «entre 2 y 3 palos»')).toBeInTheDocument();
        await user.click(within(sheet).getByRole('button', { name: 'Mover a «Propuesta»' }));
        expect(within(sheet).getByText('Falta este dato. Si todavía no lo sabes, usa «Moverla sin esto».')).toBeInTheDocument();
        expect(value).toBeInvalid();
        expect(post).toHaveBeenCalledTimes(1);
    });

    it('«Moverla sin esto» la mueve y no da por confirmado lo que solo se propuso', async () => {
        const post = vi
            .spyOn(api, 'post')
            .mockRejectedValueOnce(needs([field('value', 'Valor', { type: 'money' }), field('city', 'Ciudad', { value: 'Cali', quote: 'acá en Cali', from: 'customer' }), field('timing', 'Para cuándo', { must: false })]))
            .mockResolvedValue({});
        const user = open(<Mover />);
        await user.click(screen.getByRole('button', { name: 'mover' }));
        const sheet = await screen.findByRole('dialog', { name: 'Para pasar a «Propuesta»' });
        await user.type(within(sheet).getByLabelText(/^Para cuándo/), 'en diciembre');
        await user.click(within(sheet).getByRole('button', { name: 'Moverla sin esto' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith(URL, { stage: 'offer', value: undefined, lost_reason: undefined, fill: { timing: 'en diciembre' }, anyway: true }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    });

    it('si solo faltan los que son «si lo sabe», se puede dejar todo en blanco', async () => {
        const post = vi
            .spyOn(api, 'post')
            .mockRejectedValueOnce(needs([field('city', 'Ciudad', { must: false })]))
            .mockResolvedValue({});
        const user = open(<Mover />);
        await user.click(screen.getByRole('button', { name: 'mover' }));
        const sheet = await screen.findByRole('dialog', { name: 'Antes de pasar a «Propuesta»' });
        expect(within(sheet).queryByRole('button', { name: 'Moverla sin esto' })).toBeNull();
        await user.click(within(sheet).getByRole('button', { name: 'Mover a «Propuesta»' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith(URL, { stage: 'offer', value: undefined, lost_reason: undefined, fill: { city: null } }));
    });
});

describe('cuando el servidor no lo acepta', () => {
    it('sin red no se pierde lo escrito; un error queda en su campo', async () => {
        const post = vi
            .spyOn(api, 'post')
            .mockRejectedValueOnce(needs([field('city', 'Ciudad'), field('custom.metros', 'Metros', { type: 'number' })]))
            .mockRejectedValueOnce(new ApiError(0, 'network', 'No hay conexión.'))
            .mockRejectedValueOnce(new ApiError(422, 'validation', 'Metros: Escribe un número.', { 'fill.custom.metros': 'Metros: Escribe un número.' }));
        const user = open(<Mover />);
        await user.click(screen.getByRole('button', { name: 'mover' }));
        const sheet = await screen.findByRole('dialog', { name: 'Para pasar a «Propuesta»' });
        await user.type(within(sheet).getByLabelText('Ciudad'), 'Cali');
        await user.type(within(sheet).getByLabelText('Metros'), 'cuarenta');
        await user.keyboard('{Enter}');
        await waitFor(() => expect(post).toHaveBeenCalledTimes(2));
        expect(within(sheet).getByLabelText('Ciudad')).toHaveValue('Cali');
        await waitFor(() => expect(within(sheet).getByRole('button', { name: 'Mover a «Propuesta»' })).toBeEnabled());
        await user.click(within(sheet).getByRole('button', { name: 'Mover a «Propuesta»' }));
        expect(await within(sheet).findByText('Metros: Escribe un número.')).toBeInTheDocument();
        expect(within(sheet).getByLabelText('Metros')).toBeInvalid();
    });

    it('si alguien cambió lo que pide la etapa, vuelve a preguntar con lo que ya se escribió', async () => {
        vi.spyOn(api, 'post')
            .mockRejectedValueOnce(needs([field('city', 'Ciudad')]))
            .mockRejectedValueOnce(needs([field('city', 'Ciudad'), field('timing', 'Para cuándo')]));
        const user = open(<Mover />);
        await user.click(screen.getByRole('button', { name: 'mover' }));
        const sheet = await screen.findByRole('dialog', { name: 'Para pasar a «Propuesta»' });
        await user.type(within(sheet).getByLabelText('Ciudad'), 'Cali{Enter}');
        expect(await within(sheet).findByLabelText('Para cuándo')).toHaveValue('');
        expect(within(sheet).getByLabelText('Ciudad')).toHaveValue('Cali');
    });

    it('si mientras tanto lo ganó un pago, pregunta antes de sacarlo de ahí', async () => {
        const post = vi
            .spyOn(api, 'post')
            .mockRejectedValueOnce(needs([field('city', 'Ciudad')]))
            .mockRejectedValueOnce(new ApiError(422, 'validation', 'Ya está ganado.', { leave_won: 'Ya está ganado.' }))
            .mockResolvedValue({});
        const user = open(<Mover />);
        await user.click(screen.getByRole('button', { name: 'mover' }));
        const sheet = await screen.findByRole('dialog', { name: 'Para pasar a «Propuesta»' });
        await user.type(within(sheet).getByLabelText('Ciudad'), 'Cali{Enter}');
        const leave = await screen.findByRole('dialog', { name: '¿Sacarlo de «Compró»?' });
        await user.click(within(leave).getByRole('button', { name: 'Mover a «Propuesta»' }));
        await waitFor(() => expect(post).toHaveBeenLastCalledWith(URL, { stage: 'offer', value: undefined, lost_reason: undefined, fill: { city: 'Cali' }, leave_won: true }));
    });
});
