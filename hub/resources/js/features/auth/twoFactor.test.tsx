import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api';

const post = vi.hoisted(() => vi.fn<(...args: unknown[]) => Promise<object>>(() => Promise.resolve({})));
vi.mock('@/lib/api', async (importOriginal) => {
    const real = await importOriginal<typeof import('@/lib/api')>();
    return { ...real, api: { get: () => Promise.reject(new real.ApiError(401, 'unauthenticated', '')), post }, ensureCsrf: () => Promise.resolve() };
});

const { TwoFactorChallengePage } = await import('./TwoFactorChallengePage');

/* El segundo paso del ingreso (0.84.0, P23): una falla del servidor o de la red no se confunde con «Tu sesión venció». */

afterEach(() => {
    cleanup();
    post.mockReset();
});

async function verify(error: ApiError) {
    post.mockRejectedValueOnce(error);
    render(
        <QueryClientProvider client={new QueryClient()}>
            <MemoryRouter initialEntries={['/verificacion']}>
                <TwoFactorChallengePage />
            </MemoryRouter>
        </QueryClientProvider>,
    );
    await userEvent.type(screen.getByLabelText('Código'), '123456');
    await userEvent.click(screen.getByRole('button', { name: 'Verificar' }));
}

describe('el segundo paso del ingreso', () => {
    it.each([
        ['el servidor falla', new ApiError(502, 'server', '')],
        ['no hay internet', new ApiError(0, 'network', '')],
    ])('si %s, dice que no se pudo y deja el código escrito', async (_, error) => {
        await verify(error);
        expect(await screen.findByText(/No pudimos completar la acción|Sin conexión/)).toBeTruthy();
        expect(screen.queryByText(/Tu sesión venció/)).toBeNull();
        expect(screen.getByLabelText<HTMLInputElement>('Código').value).toBe('123456');
    });

    it('si el ingreso venció, manda a iniciar sesión otra vez', async () => {
        await verify(new ApiError(422, 'validation', '', { login: 'Tu ingreso venció. Vuelve a escribir tu correo y tu contraseña.' }));
        expect(await screen.findByText('Tu ingreso venció. Vuelve a escribir tu correo y tu contraseña.')).toBeTruthy();
    });

    it('un código equivocado dice que no es válido', async () => {
        await verify(new ApiError(422, 'validation', '', { code: 'x' }));
        expect(await screen.findByText('El código no es válido o ya venció.')).toBeTruthy();
    });
});
