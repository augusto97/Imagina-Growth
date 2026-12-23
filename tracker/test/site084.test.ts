/*
 * Widgets que no estorban (0.84.0): los popups esperan a quien escribe, a quien conversa y al aviso de cookies; los botones
 * flotantes no se tapan, y con el hub caído los espacios se recogen.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { WidgetCfg } from '../widgets/lib/types';
import { beacons, boot as bootTracker, reset, setUrl } from './helpers';
import { BASE, ctx, fakeTracker, hubFetch, overlay, renderer, tick } from './whelpers';

const W = window as unknown as Record<string, unknown>;
const html = document.documentElement;

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    html.removeAttribute('style');
    document.querySelectorAll('igr-w').forEach((e) => e.remove());
    setUrl('https://tienda.co/');
});
afterEach(() => vi.useRealTimers());

/** Arranca el runtime con renderizadores de prueba. */
function start(widgets: unknown[], fakes: Record<string, unknown> = {}, more: Record<string, unknown> = {}): Promise<unknown> {
    fakeTracker(true);
    W['igrPage'] = { type: 'home' };
    W['igrConfig'] = { widgetsUrl: BASE + 'widgets.json', widgetsJs: 'https://tienda.co/a/igr-widgets.js?ver=1', currency: 'COP', ...(more['config'] as object) };
    W['__igrWidgets'] = { widgets, ...more };
    W['__igrW'] = { r: fakes };
    return import('../widgets/runtime');
}

/** `fetch` que nunca contesta, como un hub colgado; se corta con la señal. */
function hung(): ReturnType<typeof vi.fn> {
    const f = vi.fn(
        (_u: string, init?: RequestInit) =>
            new Promise((_ok, no) => {
                init?.signal?.addEventListener('abort', () => no(new Error('abort')));
            }),
    );
    vi.stubGlobal('fetch', f);
    return f;
}

const fake = (ms = 0): Promise<unknown> => vi.advanceTimersByTimeAsync(ms);
const timers = (): void => void vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });

describe('el hub no contesta (S13)', () => {
    it('una consulta se rinde a los 6 segundos y un envío a los 20', async () => {
        timers();
        fakeTracker(true);
        const x = await ctx();
        hung();
        const got: number[] = [];
        void x.get('reviews').then((r) => got.push(r.status));
        void x.post('widgets/wg_1/submit', {}).then((r) => got.push(r.status + 100));
        await fake(5900);
        expect(got).toEqual([]);
        await fake(200);
        expect(got).toEqual([0]);
        await fake(13800);
        expect(got).toEqual([0]);
        await fake(200);
        expect(got).toEqual([0, 100]);
    });

    it('las reseñas no dicen «aún no tiene reseñas» si el hub falló: el espacio se recoge', async () => {
        fakeTracker(true);
        const x = await ctx();
        await import('../widgets/reviews');
        const show = async (status: number, body: unknown): Promise<HTMLElement> => {
            hubFetch({ '/reviews': () => [status, body] });
            const slot = document.createElement('div');
            slot.style.minHeight = '320px';
            document.body.append(slot);
            renderer('reviews')(slot, null, x, { productId: '7', layout: 'list' });
            await tick(5);
            return slot;
        };
        const down = await show(503, { error: 'unavailable' });
        expect([down.hidden, down.style.minHeight, down.shadowRoot?.textContent ?? '']).toEqual([true, '0', '']);
        const none = await show(200, { reviews: [], write_url: null });
        expect(none.hidden).toBe(false);
        expect(none.shadowRoot?.textContent).toContain('Este producto aún no tiene reseñas.');
    });

    it('si widgets.json no llega en 6 segundos, los espacios de la página no se quedan esperando', async () => {
        timers();
        document.body.innerHTML = '<div data-igr-slot="reviews"></div>';
        beacons();
        let answer: (r: Response) => void = () => undefined;
        vi.stubGlobal('fetch', vi.fn(() => new Promise((ok) => (answer = ok as typeof answer))));
        await bootTracker({ widgetsUrl: BASE + 'widgets.json', widgetsJs: 'https://tienda.co/a/igr-widgets.js?ver=1' });
        const js = (): number => document.querySelectorAll('script[src*="igr-widgets.js"]').length;
        await fake(5900);
        expect(js()).toBe(0);
        await fake(300);
        expect(js()).toBe(1);
        // La respuesta que llega tarde no lo carga dos veces.
        answer(new Response(JSON.stringify({ widgets: [{ id: 'wg_1', kind: 'popup' }] })));
        await fake(50);
        expect(js()).toBe(1);
    });
});

