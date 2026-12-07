import { afterEach, describe, expect, it } from 'vitest';
import { INBOX_MANIFESTS } from '@/lib/systemBars';
import { useUi } from '@/stores/ui';
import { installPwa } from './pwa';

afterEach(() => {
    document.head.querySelectorAll('link[rel="manifest"]').forEach((m) => m.remove());
    useUi.setState({ theme: 'system' });
});

describe('PWA de la bandeja', () => {
    it('pone el manifiesto del tema elegido (la barra de gestos de la app instalada sale de ahí)', () => {
        useUi.setState({ theme: 'dark' });
        installPwa();
        expect(document.querySelector('link[rel="manifest"]')?.getAttribute('href')).toBe(INBOX_MANIFESTS.dark);
    });

    it('en «Sistema», el manifiesto sin color, y no lo duplica al volver a la bandeja', () => {
        installPwa();
        installPwa();
        const links = document.querySelectorAll('link[rel="manifest"]');
        expect(links).toHaveLength(1);
        expect(links[0]?.getAttribute('href')).toBe(INBOX_MANIFESTS.system);
    });
});
