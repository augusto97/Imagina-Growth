import type { ChannelAccount } from '@/features/channels/api';
import type { Connection, WhatsAppComplete, WhatsAppCompleteBody, WhatsAppPhone, WhatsAppStart } from './api';

/*
 * Ventana de Embedded Signup de WhatsApp (v5, con coexistencia encendida por defecto):
 * https://developers.facebook.com/docs/whatsapp/embedded-signup/implementation
 * https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/version-5
 *
 * El SDK de JavaScript de Facebook se carga solo cuando la persona pulsa el botón. FB.login devuelve el código (vive
 * 5 minutos) y la ventana manda, por postMessage desde facebook.com, el evento WA_EMBEDDED_SIGNUP: FINISH (número
 * nuevo en la API), FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING (coexistencia), CANCEL (con el paso) o ERROR.
 *
 * La cuenta de WhatsApp: la v4 la manda en `data.waba_id` y la v5 en `data.messaging_account_ids` (una lista; «reemplaza
 * a waba_id» y trae los mismos IDs). Hasta la 0.69.1 solo se leía `waba_id` y toda conexión con la v5 terminaba en
 * «Meta no terminó la conexión» (0.69.2). Ahora, con el código de FB.login, siempre se termina en el hub: si la ventana
 * no dijo la cuenta (o su mensaje no llegó), el hub la toma de los permisos del token. Con `window_event` y
 * `window_keys` (los nombres de los campos, nunca sus valores) queda en la auditoría lo que mandó la ventana.
 */

interface FbLoginResponse {
    authResponse?: { code?: string } | null;
}
export interface FbSdk {
    init: (o: Record<string, unknown>) => void;
    login: (cb: (r: FbLoginResponse) => void, o: Record<string, unknown>) => void;
}
type FbWindow = Window & { FB?: FbSdk; fbAsyncInit?: () => void };

export interface SignupMessage {
    event: string;
    data: Record<string, unknown>;
}

export type SignupOutcome =
    | { kind: 'connected'; account: ChannelAccount }
    | { kind: 'choose'; connection: Connection; phones: WhatsAppPhone[] }
    | { kind: 'cancelled' }
    | { kind: 'error'; message: string | null; sessionId: string | null };

