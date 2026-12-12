import { type CallProblem, micProblem } from './calls';

/*
 * El audio de una llamada de WhatsApp en el navegador (0.35.0, docs/diseno/llamadas-whatsapp.md §2 y §3.1). El navegador
 * de quien contesta es el extremo WebRTC: toma la oferta SDP de Meta, pide el micrófono, arma su respuesta y la manda al
 * hub, que hace `pre_accept` y `accept` (con `recording` y `transcription` en `DISABLED`). No se graba nada: el audio solo
 * va del micrófono a Meta y de Meta al parlante.
 *
 * Desde la 0.36.0 también llama (`offerCall`): el navegador arma la oferta y Meta contesta por el webhook.
 *
 * Meta usa ICE-lite y siempre toma el papel controlado: el navegador no necesita STUN ni TURN para que Meta lo encuentre
 * (lo reconoce por las pruebas de conectividad) y no hace falta mandar candidatos después de la respuesta. Por eso se
 * espera a juntar los candidatos propios un momento (`GATHER_MS`) y la respuesta sale completa. Si una red corporativa
 * necesita TURN está por verificar con una app real (**[verificar]**).
 */

/** Lo que se usa del navegador, para poder probarlo sin micrófono ni red. */
export interface CallMedia {
    getUserMedia: (constraints: MediaStreamConstraints) => Promise<MediaStream>;
    createPeer: (config: RTCConfiguration) => RTCPeerConnection;
}

export const browserMedia: CallMedia = {
    getUserMedia: (constraints) => navigator.mediaDevices.getUserMedia(constraints),
    createPeer: (config) => new RTCPeerConnection(config),
};

/** El navegador puede contestar: WebRTC y el micrófono (solo con HTTPS). */
export function webrtcSupported(): boolean {
    if (typeof window === 'undefined' || typeof navigator === 'undefined') return false;
    // En HTTP (sin HTTPS) o en un navegador viejo no existen: los tipos del DOM dicen que siempre están.
    const peer = (window as { RTCPeerConnection?: unknown }).RTCPeerConnection;
    const devices = (navigator as Partial<Pick<Navigator, 'mediaDevices'>>).mediaDevices;
    return typeof peer === 'function' && devices !== undefined;
}

export class CallSetupError extends Error {
    constructor(readonly problem: CallProblem) {
        super(problem);
        this.name = 'CallSetupError';
    }
}

/** Voz clara: con cancelación de eco y de ruido, sin video. */
export const AUDIO_CONSTRAINTS: MediaStreamConstraints = {
    audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
    video: false,
};

/** Cuánto se espera a juntar los candidatos propios antes de mandar la respuesta (con la red local tarda unos ms). */
export const GATHER_MS = 1500;

export type CallAudioState = 'connected' | 'lost' | 'failed';

export interface CallSession {
    /** La respuesta SDP para el hub. */
    readonly sdp: string;
    mute: (muted: boolean) => void;
    /** Suelta el micrófono y cierra la conexión (idempotente). */
    close: () => void;
    onState: (listener: (state: CallAudioState) => void) => void;
}

interface AnswerOptions {
    media?: CallMedia;
    /** El audio del cliente: va a un `<audio>` que suena por el parlante. */
    onRemote?: (stream: MediaStream) => void;
    gatherMs?: number;
}

/** Contesta la oferta de Meta: micrófono, conexión, respuesta. Si algo falla, suelta todo y lanza `CallSetupError`. */
export async function answerOffer(offer: string, options: AnswerOptions = {}): Promise<CallSession> {
    const media = options.media ?? browserMedia;
    if (options.media === undefined && !webrtcSupported()) throw new CallSetupError('unsupported');
    let stream: MediaStream;
    try {
        stream = await media.getUserMedia(AUDIO_CONSTRAINTS);
    } catch (error) {
        throw new CallSetupError(micProblem(error));
    }
    let peer: RTCPeerConnection | null = null;
    try {
        peer = media.createPeer({ bundlePolicy: 'max-bundle', iceServers: [] });
        const pc = peer;
        pc.ontrack = (event) => {
            const remote = event.streams[0] ?? (typeof MediaStream === 'function' ? new MediaStream([event.track]) : null);
            if (remote) options.onRemote?.(remote);
        };
        await pc.setRemoteDescription({ type: 'offer', sdp: offer });
        for (const track of stream.getAudioTracks()) pc.addTrack(track, stream);
        const answer = await pc.createAnswer();
        await pc.setLocalDescription(answer);
        await gathered(pc, options.gatherMs ?? GATHER_MS);
        const sdp = pc.localDescription?.sdp ?? answer.sdp ?? '';
        if (!sdp.startsWith('v=0')) throw new CallSetupError('webrtc');
        return session(pc, stream, sdp);
    } catch (error) {
        stopTracks(stream);
        peer?.close();
        throw error instanceof CallSetupError ? error : new CallSetupError('webrtc');
    }
}

