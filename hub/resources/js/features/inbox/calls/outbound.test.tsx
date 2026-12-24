import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api, ApiError } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useOutcome } from '@/features/outcome/store';
import { callPermissionLine, eventLine } from '../lib';
import type { ChatEvent } from '../types';
import CallDialog from './CallDialog';
import { apiProblem, callReducer, type InboxCall, inCall, mineLive } from './calls';
import CallsHost from './CallsHost';
import { CallsMetrics } from './CallsMetrics';
import { useDialer } from './dial';
import { type CallingState, type CallPermissionRequestState, canDial, dialBlock, permissionLine, requestBody, requestProblem, showsRequest, streakLeft } from './outbound';
import { type CallStats, hasOutbound } from './stats';

/*
 * Llamar desde el chat y «¿Te podemos llamar?» (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): la lógica pura, el
 * diálogo, la llamada que hace el navegador (oferta → hub → respuesta de Meta → contesta), la historia y las cifras.
 */

const workspace = {
    id: 'ws_1',
    name: 'Pinturas Andinas',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    role: 'agent',
    abilities: ['useInbox', 'answerCalls'],
    calls: { enabled: true },
} as unknown as Workspace;
const me = { user: { id: 'usr_1', name: 'Ana', locale: 'es-CO' }, workspaces: [workspace], require_two_factor: false } as never;

const OFFER = 'v=0\r\no=- 7 2 IN IP4 127.0.0.1\r\ns=-\r\nt=0 0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\na=setup:actpass\r\n';
const ANSWER = 'v=0\r\no=- 5 2 IN IP4 157.240.0.1\r\ns=-\r\nt=0 0\r\na=ice-lite\r\nm=audio 3480 UDP/TLS/RTP/SAVPF 111\r\na=setup:passive\r\n';

const request: CallPermissionRequestState = {
    can: true,
    via: 'interactive',
    reason: null,
    message: null,
    until: null,
    templates: [],
    default_text: '¿Te podemos llamar por WhatsApp para ayudarte mejor?',
    text_max: 1024,
};

const callable: CallingState = {
    offered: true,
    can_call: true,
    reason: null,
    message: null,
    permission: { status: 'temporary', source: 'callback', expires_at: '2026-12-19T15:00:00Z', unanswered_streak: 0, ended_reason: null },
    purpose: 'service',
    policy: { allowed: true, reason: null, label: null, until: null },
    cost: {
        per_minute: 32,
        currency: 'COP',
        usd_per_minute: 0.008,
        country: 'CO',
        verified: false,
        source: 'https://developers.facebook.com/pricing',
        fx: { currency: 'COP', fx: { rate: 4000, date: '2026-12-01', source: 'open.er-api.com', manual: false, stale: false }, attribution_url: 'https://www.exchangerate-api.com' },
    },
    daily: { used: 3, max: 100 },
    live: null,
    request: { ...request, can: false, reason: 'has_permission', message: 'Ya tienes su permiso para llamarle.' },
};

const outCall: InboxCall = {
    id: 'call_9',
    status: 'ringing',
    direction: 'out',
    conversation_id: 'cnv_1',
    contact: { id: 'ctc_1', name: 'Laura Gómez' },
    channel: { id: 'cha_1', name: 'Ventas' },
    last_message: null,
    started_at: new Date().toISOString(),
    answered_at: null,
    ended_at: null,
    duration_seconds: null,
    answered_by: null,
    placed_by: { id: 'usr_1', name: 'Ana' },
    purpose: 'service',
    mine: true,
    can_answer: false,
    end_reason: null,
    offer: null,
    answer: null,
    cost: null,
    ring_timeout_seconds: 75,
};

const track = { enabled: true, stop: vi.fn() };
const peers: Peer[] = [];

class Peer extends EventTarget {
    iceGatheringState = 'complete';
    connectionState = 'new';
    localDescription: { type: string; sdp: string } | null = null;
    ontrack = null;
    setRemoteDescription = vi.fn(() => Promise.resolve());
    addTrack = vi.fn();
    createOffer = () => Promise.resolve({ type: 'offer', sdp: OFFER });
    createAnswer = () => Promise.resolve({ type: 'answer', sdp: ANSWER });
    setLocalDescription = (d: { type: string; sdp: string }) => {
        this.localDescription = d;
        return Promise.resolve();
    };
    close = vi.fn();
    constructor() {
        super();
        peers.push(this);
    }
}

