import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { keys } from '@/api/queries';
import type { Me } from '@/api/types';
import { loadTexts } from '@/lib/i18n';

/* Conectar un sitio que cambió de dirección (0.84.0, S37): se pregunta si es uno de los que ya están, para no duplicar sus ventas. */

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api }));
const { ConnectPage } = await import('./ConnectPage');
const { ConnectCodePanel } = await import('./ConnectCodePanel');

const old = { id: 'st_old', name: 'Pinturas La 14', address: 'vieja.co', platform: 'woocommerce', status: 'connected', removed: false, last_event_at: '2026-12-20T10:00:00Z', orders: 1250 };
const me = {
    user: { id: 'usr_1', name: 'Laura', email: 'l@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [{ id: 'ws_a', name: 'Pinturas La 14', abilities: ['manageSites'], requires_two_factor: false, role: 'owner', country: 'CO', currency: 'COP', locale: 'es-CO', timezone: 'America/Bogota' }],
    require_two_factor: false,
} as unknown as Me;

function client() {
    const c = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    c.setQueryDefaults(keys.me, { staleTime: Infinity });
    c.setQueryData(keys.me, me);
    return c;
}
const page = () =>
    render(
        <QueryClientProvider client={client()}>
            <MemoryRouter initialEntries={['/connect?site=https%3A%2F%2Fnueva.co&nonce=abc&return=https%3A%2F%2Fnueva.co%2Fwp-admin&name=Pinturas']}>
                <ConnectPage />
            </MemoryRouter>
        </QueryClientProvider>,
    );
const panel = () =>
    render(
        <QueryClientProvider client={client()}>
            <ConnectCodePanel workspaceId="ws_a" waiting={false} store />
        </QueryClientProvider>,
    );

beforeEach(async () => {
    await loadTexts(['connect']);
    api.get.mockReset();
    api.post.mockReset().mockResolvedValue({ code: 'IGR-7K2Q', expires_at: new Date(Date.now() + 600_000).toISOString() });
});
afterEach(cleanup);

it('una dirección nueva en un negocio que ya tiene otra: pregunta si es la misma y manda la respuesta', async () => {
    api.get.mockResolvedValue({ known: false, candidates: [old] });
    page();
    const same = await screen.findByRole('radio', { name: /Pinturas La 14.*vieja\.co/ });
    expect(api.get).toHaveBeenCalledWith('/api/w/ws_a/sites/connect-options?site_url=https%3A%2F%2Fnueva.co', expect.anything());
    expect(screen.getByRole('group', { name: '¿Es una de estas con otra dirección?' })).toBeInTheDocument();
    expect(same.closest('label')).toHaveTextContent('1.250 pedidos');
    expect(same).not.toBeChecked();
    expect(screen.getByRole('radio', { name: /No, es otro sitio/ })).not.toBeChecked();
    expect(screen.getByRole('button', { name: /Conectar/ })).toBeDisabled();
    fireEvent.click(same);
    fireEvent.click(screen.getByRole('button', { name: /Conectar/ }));
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/api/w/ws_a/sites/connect-codes', expect.objectContaining({ site_url: 'https://nueva.co', same_as: 'st_old' })));
});

it('si ya se conoce la dirección, o no hay otro sitio, se conecta sin preguntar', async () => {
    api.get.mockResolvedValue({ known: true, candidates: [] });
    page();
    await waitFor(() => expect(screen.getByRole('button', { name: /Conectar/ })).toBeEnabled());
    expect(screen.queryByRole('radio', { name: /No, es otro sitio/ })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: /Conectar/ }));
    await waitFor(() => expect(api.post).toHaveBeenCalled());
    expect(api.post.mock.calls[0]?.[1]).not.toHaveProperty('same_as');
});

it('si no se puede averiguar, tampoco se bloquea la conexión', async () => {
    api.get.mockRejectedValue(new Error('sin red'));
    page();
    await waitFor(() => expect(screen.getByRole('button', { name: /Conectar/ })).toBeEnabled());
});

it('con un código, primero responde y después sale el código', async () => {
    api.get.mockResolvedValue({ known: false, candidates: [{ ...old, removed: true }] });
    panel();
    const fresh = await screen.findByRole('radio', { name: /No, es otro sitio/ });
    expect(screen.getByRole('radio', { name: /vieja\.co/ }).closest('label')).toHaveTextContent('Lo quitaste');
    expect(api.post).not.toHaveBeenCalled();
    fireEvent.click(fresh);
    expect(await screen.findByTestId('connect-code')).toHaveTextContent('IGR-7K2Q');
    expect(api.post).toHaveBeenCalledWith('/api/w/ws_a/sites/connect-codes', { same_as: 'new' });
});

it('el primer sitio de un negocio recibe su código de una vez', async () => {
    api.get.mockResolvedValue({ known: false, candidates: [] });
    panel();
    expect(await screen.findByTestId('connect-code')).toBeInTheDocument();
    expect(api.post).toHaveBeenCalledWith('/api/w/ws_a/sites/connect-codes', {});
});

it('una web con el código no dice «0 pedidos» ni repite su dirección', async () => {
    api.get.mockResolvedValue({ known: false, candidates: [{ ...old, id: 'st_line', name: 'mitienda.com', address: 'mitienda.com', platform: 'shopify', orders: 0 }] });
    panel();
    const line = await screen.findByRole('radio', { name: 'mitienda.com' });
    expect(line.closest('label')).toHaveTextContent(/^mitienda\.com$/);
});