describe('los popups esperan (S6 y S24)', () => {
    const popup = (type: string, value?: number, kind = 'popup'): unknown => ({ id: 'wg_1', kind, targeting: { trigger: { type, value } } });
    const field = (markup: string): HTMLElement => {
        document.body.insertAdjacentHTML('beforeend', markup);
        const f = document.body.lastElementChild as HTMLElement;
        f.focus();
        return f;
    };

    it.each(['<input type="search">', '<textarea></textarea>', '<select><option>S</option></select>', '<input>'])('con el cursor en %s no se abre; al terminar, sí', async (markup) => {
        timers();
        const open = vi.fn();
        const f = field(markup);
        await start([popup('time', 8)], { popup: open });
        await fake(20000);
        expect(open).not.toHaveBeenCalled();
        f.blur();
        await fake(2100);
        expect(open).toHaveBeenCalledTimes(1);
    });

    it('una casilla o un botón con el foco no lo detienen, ni el campo que el tema enfoca solo al cargar', async () => {
        timers();
        const open = vi.fn();
        field('<input type="checkbox">');
        await start([popup('immediate')], { popup: open });
        await fake(10);
        expect(open).toHaveBeenCalledTimes(1);

        reset();
        vi.resetModules();
        const again = vi.fn();
        field('<input type="search">');
        Object.defineProperty(navigator, 'userActivation', { configurable: true, value: { hasBeenActive: false } });
        await start([popup('immediate')], { popup: again });
        await fake(10);
        delete (navigator as { userActivation?: unknown }).userActivation;
        expect(again).toHaveBeenCalledTimes(1);
    });

    it('con el chat abierto espera, aunque el cursor no esté en su caja', async () => {
        timers();
        const chat = document.createElement('igr-w');
        chat.setAttribute('data-igr-w', 'chat');
        const wrap = document.createElement('div');
        wrap.className = 'o on';
        chat.attachShadow({ mode: 'open' }).append(wrap);
        document.body.append(chat);
        const open = vi.fn();
        const bar = vi.fn();
        await start([popup('time', 8), { ...(popup('immediate', 0, 'bar') as object), id: 'wg_2' }], { popup: open, bar });
        await fake(30000);
        expect(open).not.toHaveBeenCalled();
        // La barra no se lleva el cursor ni tapa el chat: sale como siempre.
        expect(bar).toHaveBeenCalledTimes(1);
        wrap.className = 'o';
        await fake(2100);
        expect(open).toHaveBeenCalledTimes(1);
    });

    it('la intención de salida no se gasta mientras escribe', async () => {
        timers();
        const open = vi.fn();
        const f = field('<input>');
        await start([popup('exit_intent')], { popup: open });
        const leave = (): void => void document.dispatchEvent(new MouseEvent('mouseout', { clientY: -1, bubbles: true }));
        await fake(4000);
        leave();
        await fake(5000);
        expect(open).not.toHaveBeenCalled();
        f.blur();
        await fake(5000);
        expect(open).not.toHaveBeenCalled();
        leave();
        await fake(10);
        expect(open).toHaveBeenCalledTimes(1);
    });

    it('el que abre la persona no espera nada', async () => {
        const open = vi.fn();
        document.body.innerHTML = '<a data-igr-open="wg_1" href="#">Ver</a><textarea></textarea>';
        (document.querySelector('textarea') as HTMLElement).focus();
        await start([popup('click')], { popup: open });
        await tick(5);
        (document.querySelector('a') as HTMLElement).click();
        await tick(5);
        expect(open).toHaveBeenCalledTimes(1);
        // Y dice que lo pidió: solo entonces un popup de esquina toma el cursor.
        expect((open.mock.calls[0] as unknown[])[3]).toMatchObject({ asked: true });
    });

    it('espera la respuesta al aviso de cookies, como mucho 15 segundos', async () => {
        timers();
        const notice = (): HTMLElement => {
            const n = document.createElement('div');
            n.setAttribute('data-igr-banner', '');
            document.body.append(n);
            return n;
        };
        const open = vi.fn();
        const n = notice();
        await start([popup('time', 3)], { popup: open });
        await fake(9000);
        expect(open).not.toHaveBeenCalled();
        n.remove();
        await fake(2100);
        expect(open).toHaveBeenCalledTimes(1);

        reset();
        vi.resetModules();
        const late = vi.fn();
        notice();
        await start([popup('time', 3)], { popup: late });
        await fake(14000);
        expect(late).not.toHaveBeenCalled();
        await fake(4000);
        expect(late).toHaveBeenCalledTimes(1);
    });
});

describe('el popup y el cursor (S6)', () => {
    const show = async (layout: string, slotCtx: Record<string, unknown> = {}): Promise<{ root: ShadowRoot; host: HTMLElement }> => {
        const cfg = { id: 'wg_1', kind: 'popup', content: { title: 'Hola', fields: [{ key: 'email', type: 'email' }] }, design: { layout } } as unknown as WidgetCfg;
        const x = await ctx([cfg]);
        await import('../widgets/capture');
        renderer('popup')(null, x.live(cfg), x, slotCtx);
        await tick(5);
        const root = overlay('popup');
        return { root, host: root.host as HTMLElement };
    };
    const search = (): HTMLInputElement => {
        document.body.innerHTML = '<input type="search">';
        const f = document.querySelector('input') as HTMLInputElement;
        f.focus();
        return f;
    };

    it('el de esquina no toma el cursor; si lo pidió la persona, sí', async () => {
        fakeTracker(true);
        const f = search();
        const { root, host } = await show('corner');
        expect(document.activeElement).toBe(f);
        (root.querySelector('.x') as HTMLButtonElement).click();
        expect(host.isConnected).toBe(false);
        expect(document.activeElement).toBe(f);

        const { host: asked } = await show('corner', { asked: true });
        expect(document.activeElement).toBe(asked);
    });

    it('el del centro sí lo toma y, al cerrar, lo devuelve sin mover la página', async () => {
        fakeTracker(true);
        const f = search();
        const { root, host } = await show('center');
        expect(document.activeElement).toBe(host);
        const back = vi.spyOn(f, 'focus');
        (root.querySelector('.x') as HTMLButtonElement).click();
        expect(back).toHaveBeenCalledWith({ preventScroll: true });
        expect(document.activeElement).toBe(f);
    });
});

