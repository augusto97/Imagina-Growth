import { afterEach, describe, expect, it, vi } from 'vitest';
import { INBOX_MANIFEST } from '@/lib/systemBars';
import { clearChatNotices, installPwa, showChatNotice } from './pwa';

afterEach(() => {
    document.head.querySelectorAll('link[rel="manifest"]').forEach((m) => m.remove());
    document.documentElement.classList.remove('dark');
    Reflect.deleteProperty(navigator, 'serviceWorker');
});

describe('PWA de la bandeja', () => {
    it('si la página no trae el manifiesto, pone el único, igual en claro y en oscuro (0.39.0)', () => {
        document.documentElement.classList.add('dark');
        installPwa();
        expect(document.querySelector('link[rel="manifest"]')?.getAttribute('href')).toBe(INBOX_MANIFEST);
    });

    it('no lo duplica al volver a la bandeja', () => {
        installPwa();
        installPwa();
        const links = document.querySelectorAll('link[rel="manifest"]');
        expect(links).toHaveLength(1);
        expect(links[0]?.getAttribute('href')).toBe(INBOX_MANIFEST);
    });

    it('cambia uno de antes (por modo) por el único, sin agregar otro', () => {
        const link = document.createElement('link');
        link.rel = 'manifest';
        link.href = '/inbox-dark.webmanifest';
        document.head.appendChild(link);
        installPwa();
        expect(document.querySelectorAll('link[rel="manifest"]')).toHaveLength(1);
        expect(link.getAttribute('href')).toBe(INBOX_MANIFEST);
    });
});

describe('avisos de un chat con la app abierta (0.77.0)', () => {
    it('los muestra el service worker con la etiqueta del push, y se quitan al abrir el chat', async () => {
        const close = vi.fn();
        const shown = [{ tag: 'chat-cnv_1', close }, { tag: 'pregunta-cnv_1', close }, { tag: 'chat-cnv_2', close }];
        const worker = { showNotification: vi.fn(() => Promise.resolve()), getNotifications: vi.fn(({ tag }: { tag: string }) => Promise.resolve(shown.filter((n) => n.tag === tag))) };
        Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { getRegistration: () => Promise.resolve(worker) } });

        expect(await showChatNotice({ title: 'Ana', body: 'Hola', chat: 'cnv_1', url: '/w/ws_1/bandeja/cnv_1', silent: false })).toBe(true);
        expect(worker.showNotification).toHaveBeenCalledWith('Ana', expect.objectContaining({ body: 'Hola', silent: false, tag: 'chat-cnv_1', data: { url: '/w/ws_1/bandeja/cnv_1' } }));
        await clearChatNotices('cnv_1');
        // El del mensaje y el de lo que preguntó la IA (0.87.0); los de otros chats se quedan.
        expect(worker.getNotifications.mock.calls.map(([o]) => o.tag)).toEqual(['chat-cnv_1', 'pregunta-cnv_1']);
        expect(close).toHaveBeenCalledTimes(2);
    });

    it('si el navegador también recibe el push de este negocio, el de la página sale en silencio', async () => {
        const worker = { showNotification: vi.fn(() => Promise.resolve()), getNotifications: vi.fn(() => Promise.resolve([])) };
        Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { getRegistration: () => Promise.resolve(worker) } });
        await showChatNotice({ title: 'Ana', body: 'Hola', chat: 'cnv_1', url: '/w/ws_1/bandeja/cnv_1', silent: true });
        expect(worker.showNotification).toHaveBeenCalledWith('Ana', expect.objectContaining({ silent: true }));
    });

    it('sin service worker dice que no pudo, sin fallar', async () => {
        expect(await showChatNotice({ title: 'Ana', body: 'Hola', chat: null, url: '/w/ws_1/bandeja', silent: false })).toBe(false);
        await expect(clearChatNotices('cnv_1')).resolves.toBeUndefined();
    });
});
