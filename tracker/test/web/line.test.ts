import { beforeEach, describe, expect, it, vi } from 'vitest';
import { setUrl } from '../helpers';
import { resetWeb } from './helpers';

/* La línea que se pega en la web (0.95.0): lo que hace `web.js` con la configuración que le pone el hub en `__IGR_LINE__`. */

const W = window as unknown as Record<string, unknown>;
const SRC = 'https://hub.test/p/js/0123456789ab/igr-web.js';
const CONFIG = { siteId: 'st_1', siteKey: 'pk_live_1', endpoint: 'https://hub.test/v1/b', platform: 'web' };
/** Los archivos que pidió, sin dejar que happy-dom intente bajarlos. */
let asked: HTMLScriptElement[] = [];

/** Lo mismo que hace el navegador cada vez que encuentra la línea en la página. */
async function paste(domains = ['tienda.co', 'www.tienda.co']): Promise<void> {
    (globalThis as Record<string, unknown>)['__IGR_LINE__'] = { d: domains, s: SRC, c: CONFIG };
    vi.resetModules();
    await import('../../src/line');
}

beforeEach(() => {
    resetWeb();
    vi.restoreAllMocks();
    for (const k of ['__igrLine', 'igrConfig', 'igr']) delete W[k];
    asked = [];
    vi.spyOn(document.head, 'appendChild').mockImplementation((n) => {
        asked.push(n as unknown as HTMLScriptElement);
        return n;
    });
    setUrl('https://tienda.co/');
});

describe('la línea que se pega', () => {
    it('deja la configuración y carga el resto sin detener la página', async () => {
        await paste();

        expect(W['igrConfig']).toEqual(CONFIG);
        expect(asked.map((s) => [s.src, s.async])).toEqual([[SRC, true]]);
    });

    it('pegada dos veces, o ejecutada otra vez en cada página, funciona una sola vez', async () => {
        await paste();
        await paste();
        history.pushState({}, '', '/otra');
        await paste();

        expect(asked).toHaveLength(1);
    });

    it('en una dirección que no es de esa web no hace nada', async () => {
        await paste(['otra.com']);

        expect(W['igrConfig']).toBeUndefined();
        expect(asked).toHaveLength(0);
    });

    it('con el plugin de WordPress en la misma página, manda el plugin aunque la línea corra primero', async () => {
        const state = vi.spyOn(document, 'readyState', 'get').mockReturnValue('loading');
        await paste();
        expect(asked).toHaveLength(0);

        // El plugin deja lo suyo más abajo en la misma página.
        W['igrConfig'] = { siteKey: 'pk_live_plugin', platform: 'woocommerce' };
        state.mockReturnValue('interactive');
        document.dispatchEvent(new Event('DOMContentLoaded'));

        expect((W['igrConfig'] as { siteKey: string }).siteKey).toBe('pk_live_plugin');
        expect(asked).toHaveLength(0);
    });

    it('sin el plugin, espera a que la página esté lista y sigue', async () => {
        const state = vi.spyOn(document, 'readyState', 'get').mockReturnValue('loading');
        await paste();
        state.mockReturnValue('interactive');
        document.dispatchEvent(new Event('DOMContentLoaded'));

        expect(asked).toHaveLength(1);
    });
});
