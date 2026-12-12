import { describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/lib/api';
import { callDurationWords, eventLine } from '../lib';
import type { ChatEvent } from '../types';
import {
    apiProblem,
    callReducer,
    callsChannel,
    formatElapsed,
    type InboxCall,
    inCall,
    incoming,
    leavesInbox,
    micProblem,
    mineLive,
    needsMicNote,
    rememberMic,
    ringLeft,
    secondsSince,
} from './calls';
import { AUDIO_CONSTRAINTS, answerOffer, type CallMedia, CallSetupError } from './webrtc';

/* Llamadas de WhatsApp en la bandeja (0.35.0): la lógica pura y el armado de la respuesta WebRTC con la oferta de Meta. */

const OFFER = 'v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\ns=-\r\nt=0 0\r\na=ice-lite\r\nm=audio 3482 UDP/TLS/RTP/SAVPF 111\r\n';
const ANSWER = 'v=0\r\no=- 9 2 IN IP4 127.0.0.1\r\ns=-\r\nt=0 0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\na=candidate:1 1 udp 1 192.168.1.5 50000 typ host\r\n';

function call(over: Partial<InboxCall> = {}): InboxCall {
    return {
        id: 'call_1',
        status: 'ringing',
        direction: 'in',
        conversation_id: 'cnv_1',
        contact: { id: 'ctc_1', name: 'Laura Gómez' },
        channel: { id: 'cha_1', name: 'Ventas' },
        last_message: { text: '¿Tienen la talla 38?', at: '2026-11-17T15:00:00Z' },
        started_at: '2026-11-17T15:00:00Z',
        answered_at: null,
        ended_at: null,
        duration_seconds: null,
        answered_by: null,
        mine: false,
        can_answer: true,
        end_reason: null,
        offer: null,
        ring_timeout_seconds: 45,
        ...over,
    };
}

describe('llamadas: lógica pura', () => {
    it('arma el canal privado de cada persona', () => {
        expect(callsChannel('ws_1', 'usr_9')).toBe('workspace.ws_1.calls.usr_9');
    });

    it('formatea el tiempo de la llamada', () => {
        expect(formatElapsed(0)).toBe('0:00');
        expect(formatElapsed(5)).toBe('0:05');
        expect(formatElapsed(754)).toBe('12:34');
        expect(formatElapsed(3723)).toBe('1:02:03');
        expect(formatElapsed(-4)).toBe('0:00');
    });

    it('cuenta los segundos que quedan para contestar, sin negativos', () => {
        const start = Date.parse('2026-11-17T15:00:00Z');
        expect(ringLeft(call(), start + 10_000)).toBe(35);
        expect(ringLeft(call(), start + 90_000)).toBe(0);
        expect(secondsSince(start, start - 5_000)).toBe(0);
        expect(secondsSince('no es fecha', start)).toBe(0);
    });

    it('solo suenan las que puedo contestar, la más antigua primero, sin la que atiendo', () => {
        const list = [
            call({ id: 'call_b', started_at: '2026-11-17T15:00:10Z' }),
            call({ id: 'call_a', started_at: '2026-11-17T15:00:00Z' }),
            call({ id: 'call_c', can_answer: false }),
            call({ id: 'call_d', status: 'answered', mine: true }),
        ];
        expect(incoming(list).map((c) => c.id)).toEqual(['call_a', 'call_b']);
        expect(incoming(list, 'call_a').map((c) => c.id)).toEqual(['call_b']);
        expect(mineLive(list)?.id).toBe('call_d');
        expect(mineLive([call()])).toBeNull();
    });

    it('salir de la bandeja: el chat no, el estudio del agente y otras secciones sí', () => {
        expect(leavesInbox('ws_1', '/w/ws_1/bandeja')).toBe(false);
        expect(leavesInbox('ws_1', '/w/ws_1/bandeja/cnv_9')).toBe(false);
        expect(leavesInbox('ws_1', '/w/ws_1/bandeja/agente')).toBe(true);
        expect(leavesInbox('ws_1', '/w/ws_1/clientes')).toBe(true);
        expect(leavesInbox('ws_1', '/w/ws_2/bandeja')).toBe(true);
    });

    it('traduce los errores del micrófono y del hub', () => {
        expect(micProblem({ name: 'NotAllowedError' })).toBe('mic_denied');
        expect(micProblem(new DOMException('x', 'NotFoundError'))).toBe('no_mic');
        expect(micProblem({ name: 'NotReadableError' })).toBe('mic_busy');
        expect(micProblem(new Error('raro'))).toBe('webrtc');
        expect(apiProblem(new ApiError(409, 'conflict', 'Otra persona…', {}, { reason: 'taken' }))).toEqual({ problem: 'taken', message: null });
        expect(apiProblem(new ApiError(422, 'validation', 'Meta dijo que no', {}, { reason: 'meta' }))).toEqual({ problem: 'meta', message: 'Meta dijo que no' });
        expect(apiProblem(new ApiError(404, 'not_found', 'No'))).toEqual({ problem: 'ended', message: null });
        expect(apiProblem(new TypeError('Failed to fetch'))).toEqual({ problem: 'network', message: null });
    });

    it('recorre la llamada: suena, conecta, silencia, cuelga y termina con su duración', () => {
        let s = callReducer(null, { type: 'answer', call: call() });
        expect(s?.phase).toBe('connecting');
        expect(inCall(s)).toBe(true);
        // Mientras conecta no se contesta otra.
        expect(callReducer(s, { type: 'answer', call: call({ id: 'call_2' }) })?.id).toBe('call_1');
        s = callReducer(s, { type: 'connected', at: 1_000 });
        expect(s).toMatchObject({ phase: 'live', since: 1_000 });
        s = callReducer(s, { type: 'mute', muted: true });
        expect(s?.muted).toBe(true);
        s = callReducer(s, { type: 'audio', state: 'lost' });
        expect(s?.audioLost).toBe(true);
        s = callReducer(s, { type: 'audio', state: 'connected' });
        expect(s?.audioLost).toBe(false);
        s = callReducer(s, { type: 'hangup' });
        expect(s?.phase).toBe('ending');
        s = callReducer(s, { type: 'ended', at: 1_000 + 252_000 });
        expect(s).toMatchObject({ phase: 'ended', seconds: 252, muted: false });
        expect(inCall(s)).toBe(false);
        // Lo que diga el hub de la duración gana.
        expect(callReducer(callReducer(callReducer(null, { type: 'answer', call: call() }), { type: 'connected', at: 0 }), { type: 'ended', at: 9_000, seconds: 240 })?.seconds).toBe(240);
        expect(callReducer(s, { type: 'clear' })).toBeNull();
    });

    it('una falla deja volver a contestar; una llamada que recargué queda huérfana para colgarla', () => {
        let s = callReducer(null, { type: 'answer', call: call() });
        s = callReducer(s, { type: 'fail', problem: 'mic_denied' });
        expect(s).toMatchObject({ phase: 'failed', problem: 'mic_denied' });
        expect(inCall(s)).toBe(false);
        s = callReducer(s, { type: 'answer', call: call() });
        expect(s?.phase).toBe('connecting');

        const orphan = callReducer(null, { type: 'resume', call: call({ status: 'answered', mine: true, answered_at: '2026-11-17T15:00:05Z' }) });
        expect(orphan).toMatchObject({ phase: 'live', orphan: true, since: Date.parse('2026-11-17T15:00:05Z') });
        // Huérfana: no bloquea la salida, porque ya no hay audio que cuidar.
        expect(inCall(orphan)).toBe(false);
    });

    it('la nota del micrófono sale hasta la primera vez que se contesta', () => {
        const store = new Map<string, string>();
        const storage = { getItem: (k: string) => store.get(k) ?? null, setItem: (k: string, v: string) => void store.set(k, v) };
        expect(needsMicNote(storage)).toBe(true);
        rememberMic(storage);
        expect(needsMicNote(storage)).toBe(false);
        expect(needsMicNote({ getItem: () => { throw new Error('bloqueado'); } })).toBe(true);
    });
});

describe('llamadas: la historia del chat', () => {
    const ev = (data: ChatEvent['data']): ChatEvent => ({ id: 1, kind: 'call', at: '2026-11-17T15:04:00Z', actor: { kind: 'user', name: 'Ana' }, data });

    it('dice la duración y quién atendió, o por qué se perdió', () => {
        expect(callDurationWords(45)).toBe('45 s');
        expect(callDurationWords(240)).toBe('4 min');
        expect(callDurationWords(3_900)).toBe('1 h 5 min');
        expect(callDurationWords(7_200)).toBe('2 h');
        expect(eventLine(ev({ call_status: 'completed', seconds: 240, user: 'Ana' }))).toEqual({ key: 'inbox.timeline.callCompleted', values: { time: '4 min', name: 'Ana' } });
        expect(eventLine(ev({ call_status: 'completed', seconds: 30 }))).toEqual({ key: 'inbox.timeline.callCompletedNoName', values: { time: '30 s' } });
        expect(eventLine(ev({ call_status: 'missed', reason: 'out_of_hours' }))?.key).toBe('inbox.timeline.callMissed_out_of_hours');
        expect(eventLine(ev({ call_status: 'missed', reason: 'customer' }))?.key).toBe('inbox.timeline.callMissed');
        expect(eventLine(ev({ call_status: 'rejected', user: 'Ana' }))).toEqual({ key: 'inbox.timeline.callRejected', values: { name: 'Ana' } });
        expect(eventLine(ev({ call_status: 'failed' }))?.key).toBe('inbox.timeline.callFailed');
        expect(eventLine(ev({}))).toBeNull();
    });
});

/* WebRTC sin navegador: un RTCPeerConnection y un getUserMedia de mentira. */

class FakeTrack {
    enabled = true;
    stopped = false;
    stop() {
        this.stopped = true;
    }
}

class FakePeer extends EventTarget {
    static last: FakePeer | null = null;
    iceGatheringState: RTCIceGatheringState = 'gathering';
    connectionState: RTCPeerConnectionState = 'new';
    localDescription: { type: string; sdp: string } | null = null;
    remote: RTCSessionDescriptionInit | null = null;
    added: unknown[] = [];
    closed = false;
    ontrack: ((e: { streams: unknown[]; track: unknown }) => void) | null = null;
    constructor(readonly config: RTCConfiguration, private readonly fail: 'remote' | null = null) {
        super();
        FakePeer.last = this;
    }
    setRemoteDescription(d: RTCSessionDescriptionInit) {
        if (this.fail === 'remote') return Promise.reject(new Error('SDP inválido'));
        this.remote = d;
        return Promise.resolve();
    }
    addTrack(track: unknown) {
        this.added.push(track);
    }
    createAnswer() {
        return Promise.resolve({ type: 'answer', sdp: 'v=0\r\nsin-candidatos\r\n' });
    }
    setLocalDescription(d: { type: string; sdp: string }) {
        this.localDescription = d;
        // El navegador junta los candidatos después: la respuesta completa es la de `localDescription`.
        setTimeout(() => {
            this.localDescription = { type: 'answer', sdp: ANSWER };
            this.iceGatheringState = 'complete';
            this.dispatchEvent(new Event('icegatheringstatechange'));
        }, 5);
        return Promise.resolve();
    }
    close() {
        this.closed = true;
    }
    setState(state: RTCPeerConnectionState) {
        this.connectionState = state;
        this.dispatchEvent(new Event('connectionstatechange'));
    }
}

function media(options: { mic?: Error; peerFails?: 'remote' } = {}) {
    const track = new FakeTrack();
    const stream = { getAudioTracks: () => [track], getTracks: () => [track] } as unknown as MediaStream;
    const getUserMedia = vi.fn<(c: MediaStreamConstraints) => Promise<MediaStream>>(() => (options.mic ? Promise.reject(options.mic) : Promise.resolve(stream)));
    const m: CallMedia = {
        getUserMedia,
        createPeer: (config) => new FakePeer(config, options.peerFails ?? null) as unknown as RTCPeerConnection,
    };
    return { m, track, getUserMedia };
}

describe('llamadas: contestar la oferta de Meta', () => {
    it('pide solo el micrófono, usa la oferta, espera los candidatos y devuelve la respuesta completa', async () => {
        const { m, track, getUserMedia } = media();
        const remote = vi.fn();
        const session = await answerOffer(OFFER, { media: m, onRemote: remote, gatherMs: 500 });
        expect(getUserMedia).toHaveBeenCalledWith(AUDIO_CONSTRAINTS);
        expect(AUDIO_CONSTRAINTS.video).toBe(false);
        const peer = FakePeer.last as FakePeer;
        expect(peer.remote).toEqual({ type: 'offer', sdp: OFFER });
        expect(peer.added).toEqual([track]);
        // Sin servidores STUN/TURN: Meta usa ICE-lite y reconoce al navegador por las pruebas de conectividad.
        expect(peer.config.iceServers).toEqual([]);
        expect(session.sdp).toBe(ANSWER);

        const fakeStream = {};
        peer.ontrack?.({ streams: [fakeStream], track: {} });
        expect(remote).toHaveBeenCalledWith(fakeStream);

        const states: string[] = [];
        session.onState((s) => states.push(s));
        peer.setState('connected');
        peer.setState('disconnected');
        peer.setState('failed');
        expect(states).toEqual(['connected', 'lost', 'failed']);

        session.mute(true);
        expect(track.enabled).toBe(false);
        session.mute(false);
        expect(track.enabled).toBe(true);
        session.close();
        session.close();
        expect(track.stopped).toBe(true);
        expect(peer.closed).toBe(true);
    });

    it('sin candidatos a tiempo, sale con lo que hay', async () => {
        vi.useFakeTimers();
        try {
            const { m } = media();
            const promise = answerOffer(OFFER, { media: m, gatherMs: 1 });
            await vi.advanceTimersByTimeAsync(2);
            const session = await promise;
            expect(session.sdp.startsWith('v=0')).toBe(true);
        } finally {
            vi.useRealTimers();
        }
    });

    it('sin permiso del micrófono no abre la conexión', async () => {
        const { m } = media({ mic: new DOMException('denegado', 'NotAllowedError') });
        FakePeer.last = null;
        await expect(answerOffer(OFFER, { media: m })).rejects.toEqual(new CallSetupError('mic_denied'));
        expect(FakePeer.last).toBeNull();
    });

    it('si la conexión falla, suelta el micrófono y cierra todo', async () => {
        const { m, track } = media({ peerFails: 'remote' });
        await expect(answerOffer(OFFER, { media: m })).rejects.toMatchObject({ problem: 'webrtc' });
        expect(track.stopped).toBe(true);
        expect((FakePeer.last as FakePeer).closed).toBe(true);
    });
});
