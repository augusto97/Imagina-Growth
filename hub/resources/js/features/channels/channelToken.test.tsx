import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { AccountCard } from './AccountCard';
import type { ChannelAccount } from './api';

/* «Cambiar token» y «Comprobar conexión» en la tarjeta del canal (0.77.0). */

const workspace = { id: 'ws_1', name: 'Moda Andina', locale: 'es-CO', role: 'owner', abilities: ['viewWorkspace', 'manageWorkspace', 'manageMarketing'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@a.co', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const account = (over: Partial<ChannelAccount> = {}) =>
    ({
        id: 'cha_1', channel: 'whatsapp', provider: 'meta_cloud', display_name: 'Ventas', identity: '+57 300 000 0000', status: 'active', is_default: true, quality_rating: 'GREEN',
        messaging_limit_tier: null, last_error: null, can_change_token: true, risk_accepted_at: null, from_email: null, from_name: null, reply_to: null, domain: null, warmup: null, caps: null,
        capabilities: { official: true, marketing: true, templates: true, free_text: true, media: true, buttons: true, rate_per_second: 80 }, webhook_url: null, created_at: null, ...over,
    }) as unknown as ChannelAccount;

function show(over: Partial<ChannelAccount> = {}) {
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <AccountCard account={account(over)} onTest={vi.fn()} onDns={vi.fn()} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

const toasts = () => useToasts.getState().toasts;

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    vi.spyOn(api, 'get').mockResolvedValue({ data: [] });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('«Cambiar token» de una conexión hecha a mano', () => {
    it('con un aviso lo ofrece en la tarjeta, lo manda sin espacios y no lo deja a la vista', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: account(), warning: null });
        show({ last_error: 'Session has expired. Si sigue igual, toca «Cambiar token» y pega uno nuevo.' });
        await userEvent.click(screen.getByRole('button', { name: 'Cambiar token' }));
        const dialog = await screen.findByRole('dialog', { name: 'Cambiar el token de Ventas' });
        const field = within(dialog).getByLabelText('Token nuevo');
        expect(field.getAttribute('type')).toBe('password');
        await userEvent.type(field, ' EAAB-token-nuevo-12345678 ');
        await userEvent.click(within(dialog).getByRole('button', { name: 'Probar y guardar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1/token', { access_token: 'EAAB-token-nuevo-12345678' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
        expect(toasts()[0]).toMatchObject({ tone: 'success', title: 'Token cambiado: la conexión funciona' });
    });

    it('una conexión de un clic no lo ofrece', async () => {
        show({ can_change_token: false, last_error: 'Algo falló' });
        await userEvent.click(screen.getByRole('button', { name: 'Más acciones' }));
        expect(await screen.findByRole('menuitem', { name: 'Comprobar conexión y plantillas' })).toBeTruthy();
        expect(screen.queryByText('Cambiar token')).toBeNull();
    });
});

describe('«Comprobar conexión»', () => {
    it('no dice que está bien si Meta no dejó suscribir', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: account({ last_error: 'No pudimos suscribir la cuenta' }), templates: 3 });
        show();
        const check = async () => {
            await userEvent.click(screen.getByRole('button', { name: 'Más acciones' }));
            await userEvent.click(await screen.findByRole('menuitem', { name: 'Comprobar conexión y plantillas' }));
        };
        await check();
        await waitFor(() => expect(toasts()[0]).toMatchObject({ tone: 'error', title: 'Hay algo por arreglar', description: 'No pudimos suscribir la cuenta' }));

        useToasts.setState({ toasts: [] });
        post.mockResolvedValue({ data: account(), templates: 3 });
        await check();
        await waitFor(() => expect(toasts()[0]).toMatchObject({ tone: 'success', title: 'Conexión comprobada: 3 plantillas' }));
    });
});

it('«Cambiar nombre» guarda el nombre nuevo sin tocar la conexión (0.78.0)', async () => {
    const patch = vi.spyOn(api, 'patch').mockResolvedValue({ data: account({ display_name: 'Soporte' }) });
    show({ display_name: 'WhatsApp (Imagina Whats)' });
    await userEvent.click(screen.getByRole('button', { name: 'Más acciones' }));
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Cambiar nombre' }));
    const dialog = await screen.findByRole('dialog', { name: 'Cambiar el nombre del canal' });
    const field = within(dialog).getByLabelText('Nombre');
    await userEvent.clear(field);
    expect(within(dialog).getByRole('button', { name: 'Guardar cambios' })).toBeDisabled();
    await userEvent.type(field, ' Soporte ');
    await userEvent.click(within(dialog).getByRole('button', { name: 'Guardar cambios' }));
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/api/w/ws_1/channels/cha_1', { display_name: 'Soporte' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
});
