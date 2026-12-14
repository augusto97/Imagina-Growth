import { afterEach, describe, expect, it } from 'vitest';
import { INBOX_MANIFEST } from '@/lib/systemBars';
import { installPwa } from './pwa';

afterEach(() => {
    document.head.querySelectorAll('link[rel="manifest"]').forEach((m) => m.remove());
    document.documentElement.classList.remove('dark');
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
