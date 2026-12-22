import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import DisconnectDialog from './dialogs/DisconnectDialog';

/* Antes de desconectar un canal se ve qué deja de enviar (0.78.0). */

const workspace = { id: 'ws_1', name: 'Moda Andina', locale: 'es-CO', abilities: ['manageWorkspace'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const onClose = vi.fn();

function show() {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <DisconnectDialog account={{ id: 'cha_1', display_name: 'Ventas' }} comesBack={false} onClose={onClose} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('desconectar un canal', () => {
    it('lista lo que deja de enviar y espera a saberlo antes de dejar confirmar', async () => {
        const names = ['Bienvenida', 'Carrito', 'Cumpleaños', 'Regreso', 'Reseña', 'Segunda compra', 'Pago pendiente'];
        const get = vi.spyOn(api, 'get').mockResolvedValue({ flows: names.map((name, i) => ({ id: `flw_${i}`, name })), campaigns: [{ id: 'cmp_1', name: 'Viernes de ofertas' }] });
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true });
        show();
        const dialog = screen.getByRole('dialog', { name: '¿Desconectar Ventas?' });
        expect(within(dialog).getByRole<HTMLButtonElement>('button', { name: 'Desconectar' }).disabled).toBe(true);
        expect(await within(dialog).findByText('7 automatizaciones activas:')).toBeTruthy();
        expect(get.mock.calls[0]?.[0]).toBe('/api/w/ws_1/channels/cha_1/usage');
        expect(within(dialog).getByText('Carrito')).toBeTruthy();
        expect(within(dialog).queryByText('Pago pendiente')).toBeNull();
        expect(within(dialog).getByText('y 2 más')).toBeTruthy();
        expect(within(dialog).getByText('1 campaña por enviar:')).toBeTruthy();
        expect(remove).not.toHaveBeenCalled();

        await userEvent.click(within(dialog).getByRole('button', { name: 'Desconectar' }));
        await waitFor(() => expect(remove).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1'));
        await waitFor(() => expect(onClose).toHaveBeenCalled());
    });

    it('si no se pudo revisar, lo dice y no deja a la persona atascada', async () => {
        vi.spyOn(api, 'get').mockRejectedValue(new Error('sin red'));
        show();
        expect(await screen.findByText(/No pudimos revisar/)).toBeTruthy();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Desconectar' }).disabled).toBe(false);
    });
});
