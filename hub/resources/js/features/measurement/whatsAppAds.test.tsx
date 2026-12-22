import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { Me, Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import texts from '@/locales/es-CO/measurement.json';
import type { WhatsAppAds } from './api';
import { whatsAppAdsState } from './logic';
import { WhatsAppAdsCard } from './WhatsAppAdsCard';

/* Los avisos a Meta de los chats de anuncios de WhatsApp como un destino de Medición (0.75.0). */

const W = texts.measurement.whatsappAds;
const base: WhatsAppAds = {
    available: true,
    enabled: true,
    missing_permission: false,
    log: true,
    last_delivered_at: null,
    last_event: null,
    delivered_30d: 0,
    last_error: null,
    last_error_at: null,
};

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function show(data: Partial<WhatsAppAds>, abilities: string[] = ['manageWorkspace']) {
    vi.spyOn(api, 'get').mockResolvedValue({ ...base, ...data });
    const ws = { id: 'ws_1', name: 'Tienda', currency: 'COP', locale: 'es-CO', abilities, modules: [] } as unknown as Workspace;
    return render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace: ws, me: { workspaces: [ws], user: {} } as unknown as Me }}>
                    <WhatsAppAdsCard />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('Chats de tus anuncios de WhatsApp en Medición', () => {
    it('dice primero lo que hay que arreglar', () => {
        expect(whatsAppAdsState({ ...base, enabled: false, last_error: 'x' })).toBe('off');
        expect(whatsAppAdsState({ ...base, missing_permission: true, last_error: 'x' })).toBe('permission');
        expect(whatsAppAdsState({ ...base, last_error: 'x', last_delivered_at: '2026-12-01T00:00:00Z' })).toBe('error');
        expect(whatsAppAdsState({ ...base, log: false })).toBe('unknown');
        expect(whatsAppAdsState({ ...base, last_delivered_at: '2026-12-01T00:00:00Z' })).toBe('sending');
        expect(whatsAppAdsState(base)).toBe('waiting');
    });

    it('muestra el último envío en palabras y se apaga con el interruptor', async () => {
        const put = vi.spyOn(api, 'put').mockResolvedValue({ ...base, enabled: false });
        show({ last_delivered_at: new Date().toISOString(), last_event: 'Purchase' });
        expect(await screen.findByText(new RegExp(`Lo último que recibió Meta fue ${W.events.Purchase}`))).toBeTruthy();
        fireEvent.click(screen.getByRole('switch', { name: W.switch }));
        await waitFor(() => expect(put).toHaveBeenCalledWith('/api/w/ws_1/measurement/whatsapp-ads', { enabled: false }));
        expect(await screen.findByText(W.state.off.title)).toBeTruthy();
    });

    it('muestra el error, y sin permiso lleva a conectar el número otra vez', async () => {
        show({ last_error: 'Meta rechazó el aviso.' });
        expect(await screen.findByText('Meta rechazó el aviso.')).toBeTruthy();
        cleanup();
        show({ missing_permission: true });
        expect((await screen.findByRole('link', { name: W.reconnect })).getAttribute('href')).toBe('/w/ws_1/conexiones?tarjeta=whatsapp');
    });

    it('sin un número oficial no aparece, y quien no administra no lo cambia', async () => {
        const { container } = show({ available: false });
        await waitFor(() => expect(api.get).toHaveBeenCalled());
        expect(container.textContent).toBe('');
        cleanup();
        show({}, []);
        expect(await screen.findByRole('switch', { name: W.switch })).toBeDisabled();
    });
});
