/* Una web sin nuestro plugin (0.95.0): arranca el tracker con lo que deja `web.js` y deja limpio lo que cada prueba puso en la página. */
import { vi } from 'vitest';
import { KEY, reset, SITE } from '../helpers';

const W = window as unknown as Record<string, unknown>;
const native = { push: history.pushState, replace: history.replaceState };
const added: [EventTarget, string, EventListenerOrEventListenerObject, boolean | AddEventListenerOptions | undefined][] = [];
for (const t of [window, document] as EventTarget[]) {
    const add = t.addEventListener.bind(t);
    t.addEventListener = (n: string, f: EventListenerOrEventListenerObject, o?: boolean | AddEventListenerOptions) => {
        added.push([t, n, f, o]);
        add(n, f, o);
    };
}

export function resetWeb(): void {
    (globalThis as Record<string, unknown>)['__WEB__'] = true;
    for (const [t, n, f, o] of added.splice(0)) t.removeEventListener(n, f, o);
    history.pushState = native.push;
    history.replaceState = native.replace;
    for (const k of ['Shopify', 'consentPolicyManager', 'wf', 'Cookiebot', 'navigation']) delete W[k];
    reset();
    document.title = 'Mi tienda';
    document.body.className = document.body.id = '';
}

/** `web`: la plataforma que se eligió al conectar. */
export async function bootWeb(config: Record<string, unknown> = {}): Promise<void> {
    W['igrConfig'] = {
        siteId: SITE,
        siteKey: KEY,
        endpoint: 'https://in.hub.test/v1/b',
        platform: 'web',
        web: 'other',
        currency: 'COP',
        consentMode: 'informed',
        widgetsUrl: 'https://hub.test/p/' + KEY + '/widgets.json',
        widgetsJs: 'https://hub.test/p/js/abc/igr-widgets.js',
        ...config,
    };
    vi.resetModules();
    await import('../../src/index');
}

/** Lo que hace el router de una web: cambia la dirección y, un rato después, pinta la página. */
export function go(url: string, paint?: () => void, after = 0): void {
    history.pushState({}, '', url);
    if (!paint) return;
    if (after) setTimeout(paint, after);
    else paint();
}
