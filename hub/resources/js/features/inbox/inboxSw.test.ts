import { beforeEach, describe, expect, it, vi } from 'vitest';
import source from '../../../../public/inbox-sw.js?raw';

/*
 * El service worker de los avisos (`public/inbox-sw.js`, 0.77.0), tal como lo recibe el navegador, con objetos simulados:
 * qué muestra, cuándo suena y qué abre.
 */
type Listener = (event: Record<string, unknown>) => void;
interface FakeClient {
    url: string;
    focused?: boolean;
    visibilityState?: string;
    focus: ReturnType<typeof vi.fn>;
    navigate: ReturnType<typeof vi.fn>;
    postMessage: ReturnType<typeof vi.fn>;
}

const ORIGIN = 'https://growth.test';
const CHAT = '/w/ws_1/bandeja/cnv_1';
let listeners: Record<string, Listener>;
let shown: { title: string; options: Record<string, unknown> }[];
let old: { tag: string; close: ReturnType<typeof vi.fn> }[];
let windows: FakeClient[];
let sw: { registration: Record<string, ReturnType<typeof vi.fn>>; clients: Record<string, ReturnType<typeof vi.fn>>; skipWaiting: ReturnType<typeof vi.fn> };

/** @param renotify Chrome y Android lo tienen; Safari (iPhone) y Firefox no */
function boot(renotify = true): void {
    listeners = {};
    shown = [];
    old = [];
    windows = [];
    sw = {
        registration: {
            showNotification: vi.fn((title: string, options: Record<string, unknown>) => {
                shown.push({ title, options });
                return Promise.resolve();
            }),
            getNotifications: vi.fn(({ tag }: { tag: string }) => Promise.resolve(old.filter((n) => n.tag === tag))),
        },
        clients: { matchAll: vi.fn(() => Promise.resolve(windows)), openWindow: vi.fn(() => Promise.resolve(null)), claim: vi.fn(() => Promise.resolve()) },
        skipWaiting: vi.fn(() => Promise.resolve()),
    };
    const notification = { prototype: renotify ? { renotify: false } : {} };
    const self = { ...sw, location: { origin: ORIGIN }, addEventListener: (type: string, fn: Listener) => (listeners[type] = fn) };
    // eslint-disable-next-line @typescript-eslint/no-implied-eval, @typescript-eslint/no-unsafe-call -- el archivo se ejecuta igual que en el navegador
    new Function('self', 'Notification', source)(self, notification);
}

async function fire(type: string, event: Record<string, unknown>): Promise<void> {
    const waits: Promise<unknown>[] = [];
    listeners[type]?.({ ...event, waitUntil: (p: Promise<unknown>) => waits.push(p) });
    await Promise.all(waits);
}

const push = (data: unknown) => fire('push', { data: { json: () => data } });
const tap = (url: unknown, action = '') => fire('notificationclick', { action, notification: { close: vi.fn(), data: { url } } });

function client(path: string, answers: boolean, extra: Partial<FakeClient> = {}): FakeClient {
    const c: FakeClient = {
        url: ORIGIN + path,
        focus: vi.fn(() => Promise.resolve(null)),
        navigate: vi.fn(() => Promise.resolve(null)),
        postMessage: vi.fn((_: unknown, ports: MessagePort[] = []) => {
            if (answers) ports[0]?.postMessage('ok');
        }),
        ...extra,
    };
    return c;
}

beforeEach(() => boot());

