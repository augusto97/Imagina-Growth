import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { keys } from '@/api/queries';
import type { Me } from '@/api/types';
import { api, ApiError } from '@/lib/api';
import { useToasts } from '@/stores/toast';
import { AccountPage } from './AccountPage';
import { ConfirmEmailPage } from './ConfirmEmailPage';

/*
 * «Mi cuenta» (0.81.0): el correo nuevo espera a que lo confirmen, la contraseña se escribe dos veces, se puede salir de
 * un negocio propio y dentro de la cuenta de otra persona no se cambia nada.
 */

function person(user: Partial<Me['user']> = {}, rest: Partial<Me> = {}): Me {
    return {
        user: { id: 'usr_1', name: 'Laura Gómez', email: 'laura@cafe.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, pending_email: null, is_platform_admin: false, ...user },
        workspaces: [
            { id: 'ws_1', name: 'Café del Eje', role: 'agent', status: 'active' },
            { id: 'ws_2', name: 'Panadería ajena', role: 'admin', status: 'active', support: { until: '2027-01-01T00:00:00Z' } },
        ],
        require_two_factor: true,
        ...rest,
    } as unknown as Me;
}

function show(me: Me, path = '/cuenta') {
    vi.spyOn(api, 'get').mockImplementation((path) => Promise.resolve(path.includes('mail-signature') ? { data: { off: false, name: '', role: '', phone: '' } } : me));
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(keys.me, me);
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <Routes>
                    <Route path="/cuenta" element={<AccountPage />} />
                    <Route path="/confirmar-correo/:token" element={<ConfirmEmailPage />} />
                </Routes>
            </MemoryRouter>
        </QueryClientProvider>,
    );
    return userEvent.setup();
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    useToasts.setState({ toasts: [] });
});

