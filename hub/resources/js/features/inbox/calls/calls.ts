import { isApiError } from '@/lib/api';

/*
 * Llamadas de WhatsApp en la bandeja (0.35.0, docs/diseno/llamadas-whatsapp.md §3.1): los tipos de la API y la lógica
 * pura de la tarjeta que suena y de la llamada en curso (sin React ni el navegador, con pruebas en `calls.test.ts`).
 * Desde la 0.36.0 (§3.2) también la que hace una persona desde el chat, con el permiso del cliente.
 * Contesta y llama una persona; no hay grabación, ni transcripción, ni IA por voz.
 */

export type CallStatus = 'ringing' | 'answered' | 'completed' | 'missed' | 'rejected' | 'failed';

/** Una llamada como la da `GET inbox/calls` y `GET inbox/calls/{id}` (`InboxCallController::present`). */
export interface InboxCall {
    id: string;
    status: CallStatus;
    direction: 'in' | 'out';
    conversation_id: string | null;
    contact: { id: string | null; name: string };
    channel: { id: string; name: string } | null;
    last_message: { text: string; at: string } | null;
    started_at: string;
    answered_at: string | null;
    ended_at: string | null;
    duration_seconds: number | null;
    answered_by: { id: string; name: string } | null;
    /** Quien la hizo (0.36.0, solo las del negocio). */
    placed_by?: { id: string; name: string } | null;
    /** `service` (devolverle la llamada a quien llamó hace poco) o `sales` (0.36.0, solo las del negocio). */
    purpose?: 'service' | 'sales' | null;
    /** La contesté yo (o la hice yo, si es del negocio). */
    mine: boolean;
    /** Suena y la puedo contestar (permiso «Contestar llamadas» y veo ese chat). */
    can_answer: boolean;
    end_reason: string | null;
    /** La oferta SDP de Meta: solo en `GET inbox/calls/{id}`, mientras suena y si la puedo contestar. */
    offer: string | null;
    /** La respuesta SDP de Meta a la llamada que hago yo (0.36.0): solo en `GET inbox/calls/{id}`. */
    answer?: string | null;
    /** El costo real que mandó Meta (0.36.0, las del negocio). */
    cost?: { amount: number; currency: string } | null;
    ring_timeout_seconds: number;
}

/** La señal por el canal privado de cada persona (`CallSignal` del hub): solo IDs. */
export interface CallSignalPayload {
    call?: string;
    conversation?: string | null;
    status?: string | null;
}

export const CALL_EVENTS = ['call.ringing', 'call.stopped', 'call.ended', 'call.connect', 'call.accepted'] as const;

/** El canal privado de las llamadas de una persona en un espacio de trabajo (`routes/channels.php`). */
export function callsChannel(workspaceId: string, userId: string): string {
    return `workspace.${workspaceId}.calls.${userId}`;
}

/** Lo que puede salir mal al contestar, rechazar o colgar, con su texto en `inbox.calls.problem.*`. */
export type CallProblem =
    | 'mic_denied'
    | 'no_mic'
    | 'mic_busy'
    | 'unsupported'
    | 'webrtc'
    | 'taken'
    | 'ended'
    | 'not_yours'
    | 'meta'
    | 'network'
    /** Al llamar (0.36.0): el hub no dejó (sin permiso, fuera de horario, tope de Meta…); su mensaje va en palabras. */
    | 'refused'
    /** Al llamar: el cliente no contestó o rechazó. */
    | 'no_answer';

export const MIC_PROBLEMS: readonly CallProblem[] = ['mic_denied', 'no_mic', 'mic_busy'];

/** El error del micrófono (`getUserMedia`) en palabras. */
export function micProblem(error: unknown): CallProblem {
    const name = typeof error === 'object' && error !== null && 'name' in error ? String(error.name) : '';
    if (name === 'NotAllowedError' || name === 'SecurityError' || name === 'PermissionDeniedError') return 'mic_denied';
    if (name === 'NotFoundError' || name === 'OverconstrainedError' || name === 'DevicesNotFoundError') return 'no_mic';
    if (name === 'NotReadableError' || name === 'AbortError' || name === 'TrackStartError') return 'mic_busy';
    return 'webrtc';
}

