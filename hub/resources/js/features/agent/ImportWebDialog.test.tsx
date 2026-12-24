import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { ImportWebDialog } from './ImportWebDialog';
import { bareHost, findPages, type WebPage, type WebPagesResponse } from './knowledge';

const workspace = { id: 'ws_1', name: 'Tu negocio', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, status: 'active', role: 'owner', abilities: ['manageInbox'] } as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueña', email: 'duena@tunegocio.com', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

function page(slug: string, title: string, imported = false): WebPage {
    return { url: `https://tunegocio.com/${slug}`, title, imported };
}

function answer(patch: Partial<WebPagesResponse> = {}): WebPagesResponse {
    return { site_url: 'https://tunegocio.com', sites: [{ url: 'https://tunegocio.com', name: null }], pages: [page('', 'Inicio'), page('servicios/', 'Servicios')], more: false, problem: null, ...patch };
}

const problem = (patch: Partial<NonNullable<WebPagesResponse['problem']>> = {}): WebPagesResponse =>
    answer({
        pages: [],
        problem: { reason: 'not_found', message: 'No encontramos el mapa del sitio de tunegocio.com.', tried: [{ url: 'https://tunegocio.com/sitemap.xml', result: 'No existe' }], firewall: null, seen_from: null, other: null, ...patch },
    });

function open(siteUrl: string | null = 'https://tunegocio.com') {
    const onClose = vi.fn();
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <TooltipProvider>
                    <WorkspaceContext.Provider value={{ workspace, me }}>
                        <ImportWebDialog siteUrl={siteUrl} max={30} onClose={onClose} />
                    </WorkspaceContext.Provider>
                </TooltipProvider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return onClose;
}