let detail: InboxCall = outCall;
let calling: CallingState = callable;

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    localStorage.clear();
    useDialer.setState({ target: null, busy: false });
    detail = outCall;
    calling = callable;
    peers.length = 0;
    vi.stubGlobal('RTCPeerConnection', Peer);
    Object.defineProperty(navigator, 'mediaDevices', {
        configurable: true,
        value: { getUserMedia: vi.fn(() => Promise.resolve({ getAudioTracks: () => [track], getTracks: () => [track] })) },
    });
    vi.spyOn(api, 'get').mockImplementation((url: string) => {
        if (url.endsWith('/inbox/calls')) return Promise.resolve({ data: [] });
        if (url.endsWith('/inbox/calls/call_9')) return Promise.resolve({ data: detail });
        if (url.endsWith('/inbox/conversations/cnv_1/calling')) return Promise.resolve({ data: calling });
        return Promise.reject(new Error(`sin mock: ${url}`));
    });
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function wrap(children: React.ReactNode, ws: Workspace = workspace) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const router = createMemoryRouter([{ path: '/w/ws_1/bandeja/:conversation', element: children }], { initialEntries: ['/w/ws_1/bandeja/cnv_1'] });
    return render(
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <WorkspaceContext.Provider value={{ workspace: ws, me }}>
                    <RouterProvider router={router} />
                </WorkspaceContext.Provider>
            </TooltipProvider>
        </QueryClientProvider>,
    );
}

describe('lógica pura de llamar', () => {
    it('el permiso en palabras, la racha sin contestar y si se puede llamar', () => {
        expect(permissionLine(callable.permission)).toEqual({ key: 'inbox.dial.permission.callback', values: { when: '2026-12-19T15:00:00Z' } });
        expect(permissionLine({ status: 'permanent', source: 'request', expires_at: null, unanswered_streak: 0, ended_reason: null }).key).toBe('inbox.dial.permission.permanent');
        expect(permissionLine({ status: 'none', source: null, expires_at: null, unanswered_streak: 0, ended_reason: 'unanswered' }).key).toBe('inbox.dial.permission.unanswered');
        expect(permissionLine(undefined).key).toBe('inbox.dial.permission.none');

        expect(streakLeft({ status: 'temporary', source: 'request', expires_at: null, unanswered_streak: 3, ended_reason: null })).toBe(1);
        expect(streakLeft({ status: 'temporary', source: 'request', expires_at: null, unanswered_streak: 1, ended_reason: null })).toBeNull();

        expect(canDial(callable, false)).toBe(true);
        expect(canDial(callable, true)).toBe(false);
        expect(dialBlock(callable, true)).toEqual({ message: null, until: null, talking: true });
        const sunday: CallingState = {
            ...callable,
            can_call: false,
            reason: 'later',
            message: 'Fuera del horario legal',
            policy: { allowed: false, reason: 'quiet_hours', label: 'Fuera del horario legal', until: '2026-12-14T13:00:00Z' },
        };
        expect(dialBlock(sunday, false)).toEqual({ message: 'Fuera del horario legal', until: '2026-12-14T13:00:00Z', talking: false });
        expect(canDial({ offered: false }, false)).toBe(false);
    });

    it('«¿Te podemos llamar?»: el texto propio o la plantilla, y no se ofrece si ya hay permiso', () => {
        expect(showsRequest(callable)).toBe(false);
        expect(showsRequest({ ...callable, request })).toBe(true);
        expect(requestBody(request, { text: request.default_text, templateId: '' })).toEqual({});
        expect(requestBody(request, { text: ' ¿Te llamo en 5 minutos? ', templateId: '' })).toEqual({ text: '¿Te llamo en 5 minutos?' });
        const tpl: CallPermissionRequestState = { ...request, via: 'template', templates: [{ id: 'tpl_1', name: 'Permiso para llamar', category: 'UTILITY' }] };
        expect(requestBody(tpl, { text: '', templateId: 'tpl_1' })).toEqual({ template_id: 'tpl_1' });
        expect(requestProblem(tpl, { text: '', templateId: '' })).toBe('pick_template');
        expect(requestProblem({ ...request, text_max: 5 }, { text: 'demasiado largo', templateId: '' })).toBe('too_long');
    });

    it('la máquina de estados de la llamada que hago: preparar, timbra, contesta, colgar antes', () => {
        let s = callReducer(null, { type: 'dial', target: { conversationId: 'cnv_1', name: 'Laura' } });
        expect(s).toMatchObject({ id: '', phase: 'connecting', outbound: true });
        expect(inCall(s)).toBe(true);
        // No se contesta otra mientras se llama.
        expect(callReducer(s, { type: 'answer', call: { ...outCall, direction: 'in', id: 'call_2' } })).toBe(s);
        s = callReducer(s, { type: 'placed', id: 'call_9' });
        expect(s).toMatchObject({ id: 'call_9', phase: 'dialing' });
        expect(callReducer(s, { type: 'hangup' })?.phase).toBe('ending');
        s = callReducer(s, { type: 'accepted', at: 1_000 });
        expect(s).toMatchObject({ phase: 'live', since: 1_000 });
        // Sin contestar: termina sin duración.
        const missed = callReducer(callReducer(callReducer(null, { type: 'dial', target: { conversationId: 'cnv_1', name: 'Laura' } }), { type: 'placed', id: 'call_9' }), {
            type: 'ended',
            at: 5_000,
        });
        expect(missed).toMatchObject({ phase: 'ended', seconds: null, outbound: true });
    });

    it('al recargar, la que hice y sigue timbrando queda para colgar; el 409 del hub va en palabras', () => {
        expect(mineLive([outCall])?.id).toBe('call_9');
        expect(mineLive([{ ...outCall, mine: false }])).toBeNull();
        const refused = new ApiError(409, 'conflict', 'Para llamarle necesitas su permiso.', {}, { message: 'Para llamarle necesitas su permiso.', reason: 'no_permission' });
        expect(apiProblem(refused)).toEqual({ problem: 'refused', message: 'Para llamarle necesitas su permiso.' });
    });
});

