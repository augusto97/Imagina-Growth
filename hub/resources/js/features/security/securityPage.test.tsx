import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import { keys } from '@/api/queries';
import type { Me } from '@/api/types';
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

afterEach(cleanup);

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
});
