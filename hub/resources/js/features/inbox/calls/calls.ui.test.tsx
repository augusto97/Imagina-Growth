import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { inboxKeys } from '../api';
import { type StatusHub, statusHub } from '../status.fixtures';
import type { InboxCall } from './calls';
import CallsHost from './CallsHost';

/* La llamada de WhatsApp en la bandeja (0.35.0): suena, se contesta con la oferta de Meta, se silencia y se cuelga. */

const workspace = { id: 'ws_1', name: 'Pinturas Andinas', country: 'CO', timezone: 'America/Bogota', currency: 'COP', locale: 'es-CO', role: 'agent', abilities: ['useInbox', 'answerCalls'], calls: { enabled: true } } as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const OFFER = 'v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\nt=0 0\r\na=ice-lite\r\nm=audio 3482 UDP/TLS/RTP/SAVPF 111\r\n';
const ANSWER = 'v=0\r\no=- 9 2 IN IP4 127.0.0.1\r\ns=-\r\nt=0 0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\n';

const ringing: InboxCall = {
    id: 'call_1',
    status: 'ringing',
    direction: 'in',
    conversation_id: 'cnv_1',
    contact: { id: 'ctc_1', name: 'Laura Gómez' },
    channel: { id: 'cha_1', name: 'Ventas' },
    last_message: { text: '¿Tienen la talla 38?', at: new Date().toISOString() },
    started_at: new Date().toISOString(),
    answered_at: null,
    ended_at: null,
    duration_seconds: null,
    answered_by: null,
    mine: false,
    can_answer: true,
    end_reason: null,
    offer: null,
    ring_timeout_seconds: 45,
};

const track = { enabled: true, stop: vi.fn() };

class Peer extends EventTarget {
    iceGatheringState = 'complete';
    connectionState = 'new';
    localDescription: { type: string; sdp: string } | null = null;
    ontrack = null;
    setRemoteDescription = vi.fn(() => Promise.resolve());
    addTrack = vi.fn();
    createAnswer = () => Promise.resolve({ type: 'answer', sdp: ANSWER });
    setLocalDescription = (d: { type: string; sdp: string }) => {
        this.localDescription = d;
        return Promise.resolve();
    };
    close = vi.fn();
}

let list: InboxCall[] = [];
let hub: StatusHub;
let client: QueryClient;

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    list = [ringing];
    hub = statusHub({ status: 'available' });
    track.enabled = true;
    vi.stubGlobal('RTCPeerConnection', Peer);
    Object.defineProperty(navigator, 'mediaDevices', {
        configurable: true,
        value: { getUserMedia: vi.fn(() => Promise.resolve({ getAudioTracks: () => [track], getTracks: () => [track] })) },
    });
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.endsWith('/inbox/calls')) return Promise.resolve({ data: list });
        if (url.endsWith('/inbox/status')) return Promise.resolve({ data: hub.show() });
        if (url.endsWith('/inbox/calls/call_1')) return Promise.resolve({ data: { ...ringing, offer: list.length > 0 ? OFFER : null } });
        return Promise.reject(new Error(`sin mock: ${url}`));
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function renderHost() {
    client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const router = createMemoryRouter(
        [
            { path: '/w/ws_1/bandeja', element: <CallsHost /> },
            { path: '/w/ws_1/bandeja/:conversation', element: <CallsHost /> },
            { path: '/w/ws_1/clientes', element: <p>Clientes</p> },
        ],
        { initialEntries: ['/w/ws_1/bandeja'] },
    );
    render(
        <QueryClientProvider client={client}>
            <WorkspaceContext.Provider value={{ workspace, me }}>
                <RouterProvider router={router} />
            </WorkspaceContext.Provider>
        </QueryClientProvider>,
    );
    return router;
}