/** La llamada que hace el navegador (0.36.0): la oferta va al hub y la respuesta de Meta llega después. */
export interface OutboundSession extends CallSession {
    /** Pone la respuesta SDP de Meta (idempotente: la segunda vez no hace nada). */
    accept: (answer: string) => Promise<void>;
    readonly accepted: boolean;
}

/**
 * Llama (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): micrófono, conexión y la oferta SDP completa para
 * `POST …/calls`. Meta contesta con su respuesta SDP por el webhook (la bandeja la recibe con `call.connect` o al pedir la
 * llamada) y se pone con `accept`. Igual que al contestar: sin STUN ni TURN, sin grabación.
 */
export async function offerCall(options: AnswerOptions = {}): Promise<OutboundSession> {
    const media = options.media ?? browserMedia;
    if (options.media === undefined && !webrtcSupported()) throw new CallSetupError('unsupported');
    let stream: MediaStream;
    try {
        stream = await media.getUserMedia(AUDIO_CONSTRAINTS);
    } catch (error) {
        throw new CallSetupError(micProblem(error));
    }
    let peer: RTCPeerConnection | null = null;
    try {
        peer = media.createPeer({ bundlePolicy: 'max-bundle', iceServers: [] });
        const pc = peer;
        pc.ontrack = (event) => {
            const remote = event.streams[0] ?? (typeof MediaStream === 'function' ? new MediaStream([event.track]) : null);
            if (remote) options.onRemote?.(remote);
        };
        for (const track of stream.getAudioTracks()) pc.addTrack(track, stream);
        const offer = await pc.createOffer();
        await pc.setLocalDescription(offer);
        await gathered(pc, options.gatherMs ?? GATHER_MS);
        const sdp = pc.localDescription?.sdp ?? offer.sdp ?? '';
        if (!sdp.startsWith('v=0')) throw new CallSetupError('webrtc');
        const base = session(pc, stream, sdp);
        let accepted = false;
        return {
            ...base,
            get accepted() {
                return accepted;
            },
            accept: async (answer: string) => {
                if (accepted) return;
                accepted = true;
                try {
                    await pc.setRemoteDescription({ type: 'answer', sdp: answer });
                } catch {
                    accepted = false;
                    throw new CallSetupError('webrtc');
                }
            },
        };
    } catch (error) {
        stopTracks(stream);
        peer?.close();
        throw error instanceof CallSetupError ? error : new CallSetupError('webrtc');
    }
}

/** Espera a que el navegador termine de juntar sus candidatos, o hasta `ms`. */
export function gathered(pc: RTCPeerConnection, ms: number): Promise<void> {
    if (pc.iceGatheringState === 'complete') return Promise.resolve();
    return new Promise((resolve) => {
        const done = () => {
            window.clearTimeout(timer);
            pc.removeEventListener('icegatheringstatechange', check);
            resolve();
        };
        const check = () => {
            if (pc.iceGatheringState === 'complete') done();
        };
        const timer = window.setTimeout(done, ms);
        pc.addEventListener('icegatheringstatechange', check);
    });
}

function stopTracks(stream: MediaStream): void {
    for (const track of stream.getTracks()) track.stop();
}

function session(pc: RTCPeerConnection, stream: MediaStream, sdp: string): CallSession {
    let closed = false;
    const listeners: ((state: CallAudioState) => void)[] = [];
    pc.addEventListener('connectionstatechange', () => {
        const state = pc.connectionState;
        const mapped: CallAudioState | null = state === 'connected' ? 'connected' : state === 'disconnected' ? 'lost' : state === 'failed' ? 'failed' : null;
        if (mapped !== null && !closed) listeners.forEach((l) => l(mapped));
    });
    return {
        sdp,
        mute: (muted) => {
            for (const track of stream.getAudioTracks()) track.enabled = !muted;
        },
        close: () => {
            if (closed) return;
            closed = true;
            stopTracks(stream);
            pc.close();
        },
        onState: (listener) => listeners.push(listener),
    };
}
