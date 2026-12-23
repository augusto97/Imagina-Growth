import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { DetailSheet } from './DetailSheet';

/* El detalle de una cifra del Inicio, con la fecha del negocio (0.84.0, auditoría 84 R29). */

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('las ventas del detalle', () => {
    it.each([
        ['America/Bogota', /1 de dic/],
        ['Europe/Madrid', /2 de dic/],
    ])('una venta de las 9:51 p. m. en Bogotá sale con la fecha de %s', async (timezone, day) => {
        await i18n.changeLanguage('es-CO');
        const workspace = { id: 'ws_1', name: 'Tienda', currency: 'COP', locale: 'es-CO', timezone, settings: {}, abilities: [] } as unknown as Workspace;
        vi.spyOn(api, 'get').mockResolvedValue({
            metric: 'sales',
            period: 'month',
            from: '2026-12-01T05:00:00Z',
            to: '2026-12-22T05:00:00Z',
            currency: 'COP',
            total: 1,
            rows: [{ kind: 'order', id: 'ord_1', number: '1042', amount: '92000.00', at: '2026-12-02T02:51:00Z', by: 'ai', contact: null, conversation_id: null }],
        });
        render(
            <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me: {} as never }}>
                        <DetailSheet ws="ws_1" base="/w/ws_1" metric="sales" period="month" can={{} as never} onClose={() => undefined} />
                    </WorkspaceContext.Provider>
                </MemoryRouter>
            </QueryClientProvider>,
        );
        expect(await screen.findByText(day)).toBeTruthy();
    });
});
