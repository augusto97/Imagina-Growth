import { beforeEach, describe, expect, it, vi } from 'vitest';
import { setUrl } from '../helpers';
import { BASE, fakeTracker, hubFetch, overlay, tick, tracked } from '../whelpers';
import { resetWeb } from './helpers';

/* Los widgets en una web que cambia de página sin recargar (0.95.0): siguen sus reglas en la nueva, como si hubiera cargado de cero. */

const W = window as unknown as Record<string, unknown>;
type Rt = { turn: (data?: unknown, type?: string) => void; started?: boolean };
const rt = (): Rt => W['__igrW'] as Rt;
const hosts = (kind: string): NodeListOf<HTMLElement> => document.querySelectorAll('[data-igr-w="' + kind + '"]');
const views = (pushed: unknown[][]): unknown[] => pushed.filter((c) => c[1] === 'widget.shown').map((c) => (c[2] as { widget_id: string }).widget_id);

async function boot(data: Record<string, unknown> | null, page: Record<string, unknown> = { type: 'home' }, config: Record<string, unknown> = {}): Promise<void> {
    W['igrPage'] = page;
    W['igrConfig'] = { siteId: 'st_1', platform: 'web', widgetsUrl: BASE + 'widgets.json', widgetsJs: 'https://hub.test/p/js/abc/igr-widgets.js', currency: 'COP', ...config };
    if (data) W['__igrWidgets'] = data;
    await import('../../widgets/capture');
    await import('../../widgets/wa');
    await import('../../widgets/chat');
    await import('../../widgets/runtime');
    await tick(10);
}

/** La web ya está en la página nueva y llegó su `widgets.json`, como lo hace el tracker. */
async function move(path: string, page: Record<string, unknown>, data?: unknown): Promise<void> {
    history.pushState({ router: 1 }, '', path);
    W['igrPage'] = page;
    rt().turn(data, String(page['type']));
    await tick(10);
}

const bar = { id: 'wg_bar', kind: 'bar', slot: null, content: { title: 'Envío hoy' }, targeting: { pages: { include: ['/', '/tienda/*'] } } };
const popup = { id: 'wg_pop', kind: 'popup', slot: null, content: { title: 'Bienvenida', fields: [{ key: 'email', label: 'Correo', type: 'email' }] }, targeting: { trigger: { type: 'immediate' } } };
const wa = { id: 'wg_wa', kind: 'wa_widget', slot: null, content: { title: 'Escríbenos' }, wa: { number: '573001234567', text: 'Hola', product: '¿Está disponible {producto}?' } };
const chat = { id: 'wg_chat', kind: 'web_chat', slot: null, content: { title: 'Chatea con nosotros', greeting: 'Hola' }, design: {}, chat: { agent_name: 'Sofía' } };

beforeEach(() => {
    resetWeb();
    vi.resetModules();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    setUrl('https://tienda.co/');
    document.documentElement.removeAttribute('style');
    hubFetch({ '/chat/messages': () => [200, { messages: [], cursor: null, poll_ms: 60000 }] });
});

