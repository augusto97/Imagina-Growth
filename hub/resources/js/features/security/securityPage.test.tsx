import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { keys } from '@/api/queries';
import type { Me } from '@/api/types';
import { api, ApiError } from '@/lib/api';
import { SecurityPage } from './SecurityPage';
import { sessionsKey } from './sessions';

/* Seguridad junto a «Mi cuenta» (0.81.0), y el aviso a quien le restablecieron la verificación en dos pasos. */

function show(path: string, user: Partial<Me['user']> = {}) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } });
    client.setQueryData(keys.me, {
        user: { id: 'usr_1', name: 'Laura', email: 'laura@cafe.co', locale: 'es-CO', two_factor_enabled: false, two_factor_pending: false, is_platform_admin: false, ...user },
        workspaces: [],
        require_two_factor: true,
    });
    client.setQueryData(sessionsKey, { sessions: [] });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={[path]}>
                <SecurityPage />
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('Seguridad', () => {
    it('pasa a Mi cuenta sin perder a dónde vuelve', () => {
        show('/seguridad?next=%2Fw%2Fws_1%2Fbandeja');
        expect(screen.getByRole('link', { name: 'Mi cuenta' })).toHaveAttribute('href', '/cuenta?next=%2Fw%2Fws_1%2Fbandeja');
        expect(screen.getByRole('link', { name: 'Seguridad' })).toHaveAttribute('aria-current', 'page');
        expect(screen.getByRole('link', { name: 'Volver' })).toHaveAttribute('href', '/w/ws_1/bandeja');
    });

    it('a quien le restablecieron la verificación le dice por qué se la pide, sin dejarlo salir', () => {
        show('/seguridad?requerido=1&next=%2Fw%2Fws_1', { two_factor_reset: true });
        expect(screen.getByText(/Quitamos tu verificación anterior/)).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Mi cuenta' })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: 'Volver' })).not.toBeInTheDocument();
    });

    const OTPAUTH = 'otpauth://totp/Imagina%20Growth:laura@cafe.co?secret=JBSWY3DPEHPK3PXP&issuer=Imagina%20Growth';

    it('desde el celular se activa sin escanear: abre la app de códigos o copia la clave (0.84.0)', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve(path.includes('qr-code') ? { svg: '<svg></svg>', url: OTPAUTH } : { secretKey: 'JBSWY3DPEHPK3PXP' }));
        const copied = vi.fn(() => Promise.resolve());
        vi.stubGlobal('navigator', Object.assign(Object.create(navigator) as Navigator, { clipboard: { writeText: copied } }));
        show('/seguridad?requerido=1', { two_factor_pending: true });
        expect(await screen.findByRole('link', { name: 'Abrir en mi app de códigos' })).toHaveAttribute('href', OTPAUTH);
        await userEvent.click(screen.getAllByRole('button', { name: /Copiar la clave/ })[0] as HTMLElement);
        expect(copied).toHaveBeenCalledWith('JBSWY3DPEHPK3PXP');
        // El QR sigue estando para quien lo abre en otro equipo.
        const toggle = screen.getByRole('button', { name: /ver el código QR/ });
        expect(toggle).toHaveAttribute('aria-expanded', 'false');
        await userEvent.click(toggle);
        expect(toggle).toHaveAttribute('aria-expanded', 'true');
        vi.unstubAllGlobals();
    });

    it('si no pudo traer el código lo dice y deja reintentar, en lugar de quedarse cargando', async () => {
        const get = vi.spyOn(api, 'get').mockRejectedValue(new ApiError(500, 'server', ''));
        show('/seguridad?requerido=1', { two_factor_pending: true });
        await userEvent.click(await screen.findByRole('button', { name: 'Reintentar' }));
        expect(get.mock.calls.length).toBeGreaterThan(2);
    });
});