/** El motivo de un 409/422 de `answer|reject|hangup` (`CallUnavailable` del hub) o una falla de red. */
export function apiProblem(error: unknown): { problem: CallProblem; message: string | null } {
    if (!isApiError(error)) return { problem: 'network', message: null };
    const reason = typeof error.body === 'object' && error.body !== null ? (error.body as { reason?: unknown }).reason : undefined;
    if (reason === 'taken' || reason === 'ended' || reason === 'not_yours') return { problem: reason, message: null };
    // Meta no aceptó: su mensaje ya viene en palabras del hub.
    if (reason === 'meta') return { problem: 'meta', message: error.message || null };
    // Al llamar (0.36.0): sin permiso, fuera de horario, el tope de Meta…; el hub ya lo dice en palabras.
    if (error.status === 409 && typeof reason === 'string' && error.message) return { problem: 'refused', message: error.message };
    if (error.status === 404) return { problem: 'ended', message: null };
    return { problem: 'network', message: null };
}

/** Las llamadas que me suenan y puedo contestar, la más antigua primero. */
export function incoming(calls: readonly InboxCall[], exceptId: string | null = null): InboxCall[] {
    return calls
        .filter((c) => c.status === 'ringing' && c.can_answer && c.id !== exceptId)
        .slice()
        .sort((a, b) => Date.parse(a.started_at) - Date.parse(b.started_at));
}

/**
 * La llamada que contesté (o que hice y sigue timbrando, 0.36.0) y sigue abierta: al recargar la página el audio se
 * pierde y hay que colgarla.
 */
export function mineLive(calls: readonly InboxCall[]): InboxCall | null {
    return calls.find((c) => c.mine && (c.status === 'answered' || (c.direction === 'out' && c.status === 'ringing'))) ?? null;
}

/** Segundos enteros entre una hora (ISO o milisegundos) y ahora; nunca negativos. */
export function secondsSince(from: string | number, nowMs: number): number {
    const start = typeof from === 'number' ? from : Date.parse(from);
    if (!Number.isFinite(start)) return 0;
    return Math.max(0, Math.floor((nowMs - start) / 1000));
}

/** Cuántos segundos le quedan a una llamada que suena antes de que el hub la rechace por tiempo. */
export function ringLeft(call: Pick<InboxCall, 'started_at' | 'ring_timeout_seconds'>, nowMs: number): number {
    return Math.max(0, call.ring_timeout_seconds - secondsSince(call.started_at, nowMs));
}

