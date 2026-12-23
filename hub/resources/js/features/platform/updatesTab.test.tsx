import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import type { UpdatesPayload } from './updates-api';
import { UpdatesTab } from './UpdatesTab';

vi.mock('@/hooks/useWorkspace', () => ({ useWorkspace: () => ({ workspace: { id: 'ws_1', locale: 'es-CO', timezone: 'America/Bogota' } }) }));

/* Actualizaciones de la plataforma: no dice «está al día» si todavía no ha revisado (0.84.0). */

function show(payload: Partial<UpdatesPayload>) {
    vi.spyOn(api, 'get').mockResolvedValue({ current: '0.84.0', latest: null, checked_at: null, check_error: null, update_available: false, busy: false, can_install: false, pending: null, status: null, history: [], ...payload });
    render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <UpdatesTab />
        </QueryClientProvider>,
    );
}

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('la versión de la plataforma', () => {
    it('sin haber revisado, lo dice y no asegura que está al día', async () => {
        show({});
        expect(await screen.findByText('Todavía no se ha revisado si hay versiones nuevas.')).toBeInTheDocument();
        expect(screen.queryByText('La plataforma está al día.')).not.toBeInTheDocument();
    });

    it('revisada y sin versión nueva, está al día', async () => {
        show({ checked_at: '2026-12-23T11:00:00Z' });
        expect(await screen.findByText('La plataforma está al día.')).toBeInTheDocument();
    });
});
