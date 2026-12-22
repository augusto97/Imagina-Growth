import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { expect, it, vi } from 'vitest';
import type { Site } from '@/api/types';
import { pluginUrl, SiteHealthPanel } from './SiteHealth';

const del = vi.hoisted(() => vi.fn());
vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api: { delete: del } }));
const { RemoveSiteButton } = await import('./RemoveSite');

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
    const onRemoved = vi.fn();
    render(
        <QueryClientProvider client={new QueryClient()}>
            <SiteHealthPanel site={site} reconnectActions={<RemoveSiteButton workspaceId="ws_1" site={site} onRemoved={onRemoved} />} />
        </QueryClientProvider>,
    );
    fireEvent.click(screen.getByRole('button', { name: 'Eliminar sitio' }));
    expect(del).not.toHaveBeenCalled();
    const dialog = await screen.findByRole('dialog', { name: '¿Eliminar tienda.test?' });
    expect(dialog.textContent).toContain('Tus clientes, pedidos y ventas se conservan');
    fireEvent.click(within(dialog).getByRole('button', { name: 'Eliminar sitio' }));
    await waitFor(() => expect(onRemoved).toHaveBeenCalled());
    expect(del).toHaveBeenCalledWith('/api/w/ws_1/sites/st_1');
});
