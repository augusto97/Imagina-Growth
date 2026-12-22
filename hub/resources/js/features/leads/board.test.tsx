import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { Board } from './Board';
import { closingZones } from './logic';
import type { BoardColumn, BoardResponse, LeadRow, Stage } from './types';

const workspace = {
    id: 'ws_1',
    name: 'Pinturas Andina',
    slug: 'andina',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useLeads', 'viewAllContacts'],
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@andina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const lead = (id: string, name: string, stage: string): LeadRow => ({
    id, stage, pipeline_id: null, contact: { id: `ct_${id}`, name, city: null }, service: null, value: '500000.00', currency: 'COP', owner: null, score: 40, temperature: 'warm',
    origin: 'form', channel: null, channel_label: null, next_step: null, next_step_at: null, stage_changed_at: null, first_response_at: null, last_activity_at: null, won_at: null, lost_at: null, lost_reason: null, created_at: null,
});

const STAGES: Stage[] = [
    { key: 'new', label: 'Nuevo', kind: 'open' },
    { key: 'contacted', label: 'Contactado', kind: 'open' },
    { key: 'quote', label: 'Cotización', kind: 'open' },
    { key: 'negotiation', label: 'Negociación', kind: 'open' },
    { key: 'scheduled', label: 'Agendado', kind: 'open' },
    { key: 'won', label: 'Ganado', kind: 'won' },
    { key: 'lost', label: 'Perdido', kind: 'lost' },
];

function board(): BoardResponse {
    const leads: Record<string, LeadRow[]> = { new: [lead('ld_1', 'Andrea Ruiz', 'new')], won: [lead('ld_2', 'Carlos Gómez', 'won')] };
    const columns: BoardColumn[] = STAGES.map((s) => ({ ...s, count: leads[s.key]?.length ?? 0, value: '0.00', leads: leads[s.key] ?? [] }));
    return { pipeline: { id: 'pl_1', name: 'Ventas', is_default: true, stages: STAGES }, currency: 'COP', columns };
}

/** El arrastre de jsdom no trae `dataTransfer`. */
const transfer = () => ({ dataTransfer: { setData: vi.fn(), getData: vi.fn(), effectAllowed: '', dropEffect: '' } });

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Ganado y Perdido al arrastrar (K9)', () => {
    it('las zonas son las etapas de cierre en su orden y sin la etapa de la tarjeta', () => {
        expect(closingZones(STAGES, 'new').map((s) => s.key)).toEqual(['won', 'lost']);
        expect(closingZones(STAGES, 'won').map((s) => s.key)).toEqual(['lost']);
        expect(closingZones(STAGES.filter((s) => s.kind === 'open'), 'new')).toEqual([]);
    });

    it('al arrastrar aparecen abajo; soltar en Ganado pide el valor y mueve el lead', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue(board());
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        render(wrap(<Board filters={{}} onOpen={() => undefined} onSeeAll={() => undefined} />));

        const card = (await screen.findByText('Andrea Ruiz')).closest('li');
        expect(card).not.toBeNull();
        expect(screen.queryByRole('group', { name: 'Suelta aquí para cerrar el lead' })).toBeNull();

        fireEvent.dragStart(card as HTMLElement, transfer());
        const zones = screen.getByRole('group', { name: 'Suelta aquí para cerrar el lead' });
        expect(within(zones).getByText('Ganado')).toBeInTheDocument();
        expect(within(zones).getByText('Perdido')).toBeInTheDocument();

        const won = screen.getByTestId('drop-won');
        fireEvent.dragOver(won, transfer());
        fireEvent.drop(won, transfer());
        fireEvent.dragEnd(card as HTMLElement, transfer());
        expect(screen.queryByRole('group', { name: 'Suelta aquí para cerrar el lead' })).toBeNull();

        const dialog = await screen.findByRole('dialog', { name: 'Marcar como ganado' });
        await user.click(within(dialog).getByRole('button', { name: 'Marcar ganado' }));
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/leads/ld_1/stage', { stage: 'won', value: '500000.00', lost_reason: undefined });
    });

    it('una tarjeta que ya está ganada solo ofrece Perdido', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(board());
        render(wrap(<Board filters={{}} onOpen={() => undefined} onSeeAll={() => undefined} />));

        const card = (await screen.findByText('Carlos Gómez')).closest('li');
        fireEvent.dragStart(card as HTMLElement, transfer());
        const zones = screen.getByRole('group', { name: 'Suelta aquí para cerrar el lead' });
        expect(within(zones).queryByText('Ganado')).toBeNull();
        expect(within(zones).getByText('Perdido')).toBeInTheDocument();
    });
});

describe('el periodo de los ganados y perdidos (0.81.0)', () => {
    it('la columna y el resumen dicen de cuándo son, y se puede cambiar', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue({ ...board(), closed: '30', closed_before: 12 });
        const onClosed = vi.fn();
        render(wrap(<Board filters={{}} onOpen={() => undefined} onSeeAll={() => undefined} onClosed={onClosed} />));
        const won = await screen.findByRole('region', { name: 'Ganado' });
        expect(within(won).getByText('Últimos 30 días')).toBeInTheDocument();
        expect(within(screen.getByRole('region', { name: 'Nuevo' })).queryByText('Últimos 30 días')).toBeNull();
        expect(screen.getByText('Hay 12 de antes')).toBeInTheDocument();
        await user.selectOptions(screen.getByRole('combobox', { name: 'Ganados y perdidos de' }), 'Todo el tiempo');
        expect(onClosed).toHaveBeenCalledWith('all');
    });

    it('sin nadie en el periodo pero con cerrados de antes, no dice que el embudo está sin estrenar', async () => {
        const none = board();
        vi.spyOn(api, 'get').mockResolvedValue({ ...none, columns: none.columns.map((c) => ({ ...c, count: 0, leads: [] })), closed: '30', closed_before: 3 });
        render(wrap(<Board filters={{}} onOpen={() => undefined} onSeeAll={() => undefined} onClosed={() => undefined} />));
        expect(await screen.findByText('Hay 3 de antes')).toBeInTheDocument();
        expect(screen.queryByText('Todavía no hay leads')).toBeNull();
    });
});