describe('una página nueva sin recargar', () => {
    it('el que deja de valer se va, el que vale aparece y el que sigue cuenta otra vista', async () => {
        const pushed = fakeTracker(true);
        const two = { ...bar, id: 'wg_two', content: { title: 'Agenda tu cita' }, design: { position: 'bottom' }, targeting: { pages: { include: ['/servicios'] } } };
        await boot({ widgets: [bar, two] });
        expect(hosts('bar')).toHaveLength(1);
        expect(document.documentElement.style.marginTop).not.toBe('');

        await move('/tienda/ropa', { type: 'category' });
        expect(hosts('bar')).toHaveLength(1);
        expect(views(pushed)).toEqual(['wg_bar', 'wg_bar']);

        await move('/servicios', { type: 'other' });
        expect(hosts('bar')).toHaveLength(1);
        expect(overlay('bar').textContent).toContain('Agenda tu cita');
        expect(document.documentElement.style.marginTop).toBe(''); // la de arriba devolvió la página a su sitio
        expect(views(pushed)).toEqual(['wg_bar', 'wg_bar', 'wg_two']);
        // Irse de la página no es cerrarlo.
        expect(tracked(pushed)).not.toContain('widget.closed');

        await move('/', { type: 'home' });
        expect(overlay('bar').textContent).toContain('Envío hoy');
    });

    it('usa lo que trae `widgets.json` de la página nueva y, si no llegó, lo que había', async () => {
        fakeTracker(true);
        await boot({ widgets: [bar] });
        await move('/tienda/a', { type: 'category' }, { widgets: [wa] });
        expect(hosts('bar')).toHaveLength(0);
        expect(hosts('wa')).toHaveLength(1);
        await move('/tienda/b', { type: 'category' }, null);
        expect(hosts('wa')).toHaveLength(1);
    });

    it('el que se cerró no vuelve, y el que estaba por salir en la anterior no sale aquí', async () => {
        const pushed = fakeTracker(true);
        const late = { ...popup, id: 'wg_late', targeting: { trigger: { type: 'time', value: 0.05 }, pages: { include: ['/'] } } };
        await boot({ widgets: [bar, late] });
        (overlay('bar').querySelector('.x') as HTMLElement).click();
        await move('/tienda/ropa', { type: 'category' });
        await tick(80);
        expect(hosts('bar')).toHaveLength(0);
        expect(hosts('popup')).toHaveLength(0);
        expect(views(pushed)).toEqual(['wg_bar']);
        await move('/', { type: 'home' });
        await tick(80);
        expect(hosts('popup')).toHaveLength(1);
    });

    it('un popup abierto sigue si vale en la nueva, sin otra vista; si no, deja pasar al siguiente', async () => {
        const pushed = fakeTracker(true);
        const only = { ...popup, targeting: { trigger: { type: 'immediate' }, pages: { include: ['/', '/a'] } } };
        const other = { ...popup, id: 'wg_other', content: { title: 'Otro' }, targeting: { trigger: { type: 'immediate' }, pages: { include: ['/b'] } } };
        await boot({ widgets: [only, other] });
        const input = overlay('popup').querySelector('input') as HTMLInputElement;
        input.value = 'ana@';
        await move('/a', { type: 'other' });
        expect((overlay('popup').querySelector('input') as HTMLInputElement).value).toBe('ana@');
        await move('/b', { type: 'other' });
        expect(hosts('popup')).toHaveLength(1);
        expect(overlay('popup').textContent).toContain('Otro');
        expect(views(pushed)).toEqual(['wg_pop', 'wg_other']);
    });

    it('en el pago no queda nada, y al salir vuelve lo que toca', async () => {
        fakeTracker(true);
        await boot({ widgets: [bar, wa, chat, popup] });
        expect(document.querySelectorAll('igr-w').length).toBeGreaterThan(3);
        history.pushState({}, '', '/checkouts/cn/1');
        rt().turn(undefined, 'checkout');
        await tick(10);
        expect(Array.from(document.querySelectorAll<HTMLElement>('igr-w')).filter((e) => e.style.display !== 'none')).toHaveLength(0);
        expect(document.documentElement.style.marginTop).toBe('');
        await move('/tienda/ropa', { type: 'category' });
        expect(hosts('chat')[0]?.style.display).toBe('');
        expect(hosts('wa')).toHaveLength(1);
        expect(hosts('bar')).toHaveLength(1);
    });

    it('llegó primero al pago: arranca en la página siguiente', async () => {
        fakeTracker(true);
        await boot({ widgets: [bar] }, { type: 'checkout' });
        expect(hosts('bar')).toHaveLength(0);
        await move('/tienda/ropa', { type: 'category' });
        expect(hosts('bar')).toHaveLength(1);
    });

    it('pinta el formulario incrustado de la página nueva, aunque la web lo ponga un poco después', async () => {
        const pushed = fakeTracker(true);
        const form = { ...popup, id: 'wg_form', kind: 'embedded_form', slot: 'form', content: { ...popup.content, title: 'Cotiza' }, targeting: {} };
        await boot({ widgets: [form] });
        await move('/contacto', { type: 'other' });
        const put = (): HTMLElement => {
            const d = document.createElement('div');
            d.setAttribute('data-igr-slot', 'form');
            d.setAttribute('data-igr-ctx', '{"widgetId":"wg_form"}');
            document.body.append(d);
            return d;
        };
        const slot = put();
        await tick(700);
        expect(slot.shadowRoot?.textContent).toContain('Cotiza');
        expect(views(pushed)).toEqual(['wg_form']);
        // Una web que guarda la página y la vuelve a poner copia nuestra marca, pero no lo que pintamos.
        const copy = slot.cloneNode(true) as HTMLElement;
        slot.replaceWith(copy);
        await move('/contacto', { type: 'other' });
        expect(copy.shadowRoot?.textContent).toContain('Cotiza');
    });

    it('la web cambió todo el cuerpo de la página: lo que sigue vuelve a su sitio con lo que tenía', async () => {
        fakeTracker(true);
        await boot({ widgets: [chat, wa] });
        const ta = overlay('chat').querySelector('textarea') as HTMLTextAreaElement;
        ta.value = 'Quiero saber si';
        const body = document.createElement('body');
        document.body.replaceWith(body);
        await move('/otra', { type: 'other' });
        expect((overlay('chat').querySelector('textarea') as HTMLTextAreaElement).value).toBe('Quiero saber si');
        expect(hosts('wa')).toHaveLength(1);
    });

    it('el botón de un quiz no se repite', async () => {
        fakeTracker(true);
        const quiz = { id: 'wg_quiz', kind: 'quiz', slot: null, content: { teaser: 'Encuentra el tuyo' }, targeting: { trigger: { type: 'click' } } };
        await boot({ widgets: [quiz] });
        await move('/a', { type: 'other' });
        await move('/b', { type: 'other' });
        expect(hosts('launcher')).toHaveLength(1);
    });

    it('un paquete que llegó tarde no pinta lo de la página de antes', async () => {
        const pushed = fakeTracker(true);
        const scripts: HTMLScriptElement[] = [];
        vi.spyOn(document.head, 'appendChild').mockImplementation(((el: HTMLScriptElement) => (scripts.push(el), el)) as typeof document.head.appendChild);
        const wheel = { ...popup, id: 'wg_wheel', kind: 'spin_wheel', targeting: { trigger: { type: 'immediate' }, pages: { include: ['/'] } } };
        await boot({ widgets: [wheel, { ...popup, targeting: { ...popup.targeting, pages: { include: ['/a'] } } }] });
        const s = scripts.find((e) => e.src.includes('igr-w-wheel'));
        expect(s?.src).toBe('https://hub.test/p/js/abc/igr-w-wheel.js');
        await move('/a', { type: 'other' });
        const paint = vi.fn();
        (W['__igrW'] as { r: Record<string, unknown> }).r['spin_wheel'] = paint;
        s?.dispatchEvent(new Event('load'));
        await tick(10);
        expect(paint).not.toHaveBeenCalled();
        expect(views(pushed)).toEqual(['wg_pop']);
        // Y de vuelta en una donde sí sale, sale una vez.
        await move('/', { type: 'home' });
        expect(paint).toHaveBeenCalledTimes(1);
    });
});

