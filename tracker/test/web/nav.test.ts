import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Envelope } from '../../src/types';
import { setUrl } from '../helpers';
import { contractErrors } from '../schema';
import { bootWeb, go, resetWeb } from './helpers';

/** Una web que cambia de página sin recargar (Wix y muchas hechas a la medida): cada página cuenta una vez, ya pintada (0.95.0). */
let sent: Envelope[] = [];
let asked: string[] = [];

beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2027-11-26T15:00:00Z'));
    resetWeb();
    setUrl('https://mitienda.com/?utm_source=meta&utm_campaign=lunes', 'https://l.facebook.com/');
    sent = [];
    asked = [];
    vi.stubGlobal('Blob', class { constructor(public parts: string[]) {} });
    Object.defineProperty(navigator, 'sendBeacon', { configurable: true, value: (_u: string, b: { parts: string[] }) => (sent.push(...(JSON.parse(b.parts[0] as string) as { events: Envelope[] }).events), true) });
    vi.stubGlobal('fetch', vi.fn((u: string) => (asked.push(u), Promise.resolve(new Response('{"widgets":[]}')))));
});
afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

const paint = (title: string, h1 = title, head = '') => () => {
    document.head.innerHTML = head;
    document.title = title;
    document.body.innerHTML = '<h1>' + h1 + '</h1>';
};
const ld = (name: string, price: string) => '<script type="application/ld+json">' + JSON.stringify({ '@type': 'Product', name, offers: { price, priceCurrency: 'COP', availability: 'InStock' } }) + '</script>';
const wait = async (ms: number) => {
    await vi.advanceTimersByTimeAsync(ms);
    (window as unknown as { igr: { flush: () => void } }).igr.flush();
};
const seen = () => sent.filter((e) => e.event === 'page.viewed').map((e) => (e.context['page'] as { path: string }).path + ' ' + (e.context['page'] as { title: string }).title);