export const FINISH_EVENTS = ['FINISH', 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING'];

let sdk: Promise<FbSdk> | null = null;

export function loadFacebookSdk(appId: string, version: string): Promise<FbSdk> {
    const w = window as FbWindow;
    if (w.FB) {
        w.FB.init({ appId, autoLogAppEvents: true, xfbml: false, version });
        return Promise.resolve(w.FB);
    }
    sdk ??= new Promise<FbSdk>((resolve, reject) => {
        w.fbAsyncInit = () => {
            w.FB?.init({ appId, autoLogAppEvents: true, xfbml: false, version });
            if (w.FB) resolve(w.FB);
        };
        const s = document.createElement('script');
        s.src = 'https://connect.facebook.net/es_LA/sdk.js';
        s.async = true;
        s.defer = true;
        s.crossOrigin = 'anonymous';
        s.onerror = () => {
            sdk = null;
            reject(new Error('fb-sdk'));
        };
        document.body.appendChild(s);
    });
    return sdk;
}

/** Lee un mensaje de la ventana de Meta; null si no viene de facebook.com o no es de Embedded Signup. */
export function parseSignupMessage(event: Pick<MessageEvent, 'origin' | 'data'>): SignupMessage | null {
    let host: string;
    try {
        host = new URL(event.origin).hostname;
    } catch {
        return null;
    }
    if (host !== 'facebook.com' && !host.endsWith('.facebook.com')) return null;
    let payload: unknown = event.data;
    if (typeof payload === 'string') {
        try {
            payload = JSON.parse(payload);
        } catch {
            return null;
        }
    }
    if (typeof payload !== 'object' || payload === null) return null;
    const p = payload as { type?: unknown; event?: unknown; data?: unknown };
    if (p.type !== 'WA_EMBEDDED_SIGNUP' || typeof p.event !== 'string') return null;
    return { event: p.event, data: typeof p.data === 'object' && p.data !== null ? (p.data as Record<string, unknown>) : {} };
}

const str = (v: unknown): string | undefined => (typeof v === 'string' && v !== '' ? v : typeof v === 'number' ? String(v) : undefined);

const META_ID = /^\d{5,30}$/;
const MAX_WABAS = 10;
const MAX_KEYS = 20;

/**
 * Las cuentas de WhatsApp que dice el mensaje de la ventana, sin repetir: `waba_id` (v4), `messaging_account_ids`
 * (v5) y `waba_ids` (varias cuentas en la v4). Solo IDs numéricos de Meta.
 */
export function wabaIdsOf(data: Record<string, unknown>): string[] {
    const list = (v: unknown): unknown[] => (Array.isArray(v) ? v : []);
    const ids = [data.waba_id, ...list(data.messaging_account_ids), ...list(data.waba_ids)]
        .map(str)
        .filter((id): id is string => id !== undefined && META_ID.test(id));
    return [...new Set(ids)].slice(0, MAX_WABAS);
}

/** Lo que se manda al hub para terminar: el código y lo que la ventana haya dicho (cuenta, número, negocio). */
export function completeBody(state: string, code: string, message: SignupMessage | null): WhatsAppCompleteBody {
    const data = message?.data ?? {};
    const wabas = wabaIdsOf(data);
    const id = (v: unknown) => {
        const s = str(v);
        return s !== undefined && META_ID.test(s) ? s : undefined;
    };
    const event = message !== null && FINISH_EVENTS.includes(message.event) ? message.event : null;
    return {
        state,
        code,
        event,
        waba_id: wabas[0],
        waba_ids: wabas.length > 1 ? wabas : undefined,
        phone_number_id: id(data.phone_number_id),
        business_id: id(data.business_id),
        is_on_biz_app: data.is_on_biz_app === true ? true : undefined,
        window_event: message !== null ? message.event.slice(0, 60) : null,
        window_keys: Object.keys(data)
            .filter((k) => /^[A-Za-z0-9_]{1,40}$/.test(k))
            .slice(0, MAX_KEYS),
    };
}

export interface SignupCalls {
    start: () => Promise<WhatsAppStart>;
    complete: (body: WhatsAppCompleteBody) => Promise<WhatsAppComplete>;
    abandon: (body: { state: string; event: 'CANCEL' | 'ERROR'; current_step?: string; error_code?: string; session_id?: string }) => Promise<unknown>;
    loadSdk?: (appId: string, version: string) => Promise<FbSdk>;
    /** Cuánto esperar el mensaje de la ventana después de que FB.login respondió (ms). */
    waitMs?: number;
}

/**
 * Abre la ventana de Meta y termina la conexión. Los errores del hub (sin configurar, state vencido, permisos) se
 * lanzan como ApiError para que la pantalla muestre su mensaje.
 */
export async function runEmbeddedSignup(calls: SignupCalls): Promise<SignupOutcome> {
    const start = await calls.start();
    const fb = await (calls.loadSdk ?? loadFacebookSdk)(start.app_id, start.graph_version);

    return new Promise<SignupOutcome>((resolve, reject) => {
        let message: SignupMessage | null = null;
        let login: { code: string | null } | null = null;
        let settled = false;
        let timer: number | undefined;

        const done = (p: Promise<SignupOutcome>) => {
            if (settled) return;
            settled = true;
            window.removeEventListener('message', listener);
            window.clearTimeout(timer);
            p.then(resolve, reject);
        };

        const decide = (final: boolean) => {
            if (login === null) return;
            const event = message?.event;
            if (event === 'ERROR') {
                const errorCode = str(message?.data.error_code);
                const sessionId = str(message?.data.session_id) ?? null;
                void calls.abandon({ state: start.state, event: 'ERROR', error_code: errorCode, session_id: sessionId ?? undefined }).catch(() => undefined);
                done(Promise.resolve({ kind: 'error', message: str(message?.data.error_message) ?? null, sessionId }));
                return;
            }
            const code = login.code;
            if (code !== null) {
                // Con el código, Meta ya compartió la cuenta: se termina en el hub en cuanto la ventana dice que terminó
                // o, si su mensaje no llega (o llega sin la cuenta), al vencer la espera; el hub saca la cuenta del token.
                if ((event !== undefined && FINISH_EVENTS.includes(event)) || final) {
                    done(
                        calls
                            .complete(completeBody(start.state, code, message))
                            .then((r) => (r.data !== null ? { kind: 'connected', account: r.data } : { kind: 'choose', connection: r.connection, phones: r.phones })),
                    );
                }
                return;
            }
            if (event === 'CANCEL' || final) {
                void calls.abandon({ state: start.state, event: 'CANCEL', current_step: str(message?.data.current_step) }).catch(() => undefined);
                done(Promise.resolve({ kind: 'cancelled' }));
            }
        };

        const listener = (event: MessageEvent) => {
            const parsed = parseSignupMessage(event);
            if (parsed === null) return;
            message = parsed;
            decide(false);
        };
        window.addEventListener('message', listener);

        fb.login(
            (response) => {
                login = { code: response.authResponse?.code ?? null };
                decide(false);
                // El mensaje de la ventana suele llegar antes que la respuesta de FB.login; si no, se espera un poco.
                timer = window.setTimeout(() => decide(true), calls.waitMs ?? 2500);
            },
            { config_id: start.config_id, response_type: 'code', override_default_response_type: true, extras: { version: start.version } },
        );
    });
}