describe('Mi cuenta', () => {
    it('guarda el nombre sin tocar el correo', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({});
        const user = show(person());
        const name = screen.getByLabelText('Nombre y apellido');
        expect(screen.getByRole('button', { name: 'Guardar el nombre' })).toBeDisabled();
        await user.clear(name);
        await user.type(name, 'Laura G.');
        await user.click(screen.getByRole('button', { name: 'Guardar el nombre' }));
        expect(put).toHaveBeenCalledWith('/auth/user/profile-information', { name: 'Laura G.', email: 'laura@cafe.co' });
    });

    it('pide la contraseña para cambiar el correo y muestra el error en su campo', async () => {
        const put = vi.spyOn(api, 'put').mockRejectedValue(new ApiError(422, 'validation', 'Error', { current_password: 'La contraseña no es correcta.' }));
        const user = show(person());
        const submit = screen.getByRole('button', { name: 'Cambiar el correo' });
        await user.type(screen.getByLabelText('Correo nuevo'), 'laura@nuevo.co');
        expect(submit).toBeDisabled();
        const password = screen.getAllByLabelText('Tu contraseña de ahora')[0];
        await user.type(password as HTMLElement, 'equivocada');
        await user.click(submit);
        expect(put).toHaveBeenCalledWith('/auth/user/profile-information', { name: 'Laura Gómez', email: 'laura@nuevo.co', current_password: 'equivocada' });
        expect(await screen.findByText('La contraseña no es correcta.')).toBeInTheDocument();
    });

    it('avisa del correo que falta confirmar y deja cancelar el cambio', async () => {
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true });
        const user = show(person({ pending_email: { email: 'laura@nuevo.co', expires_at: '2027-01-12T15:00:00Z' } }));
        expect(screen.getByText('Falta confirmar laura@nuevo.co')).toBeInTheDocument();
        expect(screen.getByText(/Mientras tanto sigues entrando con laura@cafe.co/)).toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Cancelar el cambio' }));
        expect(remove).toHaveBeenCalledWith('/api/me/email');
    });

    it('no manda una contraseña nueva mal repetida', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({});
        const user = show(person());
        await user.type(screen.getAllByLabelText('Tu contraseña de ahora')[1] as HTMLElement, 'la-de-ahora');
        await user.type(screen.getByLabelText('Contraseña nueva (mínimo 10 caracteres)'), 'una-nueva-larga');
        await user.type(screen.getByLabelText('Repite la contraseña nueva'), 'otra');
        await user.click(screen.getByRole('button', { name: 'Cambiar la contraseña' }));
        expect(screen.getByText('Las contraseñas no coinciden.')).toBeInTheDocument();
        expect(put).not.toHaveBeenCalled();

        await user.clear(screen.getByLabelText('Repite la contraseña nueva'));
        await user.type(screen.getByLabelText('Repite la contraseña nueva'), 'una-nueva-larga');
        await user.click(screen.getByRole('button', { name: 'Cambiar la contraseña' }));
        expect(put).toHaveBeenCalledWith('/auth/user/password', { current_password: 'la-de-ahora', password: 'una-nueva-larga', password_confirmation: 'una-nueva-larga' });
        await waitFor(() => expect(useToasts.getState().toasts[0]?.title).toBe('Cambiaste tu contraseña'));
    });

    it('sale de un negocio con confirmación y dice por qué si es su último dueño', async () => {
        const remove = vi.spyOn(api, 'delete').mockRejectedValue(new ApiError(422, 'last_owner', 'Eres la única persona dueña.'));
        const user = show(person());
        // Donde solo entró como soporte no aparece: de ahí se sale desde la barra del soporte.
        expect(screen.queryByText('Panadería ajena')).not.toBeInTheDocument();
        await user.click(screen.getByRole('button', { name: 'Salir de Café del Eje' }));
        expect(remove).not.toHaveBeenCalled();
        await user.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Salir del negocio' }));
        expect(remove).toHaveBeenCalledWith('/api/me/workspaces/ws_1');
        await waitFor(() => expect(useToasts.getState().toasts[0]?.description).toBe('Eres la única persona dueña.'));
    });

    it('la firma de los correos sale sola y se cambia o se quita (0.96.0); sin una dirección que reciba correos no aparece', async () => {
        show(person());
        expect(screen.queryByText('Tu firma en los correos')).toBeNull();
        cleanup();
        const me = person({}, { workspaces: [{ id: 'ws_1', name: 'Café del Eje', role: 'agent', status: 'active', connections: { site: 'none', channels: ['mailbox'] } }] as unknown as Me['workspaces'] });
        const user = show(me);
        const put = vi.spyOn(api, 'put').mockImplementation((_path, body) => Promise.resolve({ data: body }));
        const card = within((await screen.findByText('Tu firma en los correos')).closest('#firma') as HTMLElement);
        await user.type(await card.findByLabelText('Cargo'), 'Ventas');
        expect(card.getByText(/Laura Gómez\s+Ventas · Café del Eje/u)).toBeInTheDocument();
        await user.click(card.getByRole('button', { name: 'Guardar la firma' }));
        expect(put).toHaveBeenLastCalledWith(expect.stringContaining('mail-signature'), { off: false, name: '', role: 'Ventas', phone: '' });
        await user.click(card.getByRole('switch', { name: 'Firmar mis correos' }));
        expect(card.queryByLabelText('Cargo')).toBeNull();
        await user.click(card.getByRole('button', { name: 'Guardar la firma' }));
        expect(put).toHaveBeenLastCalledWith(expect.stringContaining('mail-signature'), expect.objectContaining({ off: true }));
    });

    it('dentro de la cuenta de otra persona solo se mira', () => {
        show(person({}, { impersonation: { by: 'Soporte' } } as unknown as Partial<Me>));
        expect(screen.getByText('Estás dentro de la cuenta de otra persona')).toBeInTheDocument();
        expect(screen.queryByLabelText('Correo nuevo')).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Salir/ })).not.toBeInTheDocument();
    });
});

describe('confirmar el correo nuevo', () => {
    it('confirma con un botón, no al abrir el enlace', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ email: 'laura@nuevo.co' });
        const user = show(person({ pending_email: { email: 'laura@nuevo.co', expires_at: '2027-01-12T15:00:00Z' } }), '/confirmar-correo/abc');
        expect(screen.getByText('Desde ahora entrarás con laura@nuevo.co')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
        await user.click(screen.getByRole('button', { name: 'Confirmar este correo' }));
        expect(post).toHaveBeenCalledWith('/api/me/email/confirm', { token: 'abc' });
        expect(await screen.findByText('Desde ahora entras con laura@nuevo.co. La contraseña es la misma.')).toBeInTheDocument();
    });

    it('dice qué pasó si el enlace ya no sirve', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'validation', 'Error', { token: 'Este enlace venció.' }));
        const user = show(person(), '/confirmar-correo/abc');
        await user.click(screen.getByRole('button', { name: 'Confirmar este correo' }));
        expect(await screen.findByText('Este enlace venció.')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Ir a Mi cuenta' })).toHaveAttribute('href', '/cuenta');
    });
});
