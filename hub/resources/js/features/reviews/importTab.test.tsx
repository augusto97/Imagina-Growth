import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { ImportTab } from './ImportTab';

/* Importar reseñas (0.84.0, S35): cómo escribir la fecha, qué filas no entraron y qué se corrigió. */

const workspace = { id: 'ws_1', name: 'Pinturas del Eje', locale: 'es-CO', timezone: 'America/Bogota', currency: 'COP', settings: {}, status: 'active', role: 'owner', abilities: ['manageMarketing'] } as unknown as Workspace;

afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
});

describe('importar reseñas', () => {
    it('dice cómo se escribe la fecha y, al terminar, qué se corrigió y qué filas hay que arreglar', async () => {
        vi.stubGlobal('fetch', vi.fn((url: string) =>
            Promise.resolve(new Response(JSON.stringify(url.includes('/reviews/imports') ? { rows: 5, created: 2, fixed: 1, duplicates: 1, errors: [{ row: 4, message: 'No entendimos la fecha «hace rato». Escríbela así: 31/12/2025.' }] } : { data: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } })),
        ));
        const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
        render(
            <QueryClientProvider client={client}>
                <MemoryRouter>
                    <WorkspaceContext value={{ workspace, workspaces: [workspace] } as never}>
                        <ImportTab />
                    </WorkspaceContext>
                </MemoryRouter>
            </QueryClientProvider>,
        );
        expect(screen.getByText(/día, mes y año, como 31\/12\/2025/)).toBeTruthy();
        await userEvent.upload(screen.getByLabelText('Archivo CSV'), new File(['calificacion\n5'], 'resenas.csv', { type: 'text/csv' }));
        await userEvent.click(screen.getByRole('button', { name: 'Importar' }));
        await waitFor(() => expect(screen.getByText(/Nuevas: 2 · ya estaban: 1 · filas: 5/)).toBeTruthy());
        expect(screen.getByText('Corregimos 1 reseña que se había importado con la fecha o las tildes dañadas.')).toBeTruthy();
        expect(screen.getByText(/^1 fila no entró\. Corrígela en el archivo/)).toBeTruthy();
        expect(screen.getByText(/Fila 4: No entendimos la fecha «hace rato»/)).toBeTruthy();
    });
});