describe('el diálogo «Llamar»', () => {
    it('dice el permiso, que es de servicio, el costo estimado y deja la llamada para la bandeja', async () => {
        const onClose = vi.fn();
        wrap(<CallDialog conversationId="cnv_1" name="Laura Gómez" talking={false} onClose={onClose} />);
        expect(await screen.findByText(/Te llamó hace poco: puedes devolverle la llamada hasta el/)).toBeTruthy();
        expect(screen.getByText(/no cuenta como mensaje de marketing/)).toBeTruthy();
        expect(screen.getByText(/Cuesta unos .*32 por minuto \(estimado\)/)).toBeTruthy();
        expect(screen.getByText(/Tarifa por confirmar/)).toBeTruthy();
        // El precio en pesos cita la tasa de cambio y su fuente (revisión 2026-12).
        expect(screen.getByText(/1 USD = 4\.000 COP/)).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Tasas de Exchange Rate API' }).getAttribute('href')).toBe('https://www.exchangerate-api.com');
        expect(screen.getByText(/3 de 100 llamadas conectadas/)).toBeTruthy();
        expect(screen.queryByText('¿Te podemos llamar?')).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Llamar ahora' }));
        expect(useDialer.getState().target).toEqual({ conversationId: 'cnv_1', name: 'Laura Gómez' });
        expect(onClose).toHaveBeenCalled();
    });

    it('sin permiso no deja llamar y pide el permiso con el mensaje de WhatsApp', async () => {
        calling = {
            ...callable,
            can_call: false,
            reason: 'no_permission',
            message: 'Para llamarle necesitas su permiso: pídeselo con «¿Te podemos llamar?».',
            permission: { status: 'none', source: null, expires_at: null, unanswered_streak: 0, ended_reason: null },
            purpose: 'sales',
            request,
        };
        const post = vi.spyOn(api, 'post').mockResolvedValue({ data: { via: 'interactive', message_id: 'msg_1', sent_at: new Date().toISOString() } });
        wrap(<CallDialog conversationId="cnv_1" name="Laura Gómez" talking={false} onClose={vi.fn()} />);
        expect(await screen.findByText(/pídeselo con «¿Te podemos llamar\?»/)).toBeTruthy();
        expect(screen.getByText(/nunca domingos ni festivos/)).toBeTruthy();
        expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Llamar ahora' }).disabled).toBe(true);

        fireEvent.change(screen.getByLabelText('Mensaje'), { target: { value: '¿Te llamo para mostrarte los colores?' } });
        fireEvent.click(screen.getByRole('button', { name: 'Pedir permiso para llamar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/call-permission', { text: '¿Te llamo para mostrarte los colores?' }));
    });
});

describe('la llamada que hace el navegador', () => {
    it('arma la oferta, el hub la manda a Meta, pone la respuesta de Meta y pasa a «En llamada» al contestar', async () => {
        const post = vi.spyOn(api, 'post').mockImplementation((url: string) => {
            if (url.endsWith('/inbox/conversations/cnv_1/calls'))
                return Promise.resolve({
                    data: { id: 'call_9', status: 'ringing', direction: 'out', purpose: 'service', conversation_id: 'cnv_1', started_at: new Date().toISOString(), timeout_seconds: 75 },
                });
            if (url.endsWith('/hangup')) return Promise.resolve({ data: { ...outCall, status: 'completed', duration_seconds: 30 } });
            return Promise.reject(new Error(url));
        });
        wrap(<CallsHost />);
        useDialer.getState().request({ conversationId: 'cnv_1', name: 'Laura Gómez' });

        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/conversations/cnv_1/calls', { sdp: OFFER }));
        expect(await screen.findByText('Llamando a Laura Gómez…')).toBeTruthy();
        expect(useDialer.getState().busy).toBe(true);

        // Meta contestó: la respuesta SDP y el estado llegan al pedir la llamada.
        detail = { ...outCall, status: 'answered', answer: ANSWER, answered_at: new Date().toISOString() };
        expect(await screen.findByText('En llamada con Laura Gómez', {}, { timeout: 4_000 })).toBeTruthy();
        expect(peers.at(-1)?.setRemoteDescription).toHaveBeenCalledWith({ type: 'answer', sdp: ANSWER });

        fireEvent.click(screen.getByRole('button', { name: 'Colgar' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/calls/call_9/hangup', {}));
        expect(await screen.findByText('Llamada con Laura Gómez terminada')).toBeTruthy();
    });

    it('al terminar pregunta cómo te fue, solo a quien usa el embudo (0.92.0)', async () => {
        const ended = { data: { ...outCall, status: 'completed', duration_seconds: 65 } };
        const get = vi.spyOn(api, 'get').mockImplementation((url: string) =>
            Promise.resolve(url.includes('/leads/outcome') ? { ask: { key: 'call:call_9' } } : url.endsWith('/inbox/calls/call_9') ? { data: { ...outCall, status: 'answered', answer: ANSWER } } : { data: [] }),
        );
        const post = vi.spyOn(api, 'post').mockImplementation((url: string) => Promise.resolve(url.endsWith('/hangup') ? ended : { data: outCall }));
        const asked = () => get.mock.calls.filter(([url]) => url.includes('/leads/outcome')).map(([url]) => url);
        useOutcome.setState({ open: null, busy: false });
        const call = async () => {
            useDialer.getState().request({ conversationId: 'cnv_1', name: 'Laura Gómez' });
            await screen.findByText('En llamada con Laura Gómez', {}, { timeout: 4_000 });
            fireEvent.click(screen.getByRole('button', { name: 'Colgar' }));
            await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/inbox/calls/call_9/hangup', {}));
            await screen.findByText('Llamada con Laura Gómez terminada');
        };
        wrap(<CallsHost />);
        await call();
        expect(asked()).toEqual([]);
        cleanup();
        wrap(<CallsHost />, { ...workspace, abilities: [...workspace.abilities, 'useLeads'] });
        await call();
        await waitFor(() => expect(asked()).toEqual(['/api/w/ws_1/leads/outcome?call=call_9']));
        await waitFor(() => expect(useOutcome.getState().open?.ask.key).toBe('call:call_9'));
    }, 15_000);

    it('si el hub no deja (sin permiso), lo dice en palabras y suelta el micrófono', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(409, 'conflict', 'Para llamarle necesitas su permiso.', {}, { message: 'Para llamarle necesitas su permiso.', reason: 'no_permission' }));
        track.stop.mockClear();
        wrap(<CallsHost />);
        useDialer.getState().request({ conversationId: 'cnv_1', name: 'Laura Gómez' });
        expect(await screen.findByText(/Para llamarle necesitas su permiso\./)).toBeTruthy();
        expect(track.stop).toHaveBeenCalled();
    });
});

describe('la historia y las cifras', () => {
    const event = (kind: ChatEvent['kind'], data: ChatEvent['data'], actor: ChatEvent['actor'] = { kind: 'user', name: 'Ana' }): ChatEvent => ({ id: 1, kind, at: '2026-12-10T15:00:00Z', actor, data });

    it('las llamadas del negocio y el permiso en la historia del chat', () => {
        expect(eventLine(event('call', { call_status: 'completed', seconds: 240, user: 'Ana', direction: 'out' }))).toEqual({
            key: 'inbox.timeline.callOutCompleted',
            values: { time: '4 min', name: 'Ana' },
        });
        expect(eventLine(event('call', { call_status: 'missed', user: 'Ana', direction: 'out' }))?.key).toBe('inbox.timeline.callOutMissed');
        expect(eventLine(event('call', { call_status: 'rejected', direction: 'out' }))?.key).toBe('inbox.timeline.callOutRejected');
        expect(eventLine(event('call_permission', { state: 'requested', via: 'interactive' }))).toEqual({ key: 'inbox.timeline.callPermissionRequested', values: { name: 'Ana' } });
        expect(callPermissionLine(event('call_permission', { state: 'granted', permission: 'temporary', until: '2026-12-17T15:00:00Z' }, { kind: 'contact', name: null }))).toEqual({
            key: 'inbox.timeline.callPermissionUntil',
            values: { when: '2026-12-17T15:00:00Z' },
        });
        expect(callPermissionLine(event('call_permission', { state: 'granted', permission: 'permanent' }))?.key).toBe('inbox.timeline.callPermissionPermanent');
        expect(callPermissionLine(event('call_permission', { state: 'denied' }))?.key).toBe('inbox.timeline.callPermissionDenied');
        expect(callPermissionLine(event('call_permission', { state: 'revoked', reason: 'unanswered' }))?.key).toBe('inbox.timeline.callPermissionUnanswered');
        for (const key of ['callOutCompleted', 'callOutMissed', 'callPermissionUntil', 'callPermissionUnanswered']) expect(i18n.exists(`inbox.timeline.${key}`)).toBe(true);
    });

    it('Métricas: hechas, contestadas, tiempo y costo (estimado)', () => {
        const outbound = { made: 5, answered: 3, talk_seconds: 600, cost: 1800, currency: 'COP', estimated: true };
        const stats: CallStats = {
            received: 0,
            answered: 0,
            missed: 0,
            missed_rate: null,
            answer_seconds: null,
            duration_seconds: null,
            talk_seconds: 0,
            by_person: [],
            by_day: [],
            outbound,
        };
        expect(hasOutbound(stats)).toBe(true);
        expect(hasOutbound({ ...stats, outbound: { ...outbound, made: 0 } })).toBe(false);
        wrap(<CallsMetrics stats={stats} />);
        expect(screen.getByText('Llamadas hechas')).toBeTruthy();
        expect(screen.getByText('3 contestadas')).toBeTruthy();
        expect(screen.getByText('Estimado con la tarifa de Meta por minuto')).toBeTruthy();
        expect(screen.queryByText('Todavía no hay llamadas en este periodo.')).toBeNull();
    });
});
