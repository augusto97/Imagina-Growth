/* Service worker de los avisos del navegador (igr-push-sw.js, 0.57.0, plugin 0.1.20). */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { hubFetch, tick } from './whelpers';

const S = self as unknown as Record<string, unknown>;
type Handler = (e: Record<string, unknown>) => void;
const RAW = Uint8Array.from({ length: 65 }, (_, i) => (i * 3 + 1) % 256);
const KEY = Buffer.from(RAW).toString('base64url');
const MSG = {
    t: 'Tu carrito te espera',
    b: 'Ana, el rodillo profesional sigue en tu carrito.',
    u: 'https://in.hub.test/c/AbC123',
    i: 'https://tienda.co/logo.png',
    m: 'https://tienda.co/91.jpg',
    g: 'cart-1a2b3c4d',
    o: 'https://in.hub.test/p/pk_x/push/off?t=sps_1.abc',
};

let on: Record<string, Handler>;
let waits: Promise<unknown>[];
let fake: {
    showNotification: ReturnType<typeof vi.fn>;
    subscribe: ReturnType<typeof vi.fn>;
    openWindow: ReturnType<typeof vi.fn>;
    skipWaiting: ReturnType<typeof vi.fn>;
};

/** Un evento del service worker con `waitUntil`. */
function ev(extra: Record<string, unknown> = {}): Record<string, unknown> {
    return { waitUntil: (p: Promise<unknown>) => waits.push(p), ...extra };
}

async function settle(): Promise<void> {
    await Promise.all(waits);
    await tick();
}

const newSub = { endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/new', toJSON: () => ({ endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/new', keys: { p256dh: 'BNEW', auth: 'ANEW' } }) };

beforeEach(async () => {
    vi.resetModules();
    vi.unstubAllGlobals();
    on = {};
    waits = [];
    fake = {
        showNotification: vi.fn(() => Promise.resolve()),
        subscribe: vi.fn(() => Promise.resolve(newSub)),
        openWindow: vi.fn(() => Promise.resolve(null)),
        skipWaiting: vi.fn(() => Promise.resolve()),
    };
    vi.spyOn(self, 'addEventListener').mockImplementation(((type: string, fn: Handler) => {
        on[type] = fn;
    }) as typeof self.addEventListener);
    S['registration'] = { showNotification: fake.showNotification, pushManager: { subscribe: fake.subscribe } };
    S['clients'] = { openWindow: fake.openWindow };
    S['skipWaiting'] = fake.skipWaiting;
    S['IGR'] = { h: 'https://in.hub.test', k: 'pk_x' };
    await import('../widgets/push-sw');
});

afterEach(() => {
    vi.restoreAllMocks();
    for (const k of ['registration', 'clients', 'skipWaiting', 'IGR']) delete S[k];
});

