import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, toApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { BookDialog } from './BookDialog';
import type { BookingOverview } from './types';

/* «Agendar cita» desde un lead o un perfil (0.78.0): si no se pudo cargar a la persona, lo dice. */

const workspace = { id: 'ws_1', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, abilities: ['useLeads'] } as unknown as Workspace;
const data = { services: [{ id: 'svc_1', name: 'Corte', active: true, staff_ids: [] }], staff: [] } as unknown as BookingOverview;

function mount() {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { workspaces: [workspace] } as never }}>
                    <BookDialog data={data} tz="America/Bogota" today="2026-12-22" initialContactId="ct_1" onClose={() => undefined} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('nueva cita con la persona ya elegida', () => {
    it('avisa si no pudo cargarla', async () => {
        vi.spyOn(api, 'get').mockImplementation((url: string) => (url.includes('/contacts/ct_1') ? Promise.reject(toApiError(404, { message: 'No encontrado' })) : Promise.resolve({ data: [] })));
        mount();
        expect((await screen.findByRole('alert')).textContent).toContain('No pudimos cargar a esa persona');
    });

    it('si la carga, no dice nada', async () => {
        vi.spyOn(api, 'get').mockImplementation((url: string) => Promise.resolve(url.includes('/contacts/ct_1') ? { id: 'ct_1', name: 'Ana Gómez', email: null, phone: null } : { data: [] }));
        mount();
        expect(await screen.findByText('Ana Gómez')).toBeTruthy();
        expect(screen.queryByText(/No pudimos cargar/)).toBeNull();
    });
});
