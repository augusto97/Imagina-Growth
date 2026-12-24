import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { loadTexts } from '@/lib/i18n';
import type { CookieSite } from './api';
import { CookieSites } from './CookieSites';

/*
 * El consentimiento a la vista (0.84.0, auditoría S20 y mejora 4): qué aviso de cookies tiene cada sitio, si se puede leer y cuánto
 * se mide. Uno que no se puede leer deja al negocio sin medir a nadie: se dice, con qué hacer.
 */

const workspace = { id: 'ws_1', name: 'Café Andino', locale: 'es-CO', timezone: 'America/Bogota' } as unknown as Workspace;
const site = (extra: Partial<CookieSite>): CookieSite => ({ id: 'st_1', host: 'tienda.co', banner: null, reads: 'none', mode: 'informed', measured: null, own: false, can_own: false, old_plugin: false, ...extra });

function mount(sites: CookieSite[], canManage = true) {
    const get = vi.spyOn(api, 'get').mockResolvedValue({ days: 30, sites });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <WorkspaceContext.Provider value={{ workspace, me: {} as never }}>
                <CookieSites canManage={canManage} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return get;
}

beforeEach(async () => {
    await loadTexts(['consent']);
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

it('cada sitio con su aviso, a quién se mide y cuánto es', async () => {
    mount([
        site({ id: 'st_1', host: 'tienda.co', banner: 'Complianz', reads: 'yes', mode: 'strict', measured: 0.62 }),
        site({ id: 'st_2', host: 'blog.co', reads: 'none', mode: 'informed', measured: 1 }),
        site({ id: 'st_3', host: 'clinica.co', reads: 'own', mode: 'strict' }),
        site({ id: 'st_4', host: 'aliada.co', banner: 'CookieYes', reads: 'yes', mode: 'informed', measured: 0.95 }),
    ]);
    const list = await screen.findByRole('list', { name: 'En tus sitios' });
    const rows = within(list).getAllByRole('listitem');
    expect(rows).toHaveLength(4);
    expect(rows[0]).toHaveTextContent('tienda.co');
    expect(rows[0]).toHaveTextContent(/Usa Complianz: medimos solo a quien acepta\. En 30 días fue el 62\s?% de las páginas vistas\./);
    // Sin aviso se mide todo: la cifra no agrega nada.
    expect(rows[1]).toHaveTextContent('No vemos un aviso de cookies: medimos todas las visitas.');
    expect(rows[1]).not.toHaveTextContent('100');
    expect(rows[2]).toHaveTextContent('Muestra nuestro aviso: medimos solo a quien acepta.');
    expect(rows[3]).toHaveTextContent(/Usa CookieYes: medimos a todos menos a quien dice que no\. En 30 días fue el 95\s?%/);
});

it('un aviso que no se puede leer dice qué pasa y cómo se arregla', async () => {
    mount([site({ banner: 'Real Cookie Banner', reads: 'no', mode: 'strict', measured: 0 })]);
    const row = await screen.findByRole('listitem');
    expect(row).toHaveTextContent('No podemos leer lo que responden en Real Cookie Banner, así que no medimos a nadie.');
    expect(row).toHaveTextContent('WP Consent API');
    expect(within(row).getByRole('link', { name: /Ver el plugin/ })).toHaveAttribute('href', expect.stringContaining('wordpress.org/plugins/wp-consent-api'));
});

it('con un plugin de antes, dice que actualizarlo puede reconocer su aviso', async () => {
    mount([site({ old_plugin: true })]);
    expect(await screen.findByRole('listitem')).toHaveTextContent('Si tiene uno, actualiza el plugin de Imagina Growth para reconocerlo.');
});

it('sin sitios no ocupa lugar', async () => {
    const get = mount([]);
    await waitFor(() => expect(get).toHaveBeenCalledWith('/api/w/ws_1/consent/banners', expect.anything()));
    expect(screen.queryByText('En tus sitios')).toBeNull();
});

/* Una web con la línea de código (0.95.0): el aviso se busca en su página, y el nuestro se enciende aquí. */

it('dice a quién se le espera la respuesta, sin hablar de un plugin', async () => {
    mount([
        site({ id: 'st_1', host: 'mitienda.com', banner: 'Shopify', reads: 'asks', can_own: true, measured: 0.8 }),
        site({ id: 'st_2', host: 'blog.com', reads: 'asks', can_own: true }),
    ]);
    const [shop, blog] = await screen.findAllByRole('listitem');
    expect(shop).toHaveTextContent(/Si Shopify pregunta por las cookies, esperamos la respuesta; si no pregunta, medimos desde la primera visita\. En 30 días fue el 80\s?%/);
    expect(blog).toHaveTextContent('Si la web tiene un aviso de cookies que conocemos, esperamos la respuesta; si no, medimos desde la primera visita.');
    expect(document.body).not.toHaveTextContent('plugin');
});

it('nuestro aviso se enciende en cada web y se guarda en el momento', async () => {
    const user = userEvent.setup();
    mount([site({ host: 'mitienda.com', reads: 'asks', can_own: true })]);
    const put = vi.spyOn(api, 'put').mockResolvedValue({ days: 30, sites: [site({ host: 'mitienda.com', reads: 'own', mode: 'strict', own: true, can_own: true })] });

    await user.click(await screen.findByRole('switch', { name: 'Mostrar nuestro aviso de cookies en mitienda.com' }));
    expect(put).toHaveBeenCalledWith('/api/w/ws_1/consent/banners/st_1', { own: true });
    expect(await screen.findByRole('switch')).toBeChecked();
    expect(screen.getByRole('listitem')).toHaveTextContent('Muestra nuestro aviso: medimos solo a quien acepta.');
});

it('con «Estricto» siempre sale, y quien solo mira no lo cambia', async () => {
    mount([site({ host: 'mitienda.com', reads: 'own', mode: 'strict', can_own: true })]);
    expect(await screen.findByRole('switch')).toBeChecked();
    expect(screen.getByRole('switch')).toBeDisabled();
    expect(screen.getByRole('listitem')).toHaveTextContent('Con «Estricto» sale siempre.');

    cleanup();
    mount([site({ host: 'mitienda.com', reads: 'asks', can_own: true })], false);
    expect(await screen.findByRole('switch')).toBeDisabled();
    // Con el plugin se enciende en su WordPress: aquí no hay interruptor.
    cleanup();
    mount([site({ host: 'tienda.co' })]);
    await screen.findByRole('listitem');
    expect(screen.queryByRole('switch')).toBeNull();
});
