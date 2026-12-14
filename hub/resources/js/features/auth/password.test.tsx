import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';

const post = vi.hoisted(() => vi.fn(() => Promise.resolve({})));
vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api: { post }, ensureCsrf: () => Promise.resolve() }));

const { RegisterPage } = await import('./RegisterPage');
const { PASSWORD_MIN } = await import('./password');

/* Contraseñas de al menos 10 caracteres, igual que `Password::defaults` del hub (seguridad, 0.42.0). */

afterEach(cleanup);

function fill(password: string): void {
    render(
        <QueryClientProvider client={new QueryClient()}>
            <MemoryRouter initialEntries={['/registro']}>
                <RegisterPage />
            </MemoryRouter>
        </QueryClientProvider>,
    );
    fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Ana Ruiz' } });
    fireEvent.change(screen.getByLabelText('Correo'), { target: { value: 'ana@tienda.co' } });
    fireEvent.change(screen.getByLabelText('Contraseña'), { target: { value: password } });
    fireEvent.change(screen.getByLabelText('Confirma la contraseña'), { target: { value: password } });
    fireEvent.click(screen.getByRole('button', { name: 'Crear cuenta' }));
}

describe('contraseña', () => {
    it('pide al menos 10 caracteres antes de enviar', async () => {
        expect(PASSWORD_MIN).toBe(10);
        fill('Clave-123');
        expect(await screen.findByText('La contraseña debe tener al menos 10 caracteres.')).toBeInTheDocument();
        expect(post).not.toHaveBeenCalled();
    });

    it('deja pasar una de 10 caracteres', async () => {
        fill('Clave-1234');
        await waitFor(() => expect(post).toHaveBeenCalledWith('/auth/register', expect.objectContaining({ password: 'Clave-1234' })));
    });
});
