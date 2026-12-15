/*
 * Service worker de los avisos del navegador (igr-push-sw.js, 0.57.0, plugin 0.1.20, api-connector.md §7.2). Lo
 * sirve el plugin en `/?igr_sw=1` con una línea antes, `self.IGR={h:"<base de ingesta>",k:"<clave pública>"};`, y lo
 * registra `igr-push.js` con el scope `/igr-push/`: no controla ninguna página de la tienda (no escucha `fetch`), no
 * choca con otro service worker del sitio (PWA, OneSignal) y no toca la caché. Corre sin `window` ni DOM: solo
 * `self`, `fetch` y `atob`.
 *
 * - `push`: **siempre** muestra el aviso (Chrome castiga al sitio que recibe un push sin mostrar nada).
 * - `notificationclick`: «No más avisos» (`off`) avisa la baja al hub; si no, abre el enlace rastreado.
 * - `pushsubscriptionchange`: el navegador renovó la suscripción; se vuelve a suscribir con la misma llave del
 *   servidor y se manda al hub con `old_endpoint` para que reemplace la anterior.
 */
import { bytes } from './lib/push';

/** Lo que manda el hub en cada aviso (`Messaging\Push\PushPayload`): título, texto, URL, ícono, imagen, tema y baja. */
export interface PushMsg {
    t?: string;
    b?: string;
    u?: string;
    i?: string | null;
    m?: string | null;
    g?: string;
    o?: string;
}

interface Sub {
    endpoint: string;
    options?: { applicationServerKey?: ArrayBuffer | null };
    toJSON(): { endpoint?: string; keys?: Record<string, string> };
}

interface Ev {
    data?: { json(): unknown } | null;
    action?: string;
    notification?: { data?: { u?: string; o?: string } | null; close(): void };
    oldSubscription?: Sub | null;
    newSubscription?: Sub | null;
    waitUntil(p: Promise<unknown>): void;
}

interface SW {
    IGR?: { h?: string; k?: string };
    location: { hostname: string };
    registration: {
        showNotification(title: string, options: Record<string, unknown>): Promise<void>;
        pushManager: { subscribe(o: { userVisibleOnly: boolean; applicationServerKey: BufferSource }): Promise<Sub> };
    };
    clients: { openWindow(url: string): Promise<unknown> };
    skipWaiting(): Promise<void>;
    addEventListener(type: string, fn: (e: Ev) => void): void;
}

const S = self as unknown as SW;

/** Solo URLs https (el aviso se ve en la pantalla bloqueada: nada de `javascript:` ni http). */
export function https(u: unknown): string | undefined {
    return typeof u === 'string' && /^https:\/\/[^\s]+$/.test(u) ? u : undefined;
}

/** Título y opciones del aviso; sin datos legibles, el nombre del sitio (el aviso sale igual). */
export function notice(d: PushMsg, host: string): [string, Record<string, unknown>] {
    const o = https(d.o);
    return [
        String(d.t || host).slice(0, 120),
        {
            body: String(d.b || '').slice(0, 300),
            icon: https(d.i),
            image: https(d.m),
            tag: d.g ? String(d.g).slice(0, 64) : undefined,
            data: { u: https(d.u), o },
            actions: o ? [{ action: 'off', title: 'No más avisos' }] : [],
        },
    ];
}

/** La suscripción nueva al hub, con la anterior para reemplazarla. */
function renew(e: Ev): Promise<unknown> {
    const c = S.IGR || {};
    if (!c.h || !c.k) return Promise.resolve();
    const base = c.h + '/p/' + c.k + '/';
    const old = e.oldSubscription;
    const own = old && old.options && old.options.applicationServerKey;
    // La nueva ya hecha (Firefox la trae); si no, se suscribe con la llave de la anterior o, sin ella, la de widgets.json.
    const next: Promise<Sub | null> = e.newSubscription
        ? Promise.resolve(e.newSubscription)
        : (own
              ? Promise.resolve<BufferSource>(own)
              : fetch(base + 'widgets.json', { credentials: 'omit' })
                    .then((r) => r.json())
                    .then((j: { push?: { key?: string } }) => (j && j.push && j.push.key ? bytes(j.push.key) : null))
          ).then((k) => (k ? S.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: k }) : null));
    return next
        .then((s) => {
            if (!s) return;
            const j = s.toJSON();
            // `prompt`: el service worker no sabe dónde se suscribió; con `old_endpoint` el hub conserva lo de la anterior.
            return fetch(base + 'push/subscribe', {
                method: 'POST',
                credentials: 'omit',
                headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
                body: JSON.stringify({ endpoint: j.endpoint, keys: j.keys, source: 'prompt', old_endpoint: old ? old.endpoint : undefined }),
            });
        })
        .catch(() => undefined);
}

S.addEventListener('install', () => {
    void S.skipWaiting();
});

S.addEventListener('push', (e) => {
    let d: PushMsg = {};
    try {
        d = (e.data ? e.data.json() : {}) as PushMsg;
    } catch {
        /* sin JSON: el aviso sale con el nombre del sitio */
    }
    const [title, options] = notice(d && typeof d === 'object' ? d : {}, S.location.hostname);
    e.waitUntil(S.registration.showNotification(title, options));
});

S.addEventListener('notificationclick', (e) => {
    const n = e.notification;
    const d = (n && n.data) || {};
    if (n) n.close();
    e.waitUntil(
        (e.action === 'off'
            ? d.o
                ? fetch(d.o, { method: 'POST', keepalive: true, credentials: 'omit' })
                : Promise.resolve()
            : d.u
              ? S.clients.openWindow(d.u)
              : Promise.resolve()
        ).catch(() => undefined),
    );
});

S.addEventListener('pushsubscriptionchange', (e) => {
    e.waitUntil(renew(e));
});
