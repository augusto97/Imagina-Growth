import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { RequestsTab } from './RequestsTab';

/*
 * «Solicitudes» de Reseñas (0.84.0): sin ninguna solicitud todavía, solo cómo empezar; con alguna, las cifras y los filtros.
 */

const state = vi.hoisted(() => ({ sent: 0, rows: [] as unknown[] }));
vi.mock('./api', async (original) => ({
    ...(await original<typeof import('./api')>()),
    useReviewSummary: () => ({ isPending: false, isError: false, data: { requests: { days: 90, scheduled: 0, sent: state.sent, completed: 0, skipped: 0, completion_rate: null } } }),
    useReviewRequests: () => ({ isPending: false, isError: false, isPlaceholderData: false, error: null, refetch: () => undefined, data: { data: state.rows, meta: { total: state.rows.length, per_page: 25 } } }),
}));

const workspace = { id: 'ws_1', name: 'Pinturas', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', settings: {}, abilities: ['viewWorkspace', 'manageMarketing'] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Dueña', email: 'd@x.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false }, workspaces: [], require_two_factor: false };

const row = { status: 'skipped', channel: 'whatsapp', kind: 'marketing', skip_reason: null, scheduled_for: null, sent_at: null, completed_at: null, order: { number: '4706' }, contact_id: 'ct_1', products: 1 };

function show() {
    render(
        <MemoryRouter>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <RequestsTab onSettings={() => undefined} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </MemoryRouter>,
    );
}

beforeEach(() => {
    state.sent = 0;
    state.rows = [];
});
afterEach(cleanup);

describe('Solicitudes de reseña', () => {
    it('sin ninguna, dice cómo empezar sin cuatro ceros ni filtros', () => {
        show();
        expect(screen.getByText('Aún no hay solicitudes')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Configurar la solicitud' })).toBeTruthy();
        expect(screen.queryByText('Omitidas')).toBeNull();
        expect(screen.queryByRole('button', { name: 'Vencida' })).toBeNull();
    });

    it('con alguna, salen las cifras y los filtros', () => {
        state.sent = 1;
        state.rows = [{ ...row, id: 'rr_1', status: 'sent' }];
        show();
        expect(screen.getByText('Omitidas')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Vencida' })).toBeTruthy();
        expect(screen.queryByText('Aún no hay solicitudes')).toBeNull();
    });

    it('dice en palabras por qué no salió, también cuando el motivo es nuevo', () => {
        state.sent = 1;
        state.rows = [
            { ...row, id: 'rr_1', skip_reason: 'contact_blocked' },
            { ...row, id: 'rr_2', skip_reason: 'motivo_que_no_existe' },
        ];
        show();
        expect(screen.queryByText(/contact_blocked|motivo_que_no_existe/)).toBeNull();
        expect(screen.getByText('otro motivo')).toBeTruthy();
    });
});
