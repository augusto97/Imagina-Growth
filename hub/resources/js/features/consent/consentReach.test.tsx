import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { type ConsentReach, type ConsentReachChannel, REACH_TIP_PATHS, visibleReachChannels, weekBars } from './api';
import { ConsentReachSection } from './ConsentReachSection';

/* «Cuántos te dejan escribirles» (0.34.0, revisión de módulos M11): por canal, cómo cambia, de dónde llegan y cómo subirlo. */

function wrap(node: ReactNode) {
    const workspace = {
        id: 'ws_1',
        name: 'Tienda Café',
        country: 'CO',
        timezone: 'America/Bogota',
        currency: 'COP',
        locale: 'es-CO',
        settings: {},
        status: 'active',
        role: 'viewer',
        abilities: ['viewWorkspace'],
    } as unknown as Workspace;
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <MemoryRouter>
                <WorkspaceContext.Provider value={{ workspace, me: { user: { id: 'usr_1' }, workspaces: [workspace] } } as never}>{node}</WorkspaceContext.Provider>
            </MemoryRouter>
        </QueryClientProvider>
    );
}

const EIGHT = Array.from({ length: 8 }, (_, i) => ({ from: `2026-10-${String(18 + i).padStart(2, '0')}`, granted: 0, revoked: 0 }));

function channel(patch: Partial<ConsentReachChannel>): ConsentReachChannel {
    return {
        channel: 'whatsapp',
        connected: true,
        granted: 0,
        pct: 0,
        reachable: 0,
        missing: 0,
        pending: 0,
        granted_30d: 0,
        revoked_30d: 0,
        weeks: EIGHT,
        sources: [],
        ...patch,
    };
}

function reach(patch: Partial<ConsentReach> = {}): ConsentReach {
    return {
        total: 1200,
        channels: [
            channel({
                granted: 640,
                pct: 53.3,
                reachable: 1000,
                missing: 310,
                granted_30d: 48,
                revoked_30d: 1,
                weeks: [...EIGHT.slice(0, 7), { from: '2026-12-06', granted: 12, revoked: 1 }],
                sources: [
                    { source: 'checkout', n: 400 },
                    { source: 'whatsapp', n: 200 },
                    { source: 'other', n: 40 },
                ],
            }),
            channel({ channel: 'email', connected: false, granted: 220, pct: 18.3, reachable: 900, missing: 600, pending: 3, sources: [{ source: 'form', n: 220 }] }),
            channel({ channel: 'sms', connected: false }),
        ],
        tips: [
            { key: 'ask_in_chat', channel: 'whatsapp', n: 310 },
            { key: 'capture_widget', channel: null, n: null },
            { key: 'connect_email', channel: 'email', n: 220 },
        ],
        ...patch,
    };
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
});

describe('cuántos te dejan escribirles (M11)', () => {
    it('muestra por canal el número, el %, cómo cambia, a quién nunca se le pidió y de dónde llegan', async () => {
        const get = vi.spyOn(api, 'get').mockResolvedValue(reach());
        render(wrap(<ConsentReachSection />));

        const wa = await screen.findByTestId('reach-whatsapp');
        expect(get).toHaveBeenCalledWith('/api/w/ws_1/consent/reach', expect.anything());
        expect(within(wa).getByText('640')).toBeInTheDocument();
        expect(within(wa).getByText(/\(53,3 %\) de tus 1\.200 contactos/)).toBeInTheDocument();
        expect(within(wa).getByTestId('reach-change')).toHaveTextContent('En 30 días: 48 nuevos y 1 se dio de baja.');
        expect(within(wa).getByRole('img', { name: /ocho semanas/ })).toBeInTheDocument();
        // A cuántos no se les ha pedido ya lo dice «Cómo subirlo», con su botón: no se repite en la tarjeta (0.84.0).
        expect(within(wa).queryByText(/nunca se les pidió permiso/)).toBeNull();
        expect(within(screen.getByTestId('tip-ask_in_chat')).getByText(/^310 personas con WhatsApp nunca te han dado permiso/)).toBeInTheDocument();
        expect(within(wa).getByText('Casilla del checkout')).toBeInTheDocument();
        expect(within(wa).getByText('Respondieron que sí por WhatsApp')).toBeInTheDocument();
        expect(within(wa).getByText('Otros')).toBeInTheDocument();

        const email = screen.getByTestId('reach-email');
        expect(within(email).getByText(/sin conectar/)).toBeInTheDocument();
        expect(within(email).getByText('Sin altas ni bajas en los últimos 30 días.')).toBeInTheDocument();
        expect(within(email).getByText('3 faltan por confirmar desde su correo.')).toBeInTheDocument();
        expect(within(email).getByText('600 personas tienen su correo y nunca se les pidió permiso.')).toBeInTheDocument();
        // Con un solo origen, la cifra sería la misma de arriba: basta decir cuál es.
        expect(within(email).getByText('Todos llegaron por: Formularios del sitio.')).toBeInTheDocument();
        expect(within(email).queryByRole('img')).not.toBeInTheDocument();
        // SMS sin conectar y sin permisos no se muestra.
        expect(screen.queryByTestId('reach-sms')).not.toBeInTheDocument();
    });

    it('dice cómo subirlo, con el enlace a donde se hace', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(reach());
        render(wrap(<ConsentReachSection />));

        const ask = await screen.findByTestId('tip-ask_in_chat');
        expect(ask).toHaveTextContent('310 personas con WhatsApp nunca te han dado permiso');
        expect(within(ask).getByRole('link', { name: /Ir a Conversaciones/ })).toHaveAttribute('href', '/w/ws_1/bandeja');
        expect(within(screen.getByTestId('tip-capture_widget')).getByRole('link')).toHaveAttribute('href', '/w/ws_1/en-el-sitio');
        expect(within(screen.getByTestId('tip-connect_email')).getByRole('link', { name: /Conectar el correo/ })).toHaveAttribute(
            'href',
            '/w/ws_1/conexiones?tarjeta=email',
        );
    });

    it('sin contactos lo dice, sin sugerencias', async () => {
        vi.spyOn(api, 'get').mockResolvedValue(reach({ total: 0, channels: [channel({}), channel({ channel: 'email' })], tips: [] }));
        render(wrap(<ConsentReachSection />));

        expect(await screen.findByText(/Todavía no tienes contactos/)).toBeInTheDocument();
        expect(screen.queryByText('Cómo subirlo')).not.toBeInTheDocument();
    });

    it('la lógica pura: canales visibles, barras en proporción y rutas de cada sugerencia', () => {
        expect(visibleReachChannels([channel({}), channel({ channel: 'sms', connected: false, granted: 2 })]).map((c) => c.channel)).toEqual(['whatsapp', 'sms']);
        expect(visibleReachChannels([channel({ channel: 'sms', connected: false })])).toEqual([]);
        expect(
            weekBars([
                { from: 'a', granted: 10, revoked: 5 },
                { from: 'b', granted: 0, revoked: 0 },
            ]),
        ).toEqual([
            { from: 'a', granted: 100, revoked: 50 },
            { from: 'b', granted: 0, revoked: 0 },
        ]);
        expect(weekBars([{ from: 'a', granted: 0, revoked: 0 }])).toEqual([{ from: 'a', granted: 0, revoked: 0 }]);
        expect(Object.keys(REACH_TIP_PATHS).sort()).toEqual(['ask_in_chat', 'capture_widget', 'connect_email', 'import', 'whatsapp_link']);
    });
});
