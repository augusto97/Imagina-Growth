import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import { loadAllTexts } from '@/lib/i18n';
import texts from '@/locales/es-CO/connections.json';
import { toast } from '@/stores/toast';
import { type Connection, errorReason, GA4_ACKNOWLEDGEMENT, type GoogleAssets } from './api';
import { AssetsDialog } from './Pickers';

/* Analytics (0.59.2): Google pide confirmar el aviso de recolección de datos antes de crear la clave. */

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', role: 'owner', abilities: ['manageWorkspace'], settings: {} } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', email: 'ana@example.com', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const connection = { id: 'oac_1', provider: 'google', kind: 'workspace', status: 'active', account_name: 'Ana', scopes: [], uses: [] } as unknown as Connection;
const g = texts.connections.pick.google;

const assets: GoogleAssets = { ads_customers: [], properties: [{ id: 'properties/321', name: 'Tienda', account: 'Pinturas' }], scopes: { ads: true, data_manager: true, analytics: true } };
const ackError = () =>
    new ApiError(422, 'validation', 'Google pide confirmar el aviso…', {}, { message: 'Google pide confirmar el aviso…', reason: GA4_ACKNOWLEDGEMENT });

beforeAll(() => loadAllTexts());
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

const renderDialog = () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <AssetsDialog connection={connection} onClose={() => undefined} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
};

describe('Analytics y el aviso de recolección de datos (0.59.2)', () => {
    it('lee el motivo del error del hub', () => {
        expect(errorReason(ackError())).toBe(GA4_ACKNOWLEDGEMENT);
        expect(errorReason(new ApiError(422, 'validation', 'x'))).toBeNull();
        expect(errorReason(new Error('x'))).toBeNull();
    });

    it('pide la casilla en lugar del error y con ella guarda confirmando', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) =>
            Promise.resolve(path.includes('property=') ? { streams: [{ id: 'properties/321/dataStreams/9', name: 'Sitio', measurement_id: 'G-TIENDA1' }] } : assets),
        );
        const post = vi.spyOn(api, 'post').mockRejectedValueOnce(ackError()).mockResolvedValueOnce({ destination: {} });
        const error = vi.spyOn(toast, 'error');
        renderDialog();

        fireEvent.change(await screen.findByLabelText(g.property), { target: { value: 'properties/321' } });
        const stream = await screen.findByRole('option', { name: 'Sitio (G-TIENDA1)' });
        fireEvent.change(stream.closest('select') as HTMLSelectElement, { target: { value: 'properties/321/dataStreams/9' } });
        const save = screen.getByRole('button', { name: texts.connections.pick.save });
        fireEvent.click(save);

        expect(await screen.findByText(g.ackTitle)).toBeTruthy();
        expect(error).not.toHaveBeenCalled();
        expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/connections/oac_1/measurement', expect.not.objectContaining({ ga4_acknowledge: expect.anything() as unknown }));
        // Sin marcar la casilla no deja guardar.
        expect((save as HTMLButtonElement).disabled).toBe(true);

        fireEvent.click(screen.getByRole('checkbox'));
        expect((save as HTMLButtonElement).disabled).toBe(false);
        fireEvent.click(save);
        await vi.waitFor(() =>
            expect(post).toHaveBeenLastCalledWith('/api/w/ws_1/connections/oac_1/measurement', expect.objectContaining({ ga4_stream: 'properties/321/dataStreams/9', ga4_acknowledge: true })),
        );
    });

    it('cualquier otro error sigue saliendo en el aviso de siempre', async () => {
        vi.spyOn(api, 'get').mockImplementation((path: string) =>
            Promise.resolve(path.includes('property=') ? { streams: [{ id: 'properties/321/dataStreams/9', name: 'Sitio', measurement_id: 'G-TIENDA1' }] } : assets),
        );
        vi.spyOn(api, 'post').mockRejectedValueOnce(new ApiError(422, 'validation', 'Analytics no creó la clave', {}, { message: 'Analytics no creó la clave', reason: 'google' }));
        const error = vi.spyOn(toast, 'error');
        renderDialog();
        fireEvent.change(await screen.findByLabelText(g.property), { target: { value: 'properties/321' } });
        const stream = await screen.findByRole('option', { name: 'Sitio (G-TIENDA1)' });
        fireEvent.change(stream.closest('select') as HTMLSelectElement, { target: { value: 'properties/321/dataStreams/9' } });
        fireEvent.click(screen.getByRole('button', { name: texts.connections.pick.save }));
        await vi.waitFor(() => expect(error).toHaveBeenCalledWith(texts.connections.pick.saveError, 'Analytics no creó la clave'));
        expect(screen.queryByText(g.ackTitle)).toBeNull();
    });
});
