import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';

const post = vi.hoisted(() => vi.fn(() => Promise.resolve({})));
vi.mock('@/lib/api', async (importOriginal) => {
    const real = await importOriginal<typeof import('@/lib/api')>();
    // Sin sesión: el ingreso pregunta si ya hay una (0.69.6).
    const get = () => Promise.reject(new real.ApiError(401, 'unauthenticated', 'Unauthenticated.'));
    return { ...real, api: { get, post }, ensureCsrf: () => Promise.resolve() };
});

const { LoginPage } = await import('./LoginPage');
const { RegisterPage } = await import('./RegisterPage');

/* 0.67.0 (A1 y A2): la sesión larga solo si la persona la pide, y el registro manda la invitación con la que se abrió. */

afterEach(() => {
    cleanup();
    post.mockClear();
});

function show(page: ReactNode, url: string): void {
    render(
        <QueryClientProvider client={new QueryClient()}>
            <MemoryRouter initialEntries={[url]}>{page}</MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('inicio de sesión', () => {
    function login(): void {
        fireEvent.change(screen.getByLabelText('Correo'), { target: { value: 'ana@tienda.co' } });
        fireEvent.change(screen.getByLabelText('Contraseña'), { target: { value: 'Lirio-7-mar' } });
        fireEvent.click(screen.getByRole('button', { name: 'Iniciar sesión' }));
    }

    it('no deja la sesión larga si la persona no lo marca', async () => {
        show(<LoginPage />, '/login');
        login();
        await waitFor(() => expect(post).toHaveBeenCalledWith('/auth/login', expect.objectContaining({ remember: false })));
    });

    it('la deja si marca «Mantener la sesión iniciada»', async () => {
        show(<LoginPage />, '/login');
        fireEvent.click(screen.getByLabelText(/Mantener la sesión iniciada/));
        login();
        await waitFor(() => expect(post).toHaveBeenCalledWith('/auth/login', expect.objectContaining({ remember: true })));
    });
});

describe('registro', () => {
    it('a quien llega con una invitación no le habla de conectar su tienda (0.84.0)', () => {
        show(<RegisterPage />, `/registro?email=ana%40tienda.co&next=${encodeURIComponent('/invitacion/tok123?v=prueba')}`);
        expect(screen.getByText(/entras a trabajar con tu equipo/)).toBeTruthy();
        expect(screen.queryByText(/tu tienda/)).toBeNull();
    });

    it('manda el token de la invitación y la prueba del correo', async () => {
        show(<RegisterPage />, `/registro?email=ana%40tienda.co&next=${encodeURIComponent('/invitacion/tok123?v=prueba')}`);
        fireEvent.change(screen.getByLabelText('Nombre'), { target: { value: 'Ana Ruiz' } });
        fireEvent.change(screen.getByLabelText('Contraseña'), { target: { value: 'Lirio-7-mar' } });
        fireEvent.change(screen.getByLabelText('Confirma la contraseña'), { target: { value: 'Lirio-7-mar' } });
        fireEvent.click(screen.getByRole('button', { name: 'Crear cuenta' }));
        await waitFor(() =>
            expect(post).toHaveBeenCalledWith('/auth/register', expect.objectContaining({ email: 'ana@tienda.co', invitation_token: 'tok123', invitation_proof: 'prueba' })),
        );
    });
});