const PATH = '/api/w/ws_1/agent/knowledge/web-pages';

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Traer páginas de mi web', () => {
    it('dice de qué web son las páginas y trae las que se eligen', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue(answer({ pages: [page('', 'Inicio', true), page('servicios/', 'Servicios'), page('precios/', 'Precios')] }));
        const post = vi.spyOn(api, 'post').mockResolvedValue({ sources: [{ id: 'kns_1' }], skipped: 0 });
        const onClose = open();
        expect(await screen.findByText('3 páginas en tunegocio.com')).toBeInTheDocument();
        // Sin elegir nada no hay un botón que prometa «0 páginas»; lo que ya está no se vuelve a elegir.
        expect(screen.getByRole('button', { name: 'Elige qué traer' })).toBeDisabled();
        expect(screen.getByRole('checkbox', { name: /Inicio/ })).toBeDisabled();
        await user.click(screen.getByRole('button', { name: 'Elegir todas' }));
        expect(screen.getByText('2 de 30 elegidas')).toBeInTheDocument();
        await user.click(screen.getByRole('checkbox', { name: /Precios/ }));
        await user.click(screen.getByRole('button', { name: 'Traer 1 página' }));
        await waitFor(() => expect(onClose).toHaveBeenCalled());
        expect(post).toHaveBeenCalledWith('/api/w/ws_1/agent/knowledge/web-import', { pages: [{ url: 'https://tunegocio.com/servicios/', title: 'Servicios' }] });
    });

    it('un firewall no es «no encontramos»: dice cuál fue, qué IP permitir y sus pasos, y deja buscar otra vez', async () => {
        const user = userEvent.setup();
        const get = vi
            .spyOn(api, 'get')
            .mockResolvedValueOnce(problem({ reason: 'blocked', message: 'Cloudflare no nos dejó entrar a tunegocio.com.', firewall: 'cloudflare', seen_from: '203.0.113.24', tried: [{ url: 'https://tunegocio.com/sitemap.xml', result: 'No nos dejó entrar (403)' }] }))
            .mockResolvedValueOnce(answer());
        open();
        expect(await screen.findByText('Cloudflare no nos dejó entrar a tunegocio.com.')).toBeInTheDocument();
        expect(screen.getByLabelText('Nuestra IP')).toHaveValue('203.0.113.24');
        // Los pasos del que nos bloqueó salen abiertos; los del otro, no.
        expect(screen.getByText('Si usas Cloudflare').closest('details')).toHaveAttribute('open');
        expect(screen.getByText('Si usas Wordfence').closest('details')).not.toHaveAttribute('open');
        // Agregarlas una por una tampoco serviría, y no hay nada que importar.
        expect(screen.queryByText(/una por una/)).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /^Traer|^Elige/ })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'https://tunegocio.com/sitemap.xml' })).toHaveAttribute('target', '_blank');
        expect(screen.getByText('No nos dejó entrar (403)')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Buscar otra vez' }));
        expect(await screen.findByText('2 páginas en tunegocio.com')).toBeInTheDocument();
        expect(get).toHaveBeenCalledTimes(2);
    });

    it('sin saber la IP lo dice, y sin mapa explica dónde encenderlo', async () => {
        vi.spyOn(api, 'get').mockResolvedValueOnce(problem({ reason: 'blocked', message: 'No nos dejó entrar.' }));
        open();
        expect(await screen.findByText(/Pídesela a soporte/)).toBeInTheDocument();
        expect(screen.getByText('Si usas Cloudflare').closest('details')).not.toHaveAttribute('open');
        cleanup();
        vi.spyOn(api, 'get').mockResolvedValueOnce(problem());
        open();
        expect(await screen.findByText(/en Rank Math está en Escritorio → Mapa del sitio/)).toBeInTheDocument();
        expect(screen.getByText(/una por una/)).toBeInTheDocument();
        expect(screen.queryByText('Cómo permitir nuestras visitas')).not.toBeInTheDocument();
    });

    it('busca en otra dirección: la que se escribe, otra web conectada o la que nombra el mapa', async () => {
        const user = userEvent.setup();
        const get = vi.spyOn(api, 'get').mockImplementation((path: string) => {
            if (path.includes('viejo.com')) return Promise.resolve(problem({ reason: 'other_domain', message: 'El mapa de viejo.com nombra páginas de otro dominio.', other: 'nuevo.com' }));
            return Promise.resolve(answer({ sites: [{ url: 'https://tunegocio.com', name: null }, { url: 'https://blog.tunegocio.com', name: 'Blog' }] }));
        });
        open();
        await user.click(await screen.findByRole('button', { name: 'Buscar en otra dirección' }));
        await user.type(await screen.findByLabelText('Dirección de tu web'), 'viejo.com{Enter}');
        await user.click(await screen.findByRole('button', { name: 'Buscar en nuevo.com' }));
        await waitFor(() => expect(get.mock.calls.map(([path]) => path)).toEqual([PATH, `${PATH}?address=viejo.com`, `${PATH}?address=nuevo.com`]));
        expect(await screen.findByText('2 páginas en nuevo.com')).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Buscar en otra dirección' }));
        await user.click(within(screen.getByRole('group', { name: 'Tus webs conectadas:' })).getByRole('button', { name: 'blog.tunegocio.com' }));
        await waitFor(() => expect(get).toHaveBeenLastCalledWith(`${PATH}?address=${encodeURIComponent('https://blog.tunegocio.com')}`, expect.anything()));
    });

    it('sin una web conectada pide la dirección antes de buscar y dice qué tiene mal', async () => {
        const user = userEvent.setup();
        const get = vi.spyOn(api, 'get').mockRejectedValueOnce(new ApiError(422, 'validation_failed', 'Revisa los datos.', { address: 'Escribe la dirección de tu web, por ejemplo tunegocio.com.' })).mockResolvedValueOnce(answer());
        open(null);
        const field = screen.getByLabelText('Dirección de tu web');
        expect(field).toHaveFocus();
        expect(get).not.toHaveBeenCalled();
        await user.type(field, 'mi tienda{Enter}');
        expect(await screen.findByText('Escribe la dirección de tu web, por ejemplo tunegocio.com.')).toBeInTheDocument();
        // Lo escrito sigue ahí, para corregirlo.
        const again = screen.getByLabelText('Dirección de tu web');
        expect(again).toHaveValue('mi tienda');
        await user.clear(again);
        await user.type(again, 'tunegocio.com{Enter}');
        expect(await screen.findByText('2 páginas en tunegocio.com')).toBeInTheDocument();
    });

    it('con muchas páginas hay buscador, y avisa si no caben todas', async () => {
        const user = userEvent.setup();
        vi.spyOn(api, 'get').mockResolvedValue(answer({ more: true, pages: [page('atencion/', 'Horario de atención'), ...Array.from({ length: 39 }, (_, i) => page(`s-${i}/`, `Servicio ${i}`))] }));
        open();
        expect(await screen.findByText(/Mostramos las primeras 40/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Elegir las primeras 30' })).toBeInTheDocument();
        await user.type(screen.getByRole('searchbox', { name: 'Buscar una página' }), 'atencion');
        expect(screen.getAllByRole('checkbox')).toHaveLength(1);
        await user.clear(screen.getByRole('searchbox', { name: 'Buscar una página' }));
        await user.type(screen.getByRole('searchbox', { name: 'Buscar una página' }), 'zapato');
        expect(screen.getByText('Ninguna página coincide con «zapato».')).toBeInTheDocument();
    });

    it('si ya están todas, lo dice en vez de ofrecer una lista sin nada que marcar', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(answer({ pages: [page('', 'Inicio', true)] }));
        open();
        expect(await screen.findByText('Todas las páginas que encontramos ya están en la biblioteca.')).toBeInTheDocument();
        expect(screen.getByText('1 página en tunegocio.com')).toBeInTheDocument();
        expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
    });
});

describe('las direcciones', () => {
    it('muestra el dominio como lo lee una persona', () => {
        expect(['https://www.TuNegocio.com/tienda/?a=1', 'tunegocio.com/sitemap.xml', ' http://tunegocio.com:8080 '].map(bareHost)).toEqual(['tunegocio.com', 'tunegocio.com', 'tunegocio.com:8080']);
    });

    it('encuentra por título o dirección, sin tildes y con todas las palabras', () => {
        const pages = [page('horario/', 'Horario de atención'), page('atencion-domicilio/', 'Domicilios')];
        expect(findPages(pages, 'ATENCION').map((p) => p.title)).toEqual(['Horario de atención', 'Domicilios']);
        expect(findPages(pages, 'atención horario').map((p) => p.title)).toEqual(['Horario de atención']);
        expect(findPages(pages, '  ')).toHaveLength(2);
    });
});