describe('el aviso de cookies propio sube los botones flotantes (S24)', () => {
    let fire: () => void = () => undefined;
    const open = async (width: number): Promise<HTMLElement> => {
        const all: (() => void)[] = [];
        vi.stubGlobal(
            'ResizeObserver',
            class {
                constructor(private cb: () => void) {
                    all.push(cb);
                }
                observe(): void {
                    this.cb();
                }
                disconnect(): void {}
            },
        );
        fire = () => all.forEach((f) => f());
        vi.stubGlobal('innerWidth', width);
        vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(120);
        W['igrConfig'] = { banner: { text: 'Usamos cookies.', accept: 'Aceptar', reject: 'Rechazar' } };
        await import('../src/banner');
        return document.querySelector('[data-igr-banner]') as HTMLElement;
    };

    it('en el celular suben su alto y 12 px más, y bajan al responder', async () => {
        const host = await open(360);
        expect(html.style.getPropertyValue('--igb')).toBe('132px');
        (host.shadowRoot?.querySelector('button.y') as HTMLButtonElement).click();
        fire();
        expect(html.style.getPropertyValue('--igb')).toBe('0px');
    });

    it('en el computador va centrado y no los toca', async () => {
        await open(1280);
        expect(html.style.getPropertyValue('--igb')).toBe('');
    });
});

describe('los botones flotantes no se tapan (S14)', () => {
    /** Medidas de cada botón en un celular de 360 px, por el texto que lleva. */
    const size = (el: HTMLElement): { left: number; width: number; height: number } => {
        const t = el.textContent ?? '';
        if (/Mis recompensas/.test(t)) return { left: 16, width: 180, height: 44 };
        if (/Quiz/.test(t)) return { left: 16, width: 150, height: 46 };
        if (/10 %/.test(t)) return { left: 16, width: 120, height: 40 };
        return { left: 284, width: 56, height: 56 };
    };
    const igs = (kind: string): string => (document.querySelector('[data-igr-w="' + kind + '"]') as HTMLElement).style.getPropertyValue('--igs');

    it('recompensas, quiz y recordatorio en la misma esquina quedan uno encima del otro', async () => {
        for (const [prop, key] of [['offsetLeft', 'left'], ['offsetWidth', 'width'], ['offsetHeight', 'height']] as const) {
            vi.spyOn(HTMLElement.prototype, prop, 'get').mockImplementation(function (this: HTMLElement) {
                return this.isConnected ? size(this)[key] : 0;
            });
        }
        vi.stubGlobal(
            'ResizeObserver',
            class {
                constructor(private cb: () => void) {}
                observe(): void {
                    this.cb();
                }
            },
        );
        W['__igrW'] = { r: {} };
        for (const f of ['capture', 'wa', 'loyalty']) await import('../widgets/' + f + '.ts');
        const real = (W['__igrW'] as { r: Record<string, unknown> }).r;
        await start(
            [
                { id: 'wg_q', kind: 'quiz', content: { title: 'Quiz' }, targeting: { trigger: { type: 'click' } } },
                { id: 'wg_t', kind: 'teaser', content: { teaser: '10 % para ti' }, targeting: { trigger: { type: 'immediate' } } },
                { id: 'wg_w', kind: 'wa_widget', content: { title: 'Escríbenos' }, wa: { number: '573001112233' }, targeting: { trigger: { type: 'immediate' } } },
            ],
            real,
            { rewards: { label: 'Mis recompensas' }, config: { account: { url: 'https://tienda.co/mi-cuenta/' } } },
        );
        await tick(20);
        // El de WhatsApp está al otro lado: no se mueve. Los demás, en su orden y no en el de carga.
        expect(igs('wa')).toBe('0px');
        expect(igs('rewards')).toBe('0px');
        expect(igs('launcher')).toBe('54px');
        expect(igs('teaser')).toBe('110px');

        // Al abrir el recordatorio desaparece su botón y los demás siguen en su sitio.
        (overlay('teaser').querySelector('button') as HTMLButtonElement).click();
        dispatchEvent(new Event('resize'));
        expect(igs('launcher')).toBe('54px');
    });

    it('cada paquete suma `--igs` a su posición', async () => {
        const fs = await import('node:fs');
        for (const f of ['wa', 'capture', 'loyalty', 'runtime']) expect(fs.readFileSync('widgets/' + f + '.ts', 'utf8'), f).toContain('var(--igs');
    });
});
