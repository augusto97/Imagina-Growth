import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { NO_CLOSED_CHATS } from './outcomes.fixtures';
import { OutcomesMetrics } from './OutcomesMetrics';
import type { CloseMode, OutcomeStats } from './types';

/* «Cómo terminaron los chats» en Métricas (0.88.0): cada cifra abre esos mismos chats. */

const STATS: OutcomeStats = {
    from: '2026-11-25',
    to: '2026-12-24',
    since: '2026-01-05',
    total: 1234,
    outcomes: [
        { key: 'sold', name: 'Vendido', color: 'green', archived: false },
        { key: 'quoted', name: 'Cotizado', color: 'blue', archived: false },
        { key: 'resolved', name: 'Resuelto', color: 'purple', archived: false },
    ],
    people: [
        { id: 'usr_1', name: 'Laura Gómez' },
        { id: 'usr_9', name: null },
        { id: 'ai', name: null },
        { id: 'system', name: null },
    ],
    channels: ['whatsapp', 'web'],
    cells: [
        { outcome: 'sold', by: 'usr_1', channel: 'whatsapp', chats: 1000 },
        { outcome: 'quoted', by: 'usr_1', channel: 'web', chats: 200 },
        { outcome: null, by: 'usr_9', channel: 'whatsapp', chats: 30 },
        { outcome: 'quoted', by: 'ai', channel: 'web', chats: 3 },
        { outcome: 'sold', by: 'system', channel: 'web', chats: 1 },
    ],
};

async function show(stats: OutcomeStats, { mode = 'ask', abilities = ['useInbox', 'viewAllContacts', 'manageInbox'] }: { mode?: CloseMode; abilities?: string[] } = {}) {
    vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.includes('/inbox/outcomes/stats') ? stats : { close: { mode, outcomes: [], archived: [] } }));
    const onShow = vi.fn();
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: { id: 'ws_1', locale: 'es-CO', abilities } as unknown as Workspace } as never}>
                    <TooltipProvider>
                        <OutcomesMetrics period={{ days: 30 }} onShow={onShow} />
                    </TooltipProvider>
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    await screen.findByText(stats.total > 0 ? /No suma ventas/ : /aquí ves cómo terminó|no se cerró ningún chat/);
    return onShow;
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('«Cómo terminaron los chats»', () => {
    it('cuántos y qué parte, solo los que tienen alguno, y cada cifra abre esos chats', async () => {
        const onShow = await show(STATS);
        expect(vi.mocked(api.get).mock.calls.some(([p]) => p.endsWith('/inbox/outcomes/stats?days=30'))).toBe(true);
        expect(screen.getByText('1.234 chats')).toBeInTheDocument();
        expect(screen.getAllByRole('listitem').map((li) => li.textContent)).toEqual(['Vendido1.001 · 81%', 'Cotizado203 · 16%', 'Sin resultado30 · 2%']);
        expect(screen.queryByText(/Se cuenta desde/)).toBeNull();
        await userEvent.click(screen.getByRole('button', { name: 'Cotizado: 203 chats, 16%. Verlos' }));
        expect(onShow).toHaveBeenLastCalledWith({ status: 'all', widened: true, outcome: 'quoted', outcomeName: 'Cotizado', closed_from: '2026-11-25', closed_to: '2026-12-24' });
    });

    it('por persona dice quién cerró, también la IA, la inactividad y quien ya no está', async () => {
        const onShow = await show(STATS);
        await userEvent.click(screen.getByRole('radio', { name: 'Por persona' }));
        expect(screen.getByText(/Cada chat cuenta para quien lo cerró/)).toBeInTheDocument();
        for (const name of ['Laura Gómez', 'Alguien que ya no está', 'La IA', 'Por inactividad']) expect(screen.getByText(name)).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Laura Gómez, Vendido: 1.000 chats, 83%. Verlos' }));
        expect(onShow).toHaveBeenLastCalledWith(expect.objectContaining({ outcome: 'sold', closed_by: 'usr_1', closedByName: 'Laura Gómez' }));
        await userEvent.click(screen.getByRole('button', { name: 'La IA: 3 chats. Verlos' }));
        expect(onShow.mock.lastCall?.[0]).toMatchObject({ closed_by: 'ai' });
        expect(onShow.mock.lastCall?.[0]).not.toHaveProperty('outcome');
    });

    it('por canal', async () => {
        const onShow = await show(STATS);
        await userEvent.click(screen.getByRole('radio', { name: 'Por canal' }));
        await userEvent.click(screen.getByRole('button', { name: 'Chat de la web, Vendido: 1 chat, 0%. Verlo' }));
        expect(onShow.mock.lastCall?.[0]).toMatchObject({ channel: 'web', outcome: 'sold' });
    });

    it('con una sola persona y un solo canal no hay qué comparar', async () => {
        await show({ ...STATS, total: 4, people: [{ id: 'usr_1', name: 'Laura Gómez' }], channels: ['whatsapp'], cells: [{ outcome: 'sold', by: 'usr_1', channel: 'whatsapp', chats: 4 }] });
        expect(screen.queryByRole('radiogroup')).toBeNull();
    });

    it('a quien solo ve sus chats se le dice que son los suyos', async () => {
        await show(STATS, { abilities: ['useInbox'] });
        expect(screen.getByText(/De los chats que llevas\./)).toBeInTheDocument();
    });

    it('recién actualizada no dice que no se cerró nada: dice desde cuándo se cuenta', async () => {
        await show({ ...STATS, since: '2026-12-20' });
        expect(screen.getByText(/Se cuenta desde el 20 de diciembre de 2026: los que se cerraron antes no dicen cómo terminaron\./)).toBeInTheDocument();
        cleanup();
        await show({ ...NO_CLOSED_CHATS, since: null });
        expect(screen.getByText(/Cuando tu equipo o la IA cierren un chat, aquí ves cómo terminó/)).toBeInTheDocument();
        expect(screen.queryByText(/no se cerró ningún chat/)).toBeNull();
        cleanup();
        await show({ ...NO_CLOSED_CHATS, since: '2026-12-26' });
        expect(screen.getByText(/Se cuenta desde el 26 de diciembre de 2026/)).toBeInTheDocument();
        expect(screen.queryByText(/no se cerró ningún chat/)).toBeNull();
    });

    it('sin chats cerrados explica qué va a salir; si no se pregunta, quien administra lo puede prender', async () => {
        await show(NO_CLOSED_CHATS, { mode: 'skip' });
        expect(screen.getByText(/En estas fechas no se cerró ningún chat/)).toBeInTheDocument();
        const note = screen.getByText(/Hoy tu equipo cierra sin que se le pregunte/);
        expect(within(note).getByRole('link', { name: 'Preguntar cómo terminan' })).toHaveAttribute('href', '/w/ws_1/bandeja?tab=ajustes#al-cerrar');
    });
});