/** «0:05», «12:34», «1:02:03». */
export function formatElapsed(seconds: number): string {
    const s = Math.max(0, Math.floor(seconds));
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    const ss = String(s % 60).padStart(2, '0');
    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${ss}` : `${m}:${ss}`;
}

/** ¿Salir a esta ruta deja la bandeja? (`bandeja` y `bandeja/{chat}` no; el estudio del agente, `bandeja/agente`, sí). */
export function leavesInbox(workspaceId: string, pathname: string): boolean {
    const base = `/w/${workspaceId}/bandeja`;
    if (pathname === base || pathname === `${base}/`) return false;
    if (!pathname.startsWith(`${base}/`)) return true;
    const rest = pathname.slice(base.length + 1).split('/')[0] ?? '';
    return rest === '' || rest === 'agente';
}

/* La llamada que atiende esta pestaña. */

/** `dialing` (0.36.0): la llamada que hice ya salió y le timbra al cliente. */
export type CallPhase = 'connecting' | 'dialing' | 'live' | 'ending' | 'ended' | 'failed';

export interface ActiveCall {
    id: string;
    conversationId: string | null;
    name: string;
    phase: CallPhase;
    /** Desde cuándo se habla (milisegundos), para el tiempo que lleva. */
    since: number | null;
    muted: boolean;
    /** Se cortó el audio (la conexión WebRTC se perdió o falló). */
    audioLost: boolean;
    /** La llamada sigue abierta, pero el audio se perdió al recargar la página: solo queda colgar. */
    orphan: boolean;
    problem: CallProblem | null;
    message: string | null;
    /** Cuánto duró, al terminar. */
    seconds: number | null;
    /** La hice yo desde el chat (0.36.0). */
    outbound: boolean;
}

/** Lo que hace falta para llamar desde un chat (0.36.0). */
export interface DialTarget {
    conversationId: string;
    name: string;
}

export type CallAction =
    | { type: 'answer'; call: InboxCall }
    | { type: 'connected'; at: number }
    | { type: 'fail'; problem: CallProblem; message?: string | null }
    | { type: 'mute'; muted: boolean }
    | { type: 'audio'; state: 'connected' | 'lost' | 'failed' }
    | { type: 'hangup' }
    | { type: 'ended'; at: number; seconds?: number | null }
    | { type: 'resume'; call: InboxCall }
    | { type: 'clear' }
    /* 0.36.0: llamar desde el chat (micrófono y oferta → el hub la manda a Meta → le timbra → contesta). */
    | { type: 'dial'; target: DialTarget }
    | { type: 'placed'; id: string }
    | { type: 'accepted'; at: number };

function fresh(call: InboxCall, phase: CallPhase): ActiveCall {
    return {
        id: call.id,
        conversationId: call.conversation_id,
        name: call.contact.name,
        phase,
        since: null,
        muted: false,
        audioLost: false,
        orphan: false,
        problem: null,
        message: null,
        seconds: null,
        outbound: call.direction === 'out',
    };
}

/** La máquina de estados de la llamada en curso: suena → conectando → en la llamada → colgando → terminada (o falló). */
export function callReducer(state: ActiveCall | null, action: CallAction): ActiveCall | null {
    switch (action.type) {
        case 'answer':
            // Contestar otra mientras hablo no se puede: primero se cuelga.
            if (state !== null && (state.phase === 'live' || state.phase === 'connecting' || state.phase === 'dialing' || state.phase === 'ending')) return state;
            return fresh(action.call, 'connecting');
        case 'connected':
            return state && state.phase === 'connecting' ? { ...state, phase: 'live', since: action.at } : state;
        case 'fail':
            return state && state.phase !== 'ended' ? { ...state, phase: 'failed', problem: action.problem, message: action.message ?? null } : state;
        case 'mute':
            return state && state.phase === 'live' ? { ...state, muted: action.muted } : state;
        case 'audio':
            return state && state.phase === 'live' ? { ...state, audioLost: action.state !== 'connected' } : state;
        case 'hangup':
            return state && (state.phase === 'live' || state.phase === 'connecting' || state.phase === 'dialing') ? { ...state, phase: 'ending' } : state;
        case 'ended': {
            if (state === null || state.phase === 'ended') return state;
            const seconds = action.seconds ?? (state.since !== null ? secondsSince(state.since, action.at) : null);
            return { ...state, phase: 'ended', seconds, muted: false, audioLost: false };
        }
        case 'resume':
            if (state !== null && state.phase !== 'ended' && state.phase !== 'failed') return state;
            return { ...fresh(action.call, 'live'), orphan: true, since: action.call.answered_at ? Date.parse(action.call.answered_at) : null };
        case 'clear':
            return null;
        case 'dial':
            // Igual que al contestar: no se llama mientras se está en otra llamada.
            if (state !== null && (state.phase === 'live' || state.phase === 'connecting' || state.phase === 'dialing' || state.phase === 'ending')) return state;
            return {
                id: '',
                conversationId: action.target.conversationId,
                name: action.target.name,
                phase: 'connecting',
                since: null,
                muted: false,
                audioLost: false,
                orphan: false,
                problem: null,
                message: null,
                seconds: null,
                outbound: true,
            };
        case 'placed':
            return state && state.outbound && state.phase === 'connecting' ? { ...state, id: action.id, phase: 'dialing' } : state;
        case 'accepted':
            return state && state.outbound && (state.phase === 'dialing' || state.phase === 'connecting') ? { ...state, phase: 'live', since: action.at } : state;
    }
}

/** ¿Hay una llamada que no se debe cortar al salir de la bandeja o cerrar la pestaña? */
export function inCall(state: ActiveCall | null): boolean {
    return state !== null && !state.orphan && (state.phase === 'connecting' || state.phase === 'dialing' || state.phase === 'live' || state.phase === 'ending');
}

/* El micrófono: la primera vez la tarjeta explica por qué el navegador lo va a pedir. */

const MIC_KEY = 'igr:calls:mic';

export function needsMicNote(storage: Pick<Storage, 'getItem'> | null = typeof localStorage === 'undefined' ? null : localStorage): boolean {
    try {
        return storage?.getItem(MIC_KEY) !== '1';
    } catch {
        return true;
    }
}

export function rememberMic(storage: Pick<Storage, 'setItem'> | null = typeof localStorage === 'undefined' ? null : localStorage): void {
    try {
        storage?.setItem(MIC_KEY, '1');
    } catch {
        // Sin almacenamiento, la nota sale cada vez: no pasa nada.
    }
}