describe('WhatsApp y el chat al cambiar de página', () => {
    it('el botón de WhatsApp pregunta por el producto que se está viendo', async () => {
        fakeTracker(true);
        await boot({ widgets: [wa] }, { type: 'product', product: { id: '1', name: 'Taza azul' } });
        const text = (): string | null => new URL((overlay('wa').querySelector('a') as HTMLAnchorElement).href).searchParams.get('text');
        expect(text()).toContain('Taza azul');
        await move('/p/2', { type: 'product', product: { id: '2', name: 'Plato hondo' } });
        expect(text()).toContain('Plato hondo');
        await move('/', { type: 'home' });
        expect(text()).toBe('Hola');
    });

    it('el chat abierto sigue abierto, con lo escrito, y dice en qué página está', async () => {
        const calls = hubFetch({ '/chat/messages': () => [200, { messages: [], cursor: 'c1', poll_ms: 60000 }] });
        fakeTracker(true);
        localStorage.setItem('igr_chat:st_1', JSON.stringify({ token: 'tk_1', cursor: 'c1', unread: 0 }));
        await boot({ widgets: [chat] });
        const root = overlay('chat');
        (root.querySelector('.b') as HTMLElement).click();
        const ta = root.querySelector('textarea') as HTMLTextAreaElement;
        ta.value = '¿Lo tienen en';
        await move('/p/2', { type: 'product', product: { id: '2', name: 'Plato hondo' } });
        expect(overlay('chat')).toBe(root);
        expect((root.querySelector('.p') as HTMLElement).hidden).toBe(false);
        expect(ta.value).toBe('¿Lo tienen en');
        expect(calls.filter((c) => c.url.pathname.endsWith('/chat/messages')).pop()?.url.searchParams.get('page_url')).toBe('https://tienda.co/p/2');
        // En el pago se esconde, deja de consultar y no estorba; al volver, sigue donde iba.
        const n = calls.length;
        history.pushState({}, '', '/checkout');
        rt().turn(undefined, 'checkout');
        await tick(10);
        expect(calls).toHaveLength(n);
        expect(root.querySelector('.on')).toBeNull();
        await move('/', { type: 'home' });
        expect((root.querySelector('.p') as HTMLElement).hidden).toBe(false);
        expect(root.querySelector('.on')).not.toBeNull();
        expect(ta.value).toBe('¿Lo tienen en');
    });

    it('la invitación del chat sale en la página que toca, una vez por visita', async () => {
        fakeTracker(true);
        document.cookie = '_igr_aid=c3b0f4a2-1111-4b2b-9d3e-aaaaaaaaaaaa; Path=/';
        const inviting = { ...chat, content: { ...chat.content, proactive: { enabled: true, delay: 0.02, page_types: ['product'], text: '¿Te ayudo a elegir?' } } };
        await boot({ widgets: [inviting] });
        await tick(40);
        expect(overlay('chat').querySelector('.t')).toBeNull();
        await move('/p/1', { type: 'product' });
        await tick(40);
        expect(overlay('chat').querySelector('.t')?.textContent).toContain('¿Te ayudo a elegir?');
        (overlay('chat').querySelector('.t .x, .t button:last-child') as HTMLElement).click();
        await move('/p/2', { type: 'product' });
        await tick(40);
        expect(overlay('chat').querySelector('.t')).toBeNull();
    });

    it('los mensajes sin leer no le cambian el título a la página nueva', async () => {
        fakeTracker(true);
        localStorage.setItem('igr_chat:st_1', JSON.stringify({ token: 'tk_1', cursor: 'c1', unread: 2 }));
        document.title = 'Inicio';
        await boot({ widgets: [chat] });
        expect(document.title).toBe('(2) Inicio');
        document.title = 'Plato hondo';
        await move('/p/2', { type: 'product' });
        expect(document.title).toBe('(2) Plato hondo');
        (overlay('chat').querySelector('.b') as HTMLElement).click();
        expect(document.title).toBe('Plato hondo');
    });

    it('abrir el chat desde la página de ayuda no borra lo que guardó el router de la web', async () => {
        fakeTracker(true);
        history.replaceState({ router: 7 }, '', '/#igr-chat');
        await boot({ widgets: [chat] });
        expect((overlay('chat').querySelector('.p') as HTMLElement).hidden).toBe(false);
        expect(location.hash).toBe('');
        expect(history.state).toEqual({ router: 7 });
    });
});

