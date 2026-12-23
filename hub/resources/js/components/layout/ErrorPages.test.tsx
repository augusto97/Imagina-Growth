import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, MemoryRouter, RouterProvider } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { useUi } from '@/stores/ui';
import { isStaleChunkError, NotFoundPage, RouteErrorPage } from './ErrorPages';

const workspace: Workspace = {
    id: 'ws_1',
    name: 'Café del Eje',
    slug: 'cafe-del-eje',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    industry: null,
    legal_name: null,
    privacy_policy_url: null,
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'viewDashboards', 'viewAllContacts', 'manageBilling', 'manageWorkspace', 'useInbox'],
    requires_two_factor: false,
};
const me: Me = {
    user: { id: 'usr_1', name: 'Laura', email: 'laura@example.test', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

afterEach(() => {
    cleanup();
    useUi.setState({ commandOpen: false });
});

describe('la página 404 (0.59.0)', () => {
    it('dice qué pasó, muestra la dirección, sugiere pantallas parecidas y deja ir al Inicio o buscar', async () => {
        const user = userEvent.setup();
        render(
            <MemoryRouter initialEntries={['/w/ws_1/facturas']}>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <NotFoundPage />
                </WorkspaceContext.Provider>
            </MemoryRouter>,
        );
        expect(screen.getByRole('heading', { level: 1, name: 'No encontramos esta página' })).toBeInTheDocument();
        expect(screen.getByText('Error 404')).toBeInTheDocument();
        expect(screen.getByText('/facturas')).toBeInTheDocument();
        const suggestions = screen.getByRole('navigation', { name: '¿Buscabas esto?' });
        expect(suggestions).toHaveTextContent('Plan y facturación');
        expect(screen.getByRole('link', { name: /Plan y facturación/ })).toHaveAttribute('href', '/w/ws_1/facturacion');
        expect(screen.getByRole('link', { name: 'Ir al inicio' })).toHaveAttribute('href', '/w/ws_1');
        await user.click(screen.getByRole('button', { name: /Buscar/ }));
        expect(useUi.getState().commandOpen).toBe(true);
    });

    it('fuera de un espacio de trabajo lleva a la raíz y no ofrece ⌘K (ahí no hay paleta)', () => {
        render(
            <MemoryRouter initialEntries={['/no-existe']}>
                <NotFoundPage />
            </MemoryRouter>,
        );
        expect(screen.getByRole('link', { name: 'Ir al inicio' })).toHaveAttribute('href', '/');
        expect(screen.queryByRole('button', { name: /Buscar/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('navigation', { name: '¿Buscabas esto?' })).not.toBeInTheDocument();
    });
});

describe('la página de error de una ruta (0.59.0)', () => {
    function renderFailing(error: unknown) {
        const Boom = () => {
            throw error;
        };
        const router = createMemoryRouter([{ path: '/', element: <Boom />, errorElement: <RouteErrorPage /> }], { initialEntries: ['/'] });
        return render(<RouterProvider router={router} />);
    }

    it('en lugar de la traza: qué pasó, volver a intentar, el Inicio y los detalles para soporte', () => {
        vi.spyOn(console, 'error').mockImplementation(() => undefined);
        renderFailing(new Error('x is undefined'));
        expect(screen.getByRole('heading', { level: 1, name: 'Esta pantalla tuvo un problema' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Volver a intentar' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ir al inicio' })).toHaveAttribute('href', '/');
        expect(screen.getByText('Detalles para soporte')).toBeInTheDocument();
        expect(screen.getByText('x is undefined')).toBeInTheDocument();
    });

    it('si no se pudo descargar la pantalla (versión nueva), pide recargar', () => {
        vi.spyOn(console, 'error').mockImplementation(() => undefined);
        renderFailing(new TypeError('Failed to fetch dynamically imported module: /build/assets/InboxPage-abc.js'));
        expect(screen.getByRole('heading', { level: 1, name: 'Hay una versión nueva de la plataforma' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Recargar' })).toBeInTheDocument();
        expect(screen.queryByText('Detalles para soporte')).not.toBeInTheDocument();
    });

    it('si lo que falta es la conexión, lo dice, no recarga y sigue sola cuando vuelve', async () => {
        vi.spyOn(console, 'error').mockImplementation(() => undefined);
        const reload = vi.fn();
        vi.stubGlobal('location', { href: 'http://localhost/', origin: 'http://localhost', pathname: '/', search: '', hash: '', reload });
        const network = vi.fn<typeof fetch>().mockRejectedValue(new TypeError('Failed to fetch'));
        vi.stubGlobal('fetch', network);
        renderFailing(new TypeError('Failed to fetch dynamically imported module: /build/assets/EmojiPanel-abc.js'));
        expect(await screen.findByRole('heading', { level: 1, name: 'Sin conexión' })).toBeInTheDocument();
        expect(reload).not.toHaveBeenCalled();
        network.mockResolvedValue(new Response(null, { status: 200 }));
        await userEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
        vi.unstubAllGlobals();
    });

    it('un 404 de la ruta (lo que lanza un loader) muestra la página 404', async () => {
        vi.spyOn(console, 'error').mockImplementation(() => undefined);
        const router = createMemoryRouter(
            [
                {
                    path: '/',
                    element: <p>nunca</p>,
                    loader: () => {
                        // eslint-disable-next-line @typescript-eslint/only-throw-error -- React Router convierte la respuesta en un 404
                        throw new Response('', { status: 404, statusText: 'Not Found' });
                    },
                    errorElement: <RouteErrorPage />,
                },
            ],
            { initialEntries: ['/'] },
        );
        render(<RouterProvider router={router} />);
        expect(await screen.findByRole('heading', { level: 1, name: 'No encontramos esta página' })).toBeInTheDocument();
    });

    it('reconoce los errores de descarga de los navegadores', () => {
        expect(isStaleChunkError(new TypeError('Failed to fetch dynamically imported module: x.js'))).toBe(true);
        expect(isStaleChunkError(new TypeError('Importing a module script failed.'))).toBe(true);
        expect(isStaleChunkError(new TypeError('error loading dynamically imported module'))).toBe(true);
        expect(isStaleChunkError(new Error('x is undefined'))).toBe(false);
    });
});
