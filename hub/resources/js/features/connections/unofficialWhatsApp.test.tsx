import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { type ChannelsResponse, offersUnofficialWhatsApp } from '@/features/channels/api';
import { ConnectionGuide } from '@/features/guides/ConnectionGuide';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n, { loadAllTexts } from '@/lib/i18n';
import { WhatsAppSheet } from './Sheets';

/**
 * WhatsApp no oficial a la vista solo si la plataforma lo ofrece (0.67.0, Plataforma → Ajustes → Meta). Apagado, la
 * hoja de WhatsApp de Conexiones y su guía solo hablan de la API oficial de Meta.
 */
const t = i18n.t.bind(i18n);
const workspace = { id: 'ws_1', name: 'Pinturas Andinas', locale: 'es-CO', role: 'owner', abilities: ['manageWorkspace', 'manageMarketing'], settings: {}, modules: [] } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', email: 'ana@example.com', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;
const meta = (unofficial?: boolean): ChannelsResponse['meta'] => ({
    embedded_signup: { configured: false, missing: [] },
    zender_caps: { hourly: 30, daily: 200 },
    ...(unofficial === undefined ? {} : { unofficial_whatsapp: unofficial }),
});

beforeAll(() => loadAllTexts());
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

function renderSheet(unofficial?: boolean) {
    vi.spyOn(api, 'get').mockResolvedValue({ data: [] });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me }}>
                    <WhatsAppSheet accounts={[]} meta={meta(unofficial)} signup={undefined} />
                </WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

describe('WhatsApp no oficial según la plataforma (0.67.0)', () => {
    it('solo se ofrece si el hub dice que sí; sin respuesta, no', () => {
        expect(offersUnofficialWhatsApp(meta(true))).toBe(true);
        expect(offersUnofficialWhatsApp(meta(false))).toBe(false);
        expect(offersUnofficialWhatsApp(meta())).toBe(false);
        expect(offersUnofficialWhatsApp(undefined)).toBe(false);
    });

    it('apagado, la hoja de WhatsApp no nombra a Imagina Whats', () => {
        renderSheet(false);
        expect(screen.getByText(t('connections.hub.sheet.whatsapp.manual'))).toBeInTheDocument();
        expect(screen.queryByText(t('connections.hub.sheet.whatsapp.imaginaWhatsTitle'))).toBeNull();
        expect(screen.queryByText(t('connections.hub.sheet.whatsapp.imaginaWhatsAction'))).toBeNull();
        expect(document.body.textContent).not.toMatch(/Imagina Whats|no oficial/i);
    });

    it('encendido, la tarjeta de Imagina Whats sigue ahí', () => {
        renderSheet(true);
        expect(screen.getByText(t('connections.hub.sheet.whatsapp.imaginaWhatsTitle'))).toBeInTheDocument();
    });

    it('la guía «Antes de conectar» solo trae la nota del no oficial si se ofrece', () => {
        const note = t('guides.connections.whatsapp.unofficialNote');
        const { unmount } = render(<ConnectionGuide card="whatsapp" defaultOpen />);
        expect(screen.queryByText(note)).toBeNull();
        expect(document.body.textContent).not.toMatch(/Zender|Imagina Whats/);
        unmount();
        render(<ConnectionGuide card="whatsapp" defaultOpen unofficial />);
        expect(screen.getByText(note)).toBeInTheDocument();
    });
});