describe('service worker de los avisos', () => {
    it('muestra quién escribió y qué, con la etiqueta del chat y sus botones', async () => {
        await push({ title: 'Ana Gómez', body: '3 mensajes · ¿Tienen la pintura azul?', url: CHAT, tag: 'chat-cnv_1', ring: true, actions: [{ action: 'take', title: 'Tomar' }, { action: 'otra', title: 'X' }] });
        expect(shown).toHaveLength(1);
        expect(shown[0]?.title).toBe('Ana Gómez');
        expect(shown[0]?.options).toMatchObject({ body: '3 mensajes · ¿Tienen la pintura azul?', tag: 'chat-cnv_1', renotify: true, data: { url: CHAT }, actions: [{ action: 'take', title: 'Tomar' }] });
        expect(shown[0]?.options.silent).toBeUndefined();
    });

    it('dentro de los 2 minutos se actualiza sin sonar', async () => {
        await push({ title: 'Ana', body: '2 mensajes · ¿Hola?', url: CHAT, tag: 'chat-cnv_1', ring: false });
        expect(shown[0]?.options.silent).toBe(true);
        expect(shown[0]?.options.renotify).toBeUndefined();
    });

    it('en iPhone cierra antes el aviso anterior de ese chat (Safari no lo reemplaza) y deja los de otros', async () => {
        boot(false);
        old = [{ tag: 'chat-cnv_1', close: vi.fn() }, { tag: 'chat-cnv_2', close: vi.fn() }];
        await push({ title: 'Ana', body: 'Hola', url: CHAT, tag: 'chat-cnv_1' });
        expect(old[0]?.close).toHaveBeenCalledTimes(1);
        expect(old[1]?.close).not.toHaveBeenCalled();
        expect(shown).toHaveLength(1);
        expect(shown[0]?.options.renotify).toBeUndefined();
    });

    it('siempre muestra un aviso útil: sin datos, con datos rotos o si algo falla', async () => {
        await fire('push', { data: null });
        await fire('push', { data: { json: () => { throw new Error('roto'); } } });
        await push('texto');
        expect(shown).toHaveLength(3);
        for (const n of shown) {
            expect(n.title).toBe('Tienes mensajes sin leer en Conversaciones');
            expect(n.options.data).toEqual({ url: '/bandeja' });
        }
        sw.registration.showNotification?.mockRejectedValueOnce(new TypeError('opción no admitida'));
        await push({ title: 'Ana', body: 'Hola', url: CHAT });
        expect(shown[3]).toMatchObject({ title: 'Ana', options: { body: 'Hola', data: { url: CHAT } } });
        boot(false);
        sw.registration.getNotifications?.mockRejectedValueOnce(new Error('no'));
        await push({ title: 'Ana', url: CHAT });
        expect(shown).toHaveLength(1);
    });

    it('abre solo rutas de la app: acepta el enlace completo de este dominio y no el de otro sitio', async () => {
        await push({ title: 'Cita', url: `${ORIGIN}/w/ws_1/agenda?cita=ap_1` });
        await push({ title: 'Otro', url: 'https://malo.test/w/ws_1' });
        await push({ title: 'Otro', url: '//malo.test/x' });
        expect(shown.map((n) => (n.options.data as { url: string }).url)).toEqual(['/w/ws_1/agenda?cita=ap_1', '/bandeja', '/bandeja']);
    });

    it('al tocarlo con la app abierta en otra pantalla (u otro negocio) va al chat sin recargar', async () => {
        const app = client('/w/ws_2/productos', true, { visibilityState: 'visible' });
        windows = [client('/p/reserva', true, { focused: true }), app];
        await tap(CHAT);
        expect(app.focus).toHaveBeenCalled();
        expect(app.postMessage.mock.calls[0]?.[0]).toEqual({ type: 'igr:open', url: CHAT });
        expect(app.navigate).not.toHaveBeenCalled();
        expect(windows[0]?.postMessage).not.toHaveBeenCalled(); // una página pública no se toca
        expect(sw.clients.openWindow).not.toHaveBeenCalled();
    });

    it('si la app no contesta la recarga con esa ruta, y si no la controla abre una ventana', async () => {
        vi.useFakeTimers();
        const asleep = client('/w/ws_1', false);
        windows = [asleep];
        const first = tap(CHAT);
        await vi.advanceTimersByTimeAsync(1300);
        await first;
        expect(asleep.navigate).toHaveBeenCalledWith(CHAT);
        expect(sw.clients.openWindow).not.toHaveBeenCalled();

        asleep.navigate.mockRejectedValueOnce(new TypeError('sin control'));
        const second = tap(CHAT);
        await vi.advanceTimersByTimeAsync(1300);
        await second;
        expect(sw.clients.openWindow).toHaveBeenCalledWith(CHAT);
        vi.useRealTimers();
    });

    it('con la app cerrada la abre en el chat, con la acción del botón', async () => {
        await tap(CHAT, 'reply');
        expect(sw.clients.openWindow).toHaveBeenCalledWith(`${CHAT}?accion=responder`);
        await tap('/w/ws_1/agenda?cita=ap_1', 'review');
        expect(sw.clients.openWindow).toHaveBeenLastCalledWith('/w/ws_1/agenda?cita=ap_1&accion=revisar');
        // Lo que pregunta la IA y la novedad de un pedido con las 24 horas cerradas (0.87.0).
        await tap(`${CHAT}?accion=contestar`, 'answer');
        expect(sw.clients.openWindow).toHaveBeenLastCalledWith(`${CHAT}?accion=contestar`);
        await tap(CHAT, 'template');
        expect(sw.clients.openWindow).toHaveBeenLastCalledWith(`${CHAT}?accion=plantilla`);
    });

    it('«¿Ya volviste?» trae sus dos botones y abre la app con lo que se tocó (0.88.0)', async () => {
        await push({ title: '¿Ya volviste?', body: 'Estás en «Almuerzo».', url: '/w/ws_1/bandeja', tag: 'igr-estado', actions: [{ action: 'back', title: 'Sí, disponible' }, { action: 'more', title: '15 minutos más' }] });
        expect(shown[0]?.options.actions).toEqual([{ action: 'back', title: 'Sí, disponible' }, { action: 'more', title: '15 minutos más' }]);
        await tap('/w/ws_1/bandeja', 'back');
        expect(sw.clients.openWindow).toHaveBeenLastCalledWith('/w/ws_1/bandeja?accion=volver');
        await tap('/w/ws_1/bandeja', 'more');
        expect(sw.clients.openWindow).toHaveBeenLastCalledWith('/w/ws_1/bandeja?accion=mas');
    });

    it('si el navegador cambia la suscripción, avisa a la app abierta; con la app cerrada, pide abrirla (0.84.0)', async () => {
        const app = client('/w/ws_2/productos', true);
        windows = [client('/p/reserva', true), app];
        await fire('pushsubscriptionchange', {});
        expect(app.postMessage).toHaveBeenCalledWith({ type: 'igr:push-changed' });
        expect(windows[0]?.postMessage).not.toHaveBeenCalled();
        expect(shown).toHaveLength(0);

        windows = [];
        await fire('pushsubscriptionchange', {});
        expect(shown).toHaveLength(1);
        expect(shown[0]?.title).toBe('Abre la app para seguir recibiendo avisos');
        expect(shown[0]?.options.data).toEqual({ url: '/bandeja' });
        sw.registration.showNotification?.mockRejectedValueOnce(new TypeError('sin permiso'));
        await fire('pushsubscriptionchange', {});
    });

    it('la versión nueva se instala y toma el control sola', async () => {
        await fire('install', {});
        await fire('activate', {});
        expect(sw.skipWaiting).toHaveBeenCalled();
        expect(sw.clients.claim).toHaveBeenCalled();
        expect(Object.keys(listeners).sort()).toEqual(['activate', 'install', 'notificationclick', 'push', 'pushsubscriptionchange']);
    });
});
