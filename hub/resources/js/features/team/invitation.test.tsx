import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { keys } from '@/api/queries';
import type { InvitationPreview, Me } from '@/api/types';
import { api, ApiError } from '@/lib/api';
import { InvitationPage } from './InvitationPage';

/* La página de la invitación (0.81.0): quien nunca ha entrado, un corte de internet y la invitación abierta con otra cuenta. */

vi.mock('@/lib/browserPush', () => ({ dropBrowserPush: () => Promise.resolve() }));

const invitation: InvitationPreview = { workspace: 'Café del Eje', email: 'ana@cafe.co', role: 'agent', expires_at: '2027-01-20T15:00:00Z', has_account: false };

function show(answer: InvitationPreview | Error, me: Me | null = null) {
    const get = vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url === '/api/me') {
            return Promise.reject(new ApiError(401, 'unauthenticated', ''));
        }
        return answer instanceof Error ? Promise.reject(answer) : Promise.resolve(answer);
    });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(keys.me, me);
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/invitacion/tok_1?v=prueba']}>
                <Routes>
                    <Route path="/invitacion/:token" element={<InvitationPage />} />
                </Routes>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return get;
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('invitación', () => {
    it('a quien nunca ha entrado le ofrece primero crear su cuenta', async () => {
        show(invitation);
        const create = await screen.findByRole('link', { name: 'Crear mi cuenta' });
        const login = screen.getByRole('link', { name: 'Ya tengo cuenta' });
        expect(create.getAttribute('href')).toMatch(/^\/registro\?email=ana%40cafe\.co&next=/);
        expect(decodeURIComponent(create.getAttribute('href') ?? '')).toContain('/invitacion/tok_1?v=prueba');
        expect(create.compareDocumentPosition(login) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });

    it('a quien ya tiene cuenta solo le pide entrar', async () => {
        show({ ...invitation, has_account: true });
        expect(await screen.findByRole('link', { name: 'Iniciar sesión para aceptar' })).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Crear mi cuenta' })).not.toBeInTheDocument();
    });

    it('la que abre además los negocios de los clientes de una agencia lo dice antes de aceptar (0.87.0)', async () => {
        show({ ...invitation, role: 'admin', agency: true });
        expect(await screen.findByText('Al aceptarla entras también a los negocios de todos los clientes de la agencia.')).toBeInTheDocument();
        cleanup();
        show({ ...invitation, agency: false });
        await screen.findByRole('link', { name: 'Crear mi cuenta' });
        expect(screen.queryByText(/todos los clientes de la agencia/)).not.toBeInTheDocument();
    });

    it('un corte de internet no dice que la invitación venció, y deja reintentar', async () => {
        const get = show(new ApiError(0, 'network', 'Sin conexión'));
        expect(await screen.findByText('No pudimos abrir la invitación')).toBeInTheDocument();
        get.mockResolvedValue(invitation);
        await userEvent.click(screen.getByRole('button', { name: 'Reintentar' }));
        expect(await screen.findByRole('link', { name: 'Crear mi cuenta' })).toBeInTheDocument();
    });

    it('una invitación vencida o usada lo dice', async () => {
        show(new ApiError(404, 'invalid', 'No existe'));
        expect(await screen.findByText('La invitación no es válida')).toBeInTheDocument();
        expect(screen.queryByText('No pudimos abrir la invitación')).not.toBeInTheDocument();
    });

    it('con otra cuenta abierta, cierra la sesión y se queda en la invitación', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({});
        show(invitation, { user: { id: 'usr_9', name: 'Pedro', email: 'pedro@otro.co' }, workspaces: [] } as unknown as Me);
        expect(await screen.findByText(/Tienes abierta la cuenta de pedro@otro.co, y esta invitación es para ana@cafe.co/)).toBeInTheDocument();
        await userEvent.click(screen.getByRole('button', { name: 'Cerrar sesión y volver a la invitación' }));
        expect(post).toHaveBeenCalledWith('/auth/logout');
        await waitFor(() => expect(screen.getByRole('link', { name: 'Crear mi cuenta' })).toBeInTheDocument());
    });
});
