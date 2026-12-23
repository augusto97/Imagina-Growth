import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Me } from '@/api/types';
import { ApiError } from '@/lib/api';

/*
 * 0.69.6: en la app instalada, con la sesión vencida, entrar con la contraseña y el código devolvía al ingreso hasta
 * cerrar la app: la memoria guardaba «sin sesión» y la pantalla protegida la leía antes de pedir la sesión nueva.
 */

const session = vi.hoisted(() => ({ open: false }));
const get = vi.hoisted(() => vi.fn());
const post = vi.hoisted(() => vi.fn());
const installed = vi.hoisted(() => ({ value: false }));

vi.mock('@/lib/api', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/api')>()), api: { get, post }, ensureCsrf: () => Promise.resolve() }));
vi.mock('@/lib/systemBars', async (importOriginal) => ({ ...(await importOriginal<typeof import('@/lib/systemBars')>()), runningInstalled: () => installed.value }));

const { LoginPage, rememberByDefault } = await import('./LoginPage');
const { TwoFactorChallengePage } = await import('./TwoFactorChallengePage');
const { RequireAuth } = await import('@/components/layout/guards');
const { keys, startSession } = await import('@/api/queries');

const ME = { user: { id: 'usr_1', name: 'Ana' }, workspaces: [] } as unknown as Me;

beforeEach(() => {
    session.open = false;
    installed.value = false;
    get.mockImplementation((url: string) => {
        if (url === '/api/me') {
            return session.open ? Promise.resolve(ME) : Promise.reject(new ApiError(401, 'unauthenticated', 'Unauthenticated.'));
        }
        return Promise.resolve({});
    });
    post.mockImplementation((url: string) => {
        if (url === '/auth/login') {
            return Promise.resolve({ two_factor: true });
        }
        if (url === '/auth/two-factor-challenge') {
            session.open = true;
        }
        return Promise.resolve({});
    });
});

afterEach(() => {
    cleanup();
    get.mockReset();
    post.mockReset();
});

function client(): QueryClient {
    return new QueryClient({ defaultOptions: { queries: { retry: false } } });
}

function app(qc: QueryClient, url: string): void {
    render(
        <QueryClientProvider client={qc}>
            <MemoryRouter initialEntries={[url]}>
                <Routes>
                    <Route path="/login" element={<LoginPage />} />
                    <Route path="/verificacion" element={<TwoFactorChallengePage />} />
                    <Route element={<RequireAuth />}>
                        <Route path="/w/ws_1" element={<p>Bandeja</p>} />
                    </Route>
                </Routes>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

it('con el teclado se pasa del correo a la contraseña, y «¿La olvidaste?» viene después (0.84.0)', async () => {
    app(client(), '/login');
    const user = userEvent.setup();
    await user.click(await screen.findByLabelText('Correo'));
    await user.tab();
    expect(screen.getByLabelText('Contraseña')).toHaveFocus();
    await user.tab();
    expect(screen.getByRole('link', { name: '¿La olvidaste?' })).toHaveFocus();
});

async function signIn(): Promise<void> {
    fireEvent.change(await screen.findByLabelText('Correo'), { target: { value: 'ana@tienda.co' } });
    fireEvent.change(screen.getByLabelText('Contraseña'), { target: { value: 'Lirio-7-mar' } });
    fireEvent.click(screen.getByRole('button', { name: 'Iniciar sesión' }));
    fireEvent.change(await screen.findByLabelText('Código'), { target: { value: '123 456' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verificar' }));
}

describe('sesión vencida en la app abierta', () => {
    it('después del código entra a la pantalla en lugar de volver al ingreso', async () => {
        const qc = client();
        // La app quedó abierta: la sesión venció y la memoria ya dice «sin sesión», con datos de antes.
        qc.setQueryData(keys.me, null);
        qc.setQueryData(['ws', 'ws_1', 'overview'], { viejo: true });
        app(qc, '/w/ws_1');

        await signIn();

        expect(await screen.findByText('Bandeja')).toBeTruthy();
        expect(screen.queryByLabelText('Correo')).toBeNull();
        expect(qc.getQueryData(['ws', 'ws_1', 'overview'])).toBeUndefined();
        expect(post).toHaveBeenCalledWith('/auth/two-factor-challenge', { code: '123456' });
    });

    it('con la sesión ya abierta, el ingreso lleva a donde iba', async () => {
        session.open = true;
        app(client(), `/login?next=${encodeURIComponent('/w/ws_1')}`);
        expect(await screen.findByText('Bandeja')).toBeTruthy();
        expect(post).not.toHaveBeenCalled();
    });

    it('si el servidor sigue sin sesión después de entrar, lo dice en el ingreso', async () => {
        post.mockImplementation(() => Promise.resolve({}));
        app(client(), '/login');
        fireEvent.change(await screen.findByLabelText('Correo'), { target: { value: 'ana@tienda.co' } });
        fireEvent.change(screen.getByLabelText('Contraseña'), { target: { value: 'Lirio-7-mar' } });
        fireEvent.click(screen.getByRole('button', { name: 'Iniciar sesión' }));
        expect(await screen.findByText(/no se guardó la sesión/)).toBeTruthy();
    });
});

describe('startSession', () => {
    it('borra lo de antes y deja la persona nueva', async () => {
        const qc = client();
        qc.setQueryData(keys.me, null);
        qc.setQueryData(['ws', 'ws_1', 'sites'], []);
        session.open = true;
        await expect(startSession(qc)).resolves.toEqual(ME);
        expect(qc.getQueryData(keys.me)).toEqual(ME);
        expect(qc.getQueryData(['ws', 'ws_1', 'sites'])).toBeUndefined();
    });

    it('un error del servidor no rompe el ingreso: la pantalla protegida lo muestra', async () => {
        get.mockImplementation(() => Promise.reject(new ApiError(500, 'server', 'Error')));
        await expect(startSession(client())).resolves.toBeUndefined();
    });
});

describe('«Mantener la sesión iniciada»', () => {
    it('viene marcada en la app instalada', async () => {
        installed.value = true;
        expect(rememberByDefault()).toBe(true);
        app(client(), '/login');
        const box = await screen.findByLabelText<HTMLInputElement>(/Mantener la sesión iniciada/);
        expect(box.checked).toBe(true);
    });

    it('en el navegador sigue sin marcar', async () => {
        expect(rememberByDefault()).toBe(false);
        app(client(), '/login');
        const box = await screen.findByLabelText<HTMLInputElement>(/Mantener la sesión iniciada/);
        expect(box.checked).toBe(false);
    });
});
