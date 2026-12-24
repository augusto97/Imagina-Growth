import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
import type { Site } from '@/api/types';
import { pluginUrl, SiteHealthBadge, SiteHealthPanel } from './SiteHealth';

const del = vi.hoisted(() => vi.fn());
const get = vi.hoisted(() => vi.fn());
const post = vi.hoisted(() => vi.fn());
vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api: { delete: del, get, post } }));
const { RemoveSiteButton } = await import('./RemoveSite');

afterEach(cleanup);

const site = {
    id: 'st_1',
    host: 'tienda.test',
    url: 'https://tienda.test/',
    status: 'disconnected',
    health_status: { state: 'no_data', causes: [{ key: 'disconnected', severity: 'error', params: {} }] },
} as unknown as Site;

it('un sitio desconectado dice cómo volver a conectarlo y abre el plugin en su WordPress', () => {
    render(<SiteHealthPanel site={site} />);
    expect(screen.getAllByRole('listitem').length).toBeGreaterThanOrEqual(3);
    expect(document.body.textContent).toContain('WordPress de tienda.test');
    expect(document.body.textContent).toContain('«Avanzado»');
    const link = screen.getByRole('link', { name: 'Abrir el plugin en WordPress' });
    expect(link.getAttribute('href')).toBe('https://tienda.test/wp-admin/admin.php?page=imagina-growth');
    expect(pluginUrl({ url: 'https://tienda.test/blog' })).toBe('https://tienda.test/blog/wp-admin/admin.php?page=imagina-growth');
});

it('eliminar pide confirmar, dice que los datos se conservan y después avisa', async () => {
    del.mockResolvedValue({ ok: true });
    get.mockResolvedValue({ sales: { orders: 0, repeated: 0, repeated_in: null, excluded: null, excluded_orders: 0 } });
    const onRemoved = vi.fn();
    render(
        <QueryClientProvider client={new QueryClient()}>
            <SiteHealthPanel site={site} reconnectActions={<RemoveSiteButton workspaceId="ws_1" site={site} onRemoved={onRemoved} />} />
        </QueryClientProvider>,
    );
    fireEvent.click(screen.getByRole('button', { name: 'Eliminar sitio' }));
    expect(del).not.toHaveBeenCalled();
    const dialog = await screen.findByRole('dialog', { name: '¿Eliminar tienda.test?' });
    expect(dialog.textContent).toContain('Sus clientes y pedidos se conservan');
    await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Eliminar sitio' })).toBeEnabled());
    fireEvent.click(within(dialog).getByRole('button', { name: 'Eliminar sitio' }));
    await waitFor(() => expect(onRemoved).toHaveBeenCalled());
    // Sin pedidos no hay nada que preguntar: todo queda como está (0.84.0).
    expect(del).toHaveBeenCalledWith('/api/w/ws_1/sites/st_1?sales=keep');
});

it('si un firewall no nos deja entrar, dice qué IP permitir y dónde, con los pasos del suyo abiertos (0.85.0)', () => {
    const lagging = (causes: unknown[]) => ({ ...site, status: 'connected', health_status: { state: 'lagging', causes } }) as unknown as Site;
    const view = render(<SiteHealthPanel site={lagging([{ key: 'requests_blocked', severity: 'warning', params: { ip: '203.0.113.24', firewall: 'cloudflare' } }])} />);
    expect(document.body.textContent).toContain('Un firewall de tu sitio no nos deja entrar');
    fireEvent.click(screen.getByText('Cómo permitir nuestras visitas'));
    expect(screen.getByLabelText('Nuestra IP')).toHaveValue('203.0.113.24');
    expect(document.body.textContent).toContain('es la misma con la que creamos cupones');
    expect(screen.getByText('Pega nuestra IP, elige la acción Allow y toca Create.')).toBeVisible();
    view.unmount();

    // Los cupones que un firewall no deja crear llevan los mismos pasos; los que la tienda rechazó, no.
    const coupons = (reason: string) => render(<SiteHealthPanel site={lagging([{ key: 'coupons_failing', severity: 'warning', params: { count: 3, reason } }])} />);
    const old = coupons('blocked');
    fireEvent.click(screen.getByText('Cómo permitir nuestras visitas'));
    expect(document.body.textContent).toContain('No pudimos saber con qué IP llegamos');
    old.unmount();
    coupons('rejected');
    expect(screen.queryByText('Cómo permitir nuestras visitas')).toBeNull();
});

it('lo que no se pudo enviar se vuelve a enviar con un botón o, con un plugin anterior, dice dónde está en WordPress (0.84.0)', async () => {
    post.mockResolvedValue({ data: { retried: 4, dead: 0 } });
    const lagging = (reason: string) =>
        ({ ...site, status: 'connected', health_status: { state: 'lagging', causes: [{ key: 'outbox_dead', severity: 'warning', params: { count: 4, reason } }] } }) as unknown as Site;
    const show = (reason: string, canManage = true) =>
        render(
            <QueryClientProvider client={new QueryClient()}>
                <SiteHealthPanel site={lagging(reason)} workspaceId="ws_1" canManage={canManage} />
            </QueryClientProvider>,
        );
    const view = show('button');
    expect(document.body.textContent).toContain('4 datos no se pudieron enviar desde tu sitio');
    expect(document.body.textContent).not.toContain('reimporta');
    fireEvent.click(screen.getByRole('button', { name: 'Volver a enviarlos' }));
    await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/sites/st_1/commands/outbox.retry'));
    view.unmount();

    const old = show('wordpress');
    expect(document.body.textContent).toContain('«Volver a intentar los que fallaron»');
    expect(screen.queryByRole('button', { name: 'Volver a enviarlos' })).toBeNull();
    expect(screen.getByRole('link', { name: 'Abrir el plugin en WordPress' })).toBeTruthy();
    old.unmount();

    show('button', false);
    expect(screen.queryByRole('button', { name: 'Volver a enviarlos' })).toBeNull();
});

it('una web con la línea de código dice cómo está su código (0.95.0)', () => {
    const line = (status: string, cause: string | null) => ({ ...site, install: 'script', status, health_status: { state: 'ok', causes: cause === null ? [] : [{ key: cause, severity: 'error', params: {} }] } }) as unknown as Site;
    for (const [status, cause, text] of [
        ['pending', 'line_missing', 'Falta pegar el código'],
        ['connected', 'line_gone', 'Ya no está el código'],
        ['connected', 'line_blocked', 'No deja cargar el chat'],
        ['disconnected', 'line_off', 'Desconectada'],
        ['connected', null, 'Funciona'],
    ] as const) {
        const view = render(<SiteHealthBadge site={line(status, cause)} />);
        expect(view.container.textContent).toBe(text);
        view.unmount();
    }
});
