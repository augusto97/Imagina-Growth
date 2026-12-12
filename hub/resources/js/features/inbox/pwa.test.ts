import { afterEach, describe, expect, it } from 'vitest';
import { INBOX_MANIFESTS } from '@/lib/systemBars';
import { installPwa } from './pwa';

afterEach(() => {
    document.head.querySelectorAll('link[rel="manifest"]').forEach((m) => m.remove());
    document.documentElement.classList.remove('dark');
});

describe('PWA de la bandeja', () => {
    it('si la página no trae el manifiesto, pone el del modo que se ve (la barra de gestos de la app instalada sale de ahí)', () => {
        document.documentElement.classList.add('dark');
        installPwa();
        expect(document.querySelector('link[rel="manifest"]')?.getAttribute('href')).toBe(INBOX_MANIFESTS.dark);
    });

    it('en claro, el claro, y no lo duplica al volver a la bandeja', () => {
        installPwa();
        installPwa();
        const links = document.querySelectorAll('link[rel="manifest"]');
        expect(links).toHaveLength(1);
        expect(links[0]?.getAttribute('href')).toBe(INBOX_MANIFESTS.light);
    });

    it('no cambia el que ya trae la página', () => {
        const link = document.createElement('link');
        link.rel = 'manifest';
        link.href = INBOX_MANIFESTS.dark;
        document.head.appendChild(link);
        installPwa();
        expect(document.querySelectorAll('link[rel="manifest"]')).toHaveLength(1);
        expect(link.getAttribute('href')).toBe(INBOX_MANIFESTS.dark);
    });
});