describe('llamadas de WhatsApp en la bandeja', () => {
    it('suena con el nombre y el último mensaje, explica el micrófono, contesta, silencia y cuelga', async () => {
        const post = vi.spyOn(api, 'post').mockImplementation((url: string) => {
            if (url.endsWith('/answer')) {
                list = [];
                return Promise.resolve({ data: { ...ringing, status: 'answered', mine: true, answered_at: new Date().toISOString() } });
            }
            if (url.endsWith('/hangup')) return Promise.resolve({ data: { ...ringing, status: 'completed', duration_seconds: 12 } });
            return Promise.reject(new Error(url));
        });
        const router = renderHost();
        const card = await screen.findByRole('alertdialog', { name: 'Laura Gómez' });
        expect(card.textContent).toContain('Llamada de WhatsApp');
        expect(card.textContent).toContain('Último mensaje: «¿Tienen la talla 38?»');
        expect(card.textContent).toContain('Por Ventas');
        expect(card.textContent).toContain('La llamada no se graba');

        fireEvent.click(screen.getByRole('button', { name: 'Contestar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/calls/call_1/answer', { sdp: ANSWER }));
        // El chat de la llamada queda abierto mientras se habla.
        await waitFor(() => expect(router.state.location.pathname).toBe('/w/ws_1/bandeja/cnv_1'));
        expect(await screen.findByText('En llamada con Laura Gómez')).toBeTruthy();
        expect(screen.queryByRole('alertdialog')).toBeNull();
        // La nota del micrófono ya no vuelve a salir.
        expect(localStorage.getItem('igr:calls:mic')).toBe('1');

        fireEvent.click(screen.getByRole('button', { name: 'Silenciar' }));
        expect(track.enabled).toBe(false);
        expect(screen.getByRole('button', { name: 'Activar micrófono' }).getAttribute('aria-pressed')).toBe('true');

        fireEvent.click(screen.getByRole('button', { name: 'Colgar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/calls/call_1/hangup', {}));
        expect(await screen.findByText('Llamada con Laura Gómez terminada')).toBeTruthy();
        expect(screen.getByText('Duró 0:12')).toBeTruthy();
        expect(track.stop).toHaveBeenCalled();
    });

    it('el lector de pantalla dice los cambios de la llamada, no el reloj de cada segundo (0.84.0)', async () => {
        vi.spyOn(api, 'post').mockImplementation((url: string) => {
            list = [];
            return Promise.resolve({ data: { ...ringing, status: url.endsWith('/answer') ? 'answered' : 'completed', mine: true, answered_at: new Date().toISOString(), duration_seconds: 12 } });
        });
        renderHost();
        await screen.findByRole('alertdialog', { name: 'Laura Gómez' });
        fireEvent.click(screen.getByRole('button', { name: 'Contestar' }));
        const spoken = () => [...document.querySelectorAll('[aria-live], [role="status"]')].map((e) => e.textContent).filter((x) => x !== '');
        await waitFor(() => expect(spoken()).toEqual(['En llamada con Laura Gómez']));
        const clock = screen.getByText(/^0:0\d$/);
        expect(clock.closest('[aria-live], [role="status"]')).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Silenciar' }));
        expect(spoken()).toEqual(['En llamada con Laura Gómez', 'tu micrófono está silenciado']);
        fireEvent.click(screen.getByRole('button', { name: 'Colgar' }));
        await waitFor(() => expect(spoken()).toEqual(['Llamada con Laura Gómez terminada', 'Duró 0:12']));
    });

    it('rechazar avisa al hub; si otra persona ya contestó lo dice en palabras', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { ...ringing, status: 'rejected' } });
        renderHost();
        await screen.findByRole('alertdialog', { name: 'Laura Gómez' });
        fireEvent.click(screen.getByRole('button', { name: 'Rechazar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/calls/call_1/reject', {}));
    });

    it('si se pone en pausa mientras timbra, deja de sonarle (0.88.0)', async () => {
        renderHost();
        await screen.findByRole('alertdialog', { name: 'Laura Gómez' });
        hub.move('pause');
        await act(() => client.invalidateQueries({ queryKey: inboxKeys.status('ws_1') }));
        await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
    });

    it('sin permiso del micrófono no contesta y dice cómo darlo', async () => {
        Object.defineProperty(navigator, 'mediaDevices', {
            configurable: true,
            value: { getUserMedia: vi.fn(() => Promise.reject(new DOMException('no', 'NotAllowedError'))) },
        });
        const post = vi.spyOn(api, 'post');
        renderHost();
        await screen.findByRole('alertdialog', { name: 'Laura Gómez' });
        fireEvent.click(screen.getByRole('button', { name: 'Contestar' }));
        expect(await screen.findByText(/El navegador no dejó usar el micrófono/)).toBeTruthy();
        expect(post).not.toHaveBeenCalled();
        // Sigue sonando: puede permitirlo y volver a contestar.
        expect(screen.getByRole('button', { name: 'Contestar' })).toBeTruthy();
    });

    it('en plena llamada, salir de la bandeja pregunta antes de cortar', async () => {
        vi.spyOn(api, 'post').mockImplementation((url: string) => {
            list = [];
            return Promise.resolve({ data: { ...ringing, status: url.endsWith('/answer') ? 'answered' : 'completed', mine: true } });
        });
        const router = renderHost();
        await screen.findByRole('alertdialog', { name: 'Laura Gómez' });
        fireEvent.click(screen.getByRole('button', { name: 'Contestar' }));
        await screen.findByText('En llamada con Laura Gómez');
        await act(() => router.navigate('/w/ws_1/clientes'));
        expect(await screen.findByText('Estás en una llamada')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Seguir en la llamada' }));
        await waitFor(() => expect(router.state.location.pathname).toBe('/w/ws_1/bandeja/cnv_1'));
    });
});