describe('cambiar de página sin recargar', () => {
    it('la primera sale igual que en WordPress: con su anuncio, su sesión y el contrato de una web', async () => {
        await bootWeb();
        await wait(10);
        expect(seen()).toEqual(['/ Mi tienda']);
        expect(sent[0]).toMatchObject({ schema_version: 28, source: { type: 'browser', platform: 'web' }, context: { page_type: 'home', utm: { source: 'meta', campaign: 'lunes' } } });
        expect(sent[0]?.identity['anonymous_id']).toBeTruthy();
        expect(contractErrors(sent[0])).toEqual([]);
    });

    it('cuenta la página cuando la web ya la pintó, con su título y su producto', async () => {
        await bootWeb();
        await wait(10);
        go('/producto/tenis', paint('Tenis | Mi tienda', 'Tenis', ld('Tenis', '129900')), 900);
        await wait(600);
        expect(seen()).toHaveLength(1); // todavía se ve la anterior
        await wait(1500);
        expect(seen()).toEqual(['/ Mi tienda', '/producto/tenis Tenis | Mi tienda']);
        const product = sent.find((e) => e.event === 'product.viewed');
        expect(product?.properties).toEqual({ product_id: 'tenis', name: 'Tenis', price: '129900', currency: 'COP', in_stock: true });
        for (const e of sent) expect(contractErrors(e)).toEqual([]);
        // Llegó desde la página anterior y sigue siendo la misma visita del anuncio.
        const pv = sent.filter((e) => e.event === 'page.viewed')[1] as Envelope;
        expect((pv.context['page'] as { referrer: string }).referrer).toBe('https://mitienda.com/?utm_source=meta&utm_campaign=lunes');
        expect(pv.context['utm']).toEqual({ source: 'meta', campaign: 'lunes' });
        expect(pv.identity['session_id']).toBe(sent[0]?.identity['session_id']);
        expect((pv.context['last_touch'] as { utm: unknown }).utm).toEqual({ source: 'meta', campaign: 'lunes' });
    });

    it('un filtro, un ancla o la misma dirección otra vez no son otra página', async () => {
        await bootWeb();
        await wait(10);
        for (const u of ['/#opiniones', '/?color=rojo', '/?utm_source=x', '/']) go(u, paint('Otro título'));
        history.replaceState({}, '', '/?orden=precio');
        await wait(4000);
        expect(seen()).toHaveLength(1);
    });

    it('una redirección no cuenta la página por la que solo pasó', async () => {
        await bootWeb();
        await wait(10);
        go('/entrar');
        await wait(50);
        history.replaceState({}, '', '/mi-cuenta');
        paint('Mi cuenta')();
        await wait(3500);
        expect(seen()).toEqual(['/ Mi tienda', '/mi-cuenta Mi cuenta']);
    });

    it('quien pasa rápido de una a otra deja las dos, cada una con lo suyo', async () => {
        await bootWeb();
        await wait(10);
        go('/producto/tenis', paint('Tenis', 'Tenis'), 100); // sin precio: se espera un momento más
        await wait(1500);
        go('/producto/camisa', paint('Camisa', 'Camisa', ld('Camisa', '50000')));
        await wait(3500);
        expect(seen()).toEqual(['/ Mi tienda', '/producto/tenis Tenis', '/producto/camisa Camisa']);
    });

    it('una página que nunca cambia de título también cuenta, y sin inventar el producto de antes', async () => {
        paint('Tienda', 'Tenis', ld('Tenis', '129900'))();
        setUrl('https://mitienda.com/producto/tenis');
        await bootWeb();
        await wait(10);
        go('/producto/camisa');
        await wait(3400);
        const views = sent.filter((e) => e.event === 'page.viewed');
        expect(views.map((e) => e.properties)).toEqual([
            { page_type: 'product', object_id: 'tenis', object_type: 'product' },
            { page_type: 'product', object_id: 'camisa', object_type: 'product' },
        ]);
        expect(sent.filter((e) => e.event === 'product.viewed')).toHaveLength(1);
    });

    it('atrás y adelante también cuentan', async () => {
        await bootWeb();
        await wait(10);
        go('/nosotros', paint('Nosotros'));
        await wait(1000);
        setUrl('https://mitienda.com/');
        paint('Mi tienda')();
        dispatchEvent(new PopStateEvent('popstate'));
        await wait(1000);
        expect(seen()).toEqual(['/ Mi tienda', '/nosotros Nosotros', '/ Mi tienda']);
    });

    it('si la persona cierra la página antes de que esté lista, igual cuenta', async () => {
        await bootWeb();
        await wait(10);
        go('/contacto', paint('Contacto'));
        await vi.advanceTimersByTimeAsync(250);
        dispatchEvent(new Event('pagehide'));
        expect(seen()).toEqual(['/ Mi tienda', '/contacto Contacto']);
    });

    it('una web que llega vacía se cuenta cuando ya tiene título', async () => {
        document.title = '';
        await bootWeb();
        await wait(400);
        expect(seen()).toHaveLength(0);
        document.title = 'Lista';
        await wait(400);
        expect(seen()).toEqual(['/ Lista']);
    });

    it('«se quedó mirando» vuelve a empezar en cada página', async () => {
        await bootWeb();
        await wait(31_000);
        go('/nosotros', paint('Nosotros'));
        await wait(1000);
        expect(sent.filter((e) => e.event === 'page.engaged')).toHaveLength(1);
        await wait(31_000);
        const engaged = sent.filter((e) => e.event === 'page.engaged');
        expect(engaged.map((e) => (e.context['page'] as { path: string }).path)).toEqual(['/', '/nosotros']);
        expect(engaged[1]?.properties['seconds_visible']).toBeLessThan(35);
    });
});

describe('el historial de la web sigue siendo suyo', () => {
    it('primero va lo suyo, con lo que devuelve y con sus errores', async () => {
        const own = vi.fn(() => 'suyo');
        history.pushState = own as unknown as History['pushState'];
        await bootWeb();
        expect(history.pushState({ a: 1 }, '', '/x')).toBe('suyo');
        expect(own).toHaveBeenCalledWith({ a: 1 }, '', '/x');
        history.replaceState = (() => {
            throw new Error('de la web');
        }) as History['replaceState'];
    });

    it('el error de la web le llega a la web y uno nuestro, nunca', async () => {
        history.pushState = (() => {
            throw new Error('de la web');
        }) as History['pushState'];
        await bootWeb();
        expect(() => history.pushState({}, '', '/x')).toThrow('de la web');
        history.pushState = Object.getPrototypeOf(history).pushState;
        resetWeb();
        setUrl('https://mitienda.com/');
        await bootWeb();
        vi.spyOn(document, 'querySelectorAll').mockImplementation(() => {
            throw new Error('nuestro');
        });
        expect(() => history.pushState({}, '', '/y')).not.toThrow();
        vi.restoreAllMocks();
    });

    it('si otro script también lo envuelve, antes o después, los dos se enteran', async () => {
        const other: string[] = [];
        const wrap = () => {
            const fn = history.pushState;
            history.pushState = function (this: History, ...a: Parameters<History['pushState']>) {
                fn.apply(this, a);
                other.push(String(a[2]));
            };
        };
        wrap();
        await bootWeb();
        wrap();
        await wait(10);
        go('/nosotros', paint('Nosotros'));
        await wait(1000);
        expect(other).toEqual(['/nosotros', '/nosotros']);
        expect(seen()).toEqual(['/ Mi tienda', '/nosotros Nosotros']);
    });

    it('si el navegador avisa solo, no se toca', async () => {
        const nav = Object.assign(new EventTarget(), { currentEntry: {} });
        (window as unknown as Record<string, unknown>)['navigation'] = nav;
        const before = history.pushState;
        await bootWeb();
        await wait(10);
        expect(history.pushState).toBe(before);
        go('/nosotros', paint('Nosotros'));
        nav.dispatchEvent(new Event('currententrychange'));
        await wait(1000);
        expect(seen()).toEqual(['/ Mi tienda', '/nosotros Nosotros']);
    });

    it('un router que guardó la función de antes también se nota, después de un clic', async () => {
        const saved = history.pushState.bind(history);
        await bootWeb();
        await wait(10);
        document.body.innerHTML = '<a>Nosotros</a>';
        document.querySelector('a')?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        saved({}, '', '/nosotros');
        paint('Nosotros')();
        await wait(2000);
        expect(seen()).toEqual(['/ Mi tienda', '/nosotros Nosotros']);
    });
});