describe('antes de aceptar no se guarda nada', () => {
    it('ver un aviso o el chat no escribe en el navegador; cerrarlo sí, para no repetirlo', async () => {
        fakeTracker(false);
        const inviting = { ...chat, content: { ...chat.content, proactive: { enabled: true, delay: 0, page_types: ['home'], text: '¿Te ayudo?' } }, design: { auto_open: { mode: 'load' } } };
        await boot({ widgets: [bar, wa, popup, inviting] });
        await tick(40);
        expect(hosts('popup')).toHaveLength(1);
        expect([localStorage.length, sessionStorage.length, document.cookie]).toEqual([0, 0, '']);
        // Tampoco se le insiste: sin poder recordar que ya lo vio, saldría en cada página.
        expect(overlay('chat').querySelector('.t')).toBeNull();
        expect(overlay('chat').querySelector('.on')).toBeNull();
        await move('/tienda/a', { type: 'category' });
        expect(sessionStorage.length).toBe(0);

        (overlay('popup').querySelector('.x') as HTMLElement).click();
        expect(JSON.parse(sessionStorage.getItem('_igr_wf') ?? '{}')['wg_pop'].c).toBeGreaterThan(0);
        expect(localStorage.length).toBe(0);
        await move('/tienda/b', { type: 'category' });
        expect(hosts('popup')).toHaveLength(0);
    });

    it('lo que se manda sin permiso solo dice de qué página es, también si viene en la consulta', async () => {
        const calls = hubFetch({ '/submit': () => [200, { ok: true }] });
        fakeTracker(false);
        history.replaceState({}, '', '/producto.php?id=88&utm_source=ig&fbclid=abc&correo=ana%40x.co');
        await boot({ widgets: [popup] });
        const root = overlay('popup');
        (root.querySelector('input') as HTMLInputElement).value = 'ana@tienda.co';
        root.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        await tick(20);
        expect(calls.find((c) => c.url.pathname.endsWith('/submit'))?.body?.['page_url']).toBe('https://tienda.co/producto.php?id=88');
    });
});
