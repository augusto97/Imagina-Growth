import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import es from '@/locales/es-CO/channels.json';
import { SuppressionsTab } from './SuppressionsTab';

vi.mock('@/hooks/useWorkspace', () => ({ useWorkspace: () => ({ workspace: { id: 'ws_1', locale: 'es-CO', country: 'CO', timezone: 'America/Bogota' } }), useCan: () => true }));

afterEach(() => vi.restoreAllMocks());

const row = (id: number, reason: string, name: string, locked: string | null = null) => ({ id, channel: 'whatsapp', reason, created_at: '2026-12-01T10:00:00Z', locked, contact: { id: `ct_${id}`, name, value: '+57 *** 67' } });

describe('Supresión (0.81.0)', () => {
    it('pregunta antes de quitar, con lo que implica, y no deja quitar lo que pidió la persona', async () => {
        vi.spyOn(api, 'get').mockResolvedValue({ data: [row(1, 'rne', 'Ana'), row(2, 'unsubscribe', 'Luz', 'person')], meta: { total: 2, page: 1, last_page: 1 }, imports: [] });
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true });
        const user = userEvent.setup();
        render(
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                <MemoryRouter>
                    <SuppressionsTab />
                </MemoryRouter>
            </QueryClientProvider>,
        );
        expect(await screen.findByText(/Lo pidió la persona/)).toBeInTheDocument();
        // Solo la de Ana se puede quitar.
        await user.click(screen.getByRole('button', { name: 'Quitar' }));
        const dialog = await screen.findByRole('alertdialog', { name: '¿Volver a escribirle a Ana?' });
        expect(within(dialog).getByText(/Registro de Números Excluidos/)).toBeInTheDocument();
        expect(remove).not.toHaveBeenCalled();
        await user.click(within(dialog).getByRole('button', { name: 'Quitar' }));
        expect(remove).toHaveBeenCalledWith('/api/w/ws_1/suppressions/1');
    });

    it('cada motivo dice qué pasa al quitarlo', () => {
        const { confirm, reasons } = es.channels.suppressions;
        for (const reason of Object.keys(reasons)) {
            if (reason !== 'complaint') expect(confirm[reason as keyof typeof confirm]).toBeTruthy();
        }
    });
});