describe('los widgets se piden para cada página', () => {
    it('con el tipo y la dirección nuevos, y en el pago no se piden', async () => {
        await bootWeb();
        await wait(50);
        go('/collections/zapatos', paint('Zapatos'));
        await wait(1000);
        go('/checkout', paint('Pagar'));
        await wait(1000);
        const q = asked.map((u) => new URL(u)).map((u) => u.searchParams.get('page_type') + ' ' + u.searchParams.get('path'));
        expect(q).toEqual(['home /', 'category /collections/zapatos']);
        expect(sent.filter((e) => e.event === 'page.viewed').at(-1)?.context['page_type']).toBe('checkout');
    });
});

describe('en el pago no sale nada nuestro', () => {
    /** Los widgets ya puestos (`turn` del runtime) y nuestro aviso de cookies. */
    async function shown(): Promise<{ turned: string[]; banner: HTMLElement }> {
        const turned: string[] = [];
        await bootWeb();
        await wait(50);
        (window as unknown as Record<string, unknown>)['__igrW'] = { turn: (_d: unknown, type: string) => turned.push(type) };
        const banner = document.createElement('div');
        banner.setAttribute('data-igr-banner', '');
        document.documentElement.append(banner);
        return { turned, banner };
    }

    it('ni un instante, si se sabe por la dirección', async () => {
        const { turned, banner } = await shown();
        go('/checkout', paint('Pagar'), 900);
        expect(turned).toEqual(['checkout']);
        expect(banner.style.display).toBe('none');
        await wait(3000);
        go('/collections/zapatos', paint('Zapatos'));
        expect(banner.style.display).toBe('');
        await wait(1500);
        expect(turned.at(-1)).toBe('category');
        banner.remove();
    });

    it('o en cuanto la web lo pinta, si la dirección no lo dice', async () => {
        const { turned, banner } = await shown();
        go('/paso-3', () => {
            paint('Tus datos')();
            document.body.insertAdjacentHTML('beforeend', '<input autocomplete="cc-number">');
        });
        await wait(1500);
        expect(turned.at(-1)).toBe('checkout');
        expect(banner.style.display).toBe('none');
        banner.remove();
    });
});

describe('lo que se escribe en la web no se lee', () => {
    it('ni sus formularios ni lo que dejan en la dirección', async () => {
        setUrl('https://mitienda.com/contacto?nombre=Ana+Ruiz&celular=3001234567&correo=ana%40correo.co&mensaje=hola&q=tenis');
        document.body.innerHTML = '<form><input name="nombre" value="Ana Ruiz"><input name="celular" value="3001234567"><textarea>Mi dirección es Calle 1</textarea><select><option selected>Norte</option></select><button>Enviar</button></form>';
        await bootWeb();
        await wait(50);
        for (const el of document.querySelectorAll('input,textarea,select,button')) {
            for (const n of ['focus', 'input', 'change', 'click', 'blur']) el.dispatchEvent(new Event(n, { bubbles: true }));
        }
        document.querySelector('form')?.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        go('/gracias?email=ana%40correo.co&nombre=Ana', paint('Gracias'));
        await wait(31_000);
        const all = JSON.stringify(sent);
        for (const secret of ['Ana', 'Ruiz', '3001234567', 'correo', 'Calle', 'Norte', 'hola']) expect(all).not.toContain(secret);
        expect((sent[0]?.context['page'] as { url: string }).url).toBe('https://mitienda.com/contacto?q=tenis');
    });
});
