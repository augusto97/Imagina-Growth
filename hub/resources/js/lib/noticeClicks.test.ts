import { afterEach, describe, expect, it, vi } from 'vitest';
import { listenNoticeClicks } from './noticeClicks';

afterEach(() => {
    Reflect.deleteProperty(navigator, 'serviceWorker');
});

describe('tocar un aviso con la app abierta', () => {
    it('va a la ruta y le contesta al service worker; ignora lo que no es una ruta de la app', () => {
        const target = new EventTarget();
        Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: target });
        const go = vi.fn();
        listenNoticeClicks(go);
        const port = { postMessage: vi.fn() };
        const send = (data: unknown) => target.dispatchEvent(Object.assign(new Event('message'), { data, ports: [port] }));
        send({ type: 'igr:open', url: '/w/ws_2/bandeja/cnv_1?accion=responder' });
        expect(go).toHaveBeenCalledWith('/w/ws_2/bandeja/cnv_1?accion=responder');
        expect(port.postMessage).toHaveBeenCalledTimes(1);
        send({ type: 'igr:open', url: 'https://malo.test' });
        send({ type: 'igr:open', url: '//malo.test/w/' });
        send({ type: 'otra', url: '/w/ws_1' });
        send(null);
        expect(go).toHaveBeenCalledTimes(1);
    });

    it('sin service worker no hace nada', () => {
        expect(() => listenNoticeClicks(vi.fn())).not.toThrow();
    });
});