describe('service worker de los avisos', () => {
    it('escucha solo install, push, notificationclick y pushsubscriptionchange (sin fetch: no controla páginas)', () => {
        expect(Object.keys(on).sort()).toEqual(['install', 'notificationclick', 'push', 'pushsubscriptionchange']);
        on['install']?.(ev());
        expect(fake.skipWaiting).toHaveBeenCalledTimes(1);
    });

    it('push: muestra el aviso con el texto, el ícono, la imagen, el tema y «No más avisos»', async () => {
        on['push']?.(ev({ data: { json: () => MSG } }));
        await settle();
        expect(fake.showNotification).toHaveBeenCalledWith('Tu carrito te espera', {
            body: MSG.b,
            icon: MSG.i,
            image: MSG.m,
            tag: MSG.g,
            data: { u: MSG.u, o: MSG.o },
            actions: [{ action: 'off', title: 'No más avisos' }],
        });
    });

    it('push: siempre muestra un aviso, aunque los datos no sirvan; nada que no sea https', async () => {
        on['push']?.(
            ev({
                data: {
                    json: () => {
                        throw new SyntaxError('no es JSON');
                    },
                },
            }),
        );
        on['push']?.(ev({ data: null }));
        on['push']?.(ev({ data: { json: () => ({ t: 'Bajó de precio', u: 'javascript:alert(1)', i: 'http://tienda.co/logo.png', m: null, o: 'http://x.co/off' }) } }));
        await settle();
        expect(fake.showNotification).toHaveBeenCalledTimes(3);
        expect(fake.showNotification.mock.calls[0]?.[0]).toBe('tienda.co');
        expect(fake.showNotification.mock.calls[1]?.[0]).toBe('tienda.co');
        expect(fake.showNotification.mock.calls[2]).toEqual(['Bajó de precio', { body: '', icon: undefined, image: undefined, tag: undefined, data: { u: undefined, o: undefined }, actions: [] }]);
    });

    it('notificationclick: abre el enlace rastreado y cierra el aviso', async () => {
        const close = vi.fn();
        on['notificationclick']?.(ev({ action: '', notification: { data: { u: MSG.u, o: MSG.o }, close } }));
        await settle();
        expect(close).toHaveBeenCalledTimes(1);
        expect(fake.openWindow).toHaveBeenCalledWith(MSG.u);
    });

    it('notificationclick «No más avisos»: POST a la URL de baja, sin abrir nada', async () => {
        const calls = hubFetch({ '/push/off': () => [204, {}] });
        on['notificationclick']?.(ev({ action: 'off', notification: { data: { u: MSG.u, o: MSG.o }, close: vi.fn() } }));
        await settle();
        expect(calls).toHaveLength(1);
        expect(calls[0]?.url.href).toBe(MSG.o);
        const init = vi.mocked(fetch).mock.calls[0]?.[1] as RequestInit;
        expect(init.method).toBe('POST');
        expect(init.keepalive).toBe(true);
        expect(fake.openWindow).not.toHaveBeenCalled();
    });

    it('pushsubscriptionchange: suscribe con la misma llave y manda old_endpoint al hub', async () => {
        const calls = hubFetch({ '/push/subscribe': () => [201, { id: 'sps_2', token: 't' }] });
        const key = RAW.buffer;
        on['pushsubscriptionchange']?.(ev({ oldSubscription: { endpoint: 'https://fcm.googleapis.com/fcm/send/old', options: { applicationServerKey: key } }, newSubscription: null }));
        await settle();
        expect(fake.subscribe).toHaveBeenCalledWith({ userVisibleOnly: true, applicationServerKey: key });
        expect(calls).toHaveLength(1);
        expect(calls[0]?.url.href).toBe('https://in.hub.test/p/pk_x/push/subscribe');
        expect(calls[0]?.body).toEqual({ endpoint: newSub.endpoint, keys: { p256dh: 'BNEW', auth: 'ANEW' }, source: 'prompt', old_endpoint: 'https://fcm.googleapis.com/fcm/send/old' });
        const init = vi.mocked(fetch).mock.calls[0]?.[1] as RequestInit;
        expect((init.headers as Record<string, string>)['Content-Type']).toBe('text/plain;charset=UTF-8');
        expect(init.credentials).toBe('omit');
    });

    it('pushsubscriptionchange sin la llave anterior: la toma de widgets.json; con la nueva ya hecha, solo la manda', async () => {
        let calls = hubFetch({ '/widgets.json': () => [200, { widgets: [], push: { key: KEY } }], '/push/subscribe': () => [201, {}] });
        on['pushsubscriptionchange']?.(ev({ oldSubscription: null }));
        await settle();
        expect(calls[0]?.url.href).toBe('https://in.hub.test/p/pk_x/widgets.json');
        expect(Array.from(fake.subscribe.mock.calls[0]?.[0]?.applicationServerKey as Uint8Array)).toEqual(Array.from(RAW));
        expect(calls[1]?.body?.['old_endpoint']).toBeUndefined();

        fake.subscribe.mockClear();
        waits = [];
        calls = hubFetch({ '/push/subscribe': () => [201, {}] });
        on['pushsubscriptionchange']?.(ev({ oldSubscription: { endpoint: 'https://updates.push.services.mozilla.com/wpush/v2/old' }, newSubscription: newSub }));
        await settle();
        expect(fake.subscribe).not.toHaveBeenCalled();
        expect(calls).toHaveLength(1);
        expect(calls[0]?.body?.['endpoint']).toBe(newSub.endpoint);
    });

    it('sin la línea de configuración del plugin no manda nada', async () => {
        delete S['IGR'];
        const calls = hubFetch({});
        on['pushsubscriptionchange']?.(ev({ oldSubscription: null }));
        await settle();
        expect(calls).toHaveLength(0);
    });
});
