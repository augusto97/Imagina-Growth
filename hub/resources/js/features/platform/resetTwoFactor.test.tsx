import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { api, ApiError } from '@/lib/api';
import { useToasts } from '@/stores/toast';
import { ResetTwoFactorForm } from './ResetTwoFactorForm';

/* «Restablecer verificación» en la ficha del cliente (0.81.0): motivo, contraseña y código de quien lo hace. */

function show() {
    const onClose = vi.fn();
    render(
        <QueryClientProvider client={new QueryClient()}>
            <ResetTwoFactorForm person={{ id: 'usr_2', name: 'Mayerli Ríos', email: 'mayerli@cafe.co' }} onClose={onClose} />
        </QueryClientProvider>,
    );
    return { onClose, user: userEvent.setup() };
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    useToasts.setState({ toasts: [] });
});

describe('restablecer la verificación de otra persona', () => {
    it('no se envía sin motivo, contraseña y código', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ sessions: 1 });
        const { user } = show();
        const go = screen.getByRole('button', { name: 'Restablecer' });
        expect(go).toBeDisabled();
        await user.type(screen.getByLabelText('Tu contraseña'), 'mi-clave');
        await user.type(screen.getByLabelText('Código de tu app'), '123456');
        await user.click(go);
        expect(screen.getByText('Escribe el motivo (al menos 5 letras).')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it('la restablece y vuelve a la ficha', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ sessions: 1 });
        const { user, onClose } = show();
        await user.type(screen.getByLabelText('Motivo'), 'Perdió el celular');
        await user.type(screen.getByLabelText('Tu contraseña'), 'mi-clave');
        await user.type(screen.getByLabelText('Código de tu app'), '123456');
        await user.click(screen.getByRole('button', { name: 'Restablecer' }));
        expect(post).toHaveBeenCalledWith('/api/platform/users/usr_2/reset-two-factor', { reason: 'Perdió el celular', password: 'mi-clave', code: '123456' });
        await waitFor(() => expect(onClose).toHaveBeenCalled());
    });

    it('un código malo queda en su campo, sin cerrar', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'validation', 'Error', { code: 'El código no es correcto.' }));
        const { user, onClose } = show();
        await user.type(screen.getByLabelText('Motivo'), 'Perdió el celular');
        await user.type(screen.getByLabelText('Tu contraseña'), 'mi-clave');
        await user.type(screen.getByLabelText('Código de tu app'), '000000');
        await user.click(screen.getByRole('button', { name: 'Restablecer' }));
        expect(await screen.findByText('El código no es correcto.')).toBeInTheDocument();
        expect(screen.getByLabelText('Código de tu app')).toHaveValue('');
        expect(onClose).not.toHaveBeenCalled();
    });
});
