import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { BASE, ctx, fakeTracker, hubFetch, overlay, renderer, tracked } from './whelpers';
import type { WidgetCfg } from '../widgets/lib/types';

/* Chat de la web (igr-w-chat.js, docs/diseno/chat-web.md §6 «Navegador») contra un hub simulado con fetch. */

const W = window as unknown as Record<string, unknown>;
const KEY = 'igr_chat:st_1';

const chatCfg: WidgetCfg = {
    id: 'wg_chat',
    kind: 'web_chat',
    slot: null,
    content: {
        title: 'Chatea con nosotros',
        subtitle: 'Respondemos al instante',
        greeting: '¡Hola! ¿En qué te ayudo?',
        placeholder: 'Escribe tu mensaje…',
        whatsapp: true,
        proactive: { enabled: true, delay: 5, page_types: ['product', 'cart'], text: '¿Te ayudo a elegir?' },
    },
    design: { color: '#4f46e5', position: 'right' },
    chat: {
        agent_name: 'Sofía',
        whatsapp_number: '573001234567',
        privacy_url: 'https://tienda.co/privacidad',
        consent: { email: { label: 'Quiero recibir novedades por correo.', version: 'v1' }, whatsapp: { label: 'Quiero recibir mensajes por WhatsApp.', version: 'v2' } },
    },
};

let hidden = false;

async function mount(cfg: WidgetCfg = chatCfg, page = 'home', extra: Record<string, unknown> = {}): Promise<ShadowRoot> {
    W['igrPage'] = { type: page };
    const x = await ctx([cfg], { siteId: 'st_1', ...extra });
    await import('../widgets/chat');
    renderer('web_chat')(null, x.live(cfg), x, {});
    return overlay('chat');
}

const $ = <T extends Element = HTMLElement>(root: ShadowRoot, sel: string): T => root.querySelector(sel) as T;
const gets = (calls: { url: URL; body: unknown }[]) => calls.filter((c) => c.body === null && c.url.pathname.endsWith('/chat/messages'));
const posts = (calls: { url: URL; body: unknown }[]) => calls.filter((c) => c.body !== null);
const stored = (): Record<string, unknown> => JSON.parse(localStorage.getItem(KEY) ?? '{}') as Record<string, unknown>;

function type(root: ShadowRoot, text: string): void {
    const ta = $<HTMLTextAreaElement>(root, 'textarea');
    ta.value = text;
    $(root, 'form.w').dispatchEvent(new Event('submit', { cancelable: true }));
}

function setHidden(v: boolean): void {
    hidden = v;
    document.dispatchEvent(new Event('visibilitychange'));
}

const poll = (messages: unknown[], cursor: string, more: Record<string, unknown> = {}) => [200, { messages, cursor, typing: false, status: 'open', agent: { name: 'Sofía', kind: 'ai' }, poll_ms: 4000, ...more }] as [number, unknown];

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    setUrl('https://tienda.co/');
    hidden = false;
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => hidden });
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
});

afterEach(() => {
    vi.useRealTimers();
});

describe('chat de la web', () => {
    it('burbuja accesible: abre el panel con el saludo, enfoca la caja, Esc cierra y devuelve el foco', async () => {
        const pushed = fakeTracker(true);
        const calls = hubFetch({});
        const root = await mount();
        const bubble = $<HTMLButtonElement>(root, 'button.b');
        expect(bubble.getAttribute('aria-label')).toBe('Chatea con nosotros');
        expect(bubble.getAttribute('aria-expanded')).toBe('false');
        expect($(root, '.p').hidden).toBe(true);

        bubble.click();
        const panel = $(root, '.p');
        expect(panel.hidden).toBe(false);
        expect(panel.getAttribute('role')).toBe('dialog');
        expect(bubble.getAttribute('aria-expanded')).toBe('true');
        expect($(root, '.hd h2').textContent).toBe('Sofía');
        expect($(root, '.hd p').textContent).toBe('Respondemos al instante');
        expect($(root, '.ls').getAttribute('aria-live')).toBe('polite');
        expect($(root, '.ls .m').textContent).toBe('¡Hola! ¿En qué te ayudo?');
        expect(root.activeElement).toBe($(root, 'textarea'));
        expect($<HTMLAnchorElement>(root, '.ft a').href).toBe('https://tienda.co/privacidad');
        // Abrir cuenta como clic una vez por página (cta.clicked personalizado, sin cambiar el contrato).
        bubble.click();
        bubble.click();
        expect(pushed.filter((c) => c[1] === 'cta.clicked').map((c) => c[2])).toEqual([{ kind: 'custom', target: 'web_chat_open', label: 'Chatea con nosotros' }]);

        $(root, '.p').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, composed: true }));
        expect($(root, '.p').hidden).toBe(true);
        expect(root.activeElement).toBe(bubble);
        // Sin conversación no se consulta nada, ni con el chat abierto.
        await vi.advanceTimersByTimeAsync(60_000);
        expect(calls).toHaveLength(0);
    });

    it('envía con el contrato de §4.2 y consulta al ritmo de poll_ms', async () => {
        fakeTracker(true);
        document.cookie = '_igr_aid=aid-12345678; Path=/';
        let n = 0;
        const calls = hubFetch({
            '/chat/messages': (_u, b) =>
                b
                    ? [201, { chat_token: 'tok_1', message: { id: 'msg_1', from: 'visitor', text: b['text'], at: '2026-12-06T15:00:00Z', client_id: b['client_id'] }, cursor: 'msg_1' }]
                    : n++ === 0
                      ? poll([{ id: 'msg_2', from: 'agent', name: 'Sofía', text: 'Sí, enviamos a Cali en 2 días.', at: '2026-12-06T15:00:05Z' }], 'msg_2', { poll_ms: 4000 })
                      : poll([], 'msg_2', { poll_ms: 4000 }),
        });
        const root = await mount();
        $<HTMLButtonElement>(root, 'button.b').click();
        type(root, '  Hola, ¿tienen envío a Cali?  ');
        await vi.advanceTimersByTimeAsync(0);
        expect(posts(calls)).toHaveLength(1);
        const sent = posts(calls)[0];
        expect(sent?.url.href).toBe(BASE + 'chat/messages');
        expect(sent?.body).toEqual({
            aid: 'aid-12345678',
            widget_id: 'wg_chat',
            chat_token: null,
            user_token: null,
            client_id: expect.stringMatching(/^[0-9a-f-]{36}$/) as unknown,
            text: 'Hola, ¿tienen envío a Cali?',
            page: { url: 'https://tienda.co/', title: document.title, type: 'home', product_id: null },
        });
        expect(stored()).toEqual({ token: 'tok_1', cursor: 'msg_1', unread: 0 });

        // Primera consulta al segundo, con el token, el cursor y `seen` porque el chat está abierto y visible.
        await vi.advanceTimersByTimeAsync(1000);
        expect(gets(calls)).toHaveLength(1);
        const q = gets(calls)[0]?.url.searchParams;
        expect([q?.get('t'), q?.get('after'), q?.get('seen')]).toEqual(['tok_1', 'msg_1', '1']);
        expect(Array.from(root.querySelectorAll('.ls .m')).map((e) => e.textContent)).toEqual(['¡Hola! ¿En qué te ayudo?', 'Hola, ¿tienen envío a Cali?', 'Sí, enviamos a Cali en 2 días.']);
        expect(stored()).toMatchObject({ cursor: 'msg_2', unread: 0 });

        // La siguiente, a los 4 s que pidió el hub.
        await vi.advanceTimersByTimeAsync(3990);
        expect(gets(calls)).toHaveLength(1);
        await vi.advanceTimersByTimeAsync(20);
        expect(gets(calls)).toHaveLength(2);
        expect(gets(calls)[1]?.url.searchParams.get('after')).toBe('msg_2');
    });

    it('con la pestaña oculta no consulta y al volver sigue donde iba', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_2', unread: 0 }));
        const calls = hubFetch({ '/chat/messages': () => poll([], 'msg_2', { poll_ms: 3000 }) });
        await mount();
        await vi.advanceTimersByTimeAsync(0);
        // Al cargar con una conversación: los últimos mensajes (sin `after`) para los no leídos.
        expect(gets(calls)).toHaveLength(1);
        expect(gets(calls)[0]?.url.searchParams.get('after')).toBeNull();
        expect(gets(calls)[0]?.url.searchParams.get('seen')).toBeNull();
        // La página en la que sigue el visitante (de otro origen, el Referer solo trae el dominio).
        expect(gets(calls)[0]?.url.searchParams.get('page_url')).toBe(location.origin + location.pathname);

        setHidden(true);
        await vi.advanceTimersByTimeAsync(30_000);
        expect(gets(calls)).toHaveLength(1);

        setHidden(false);
        await vi.advanceTimersByTimeAsync(0);
        expect(gets(calls)).toHaveLength(2);
        expect(gets(calls)[1]?.url.searchParams.get('after')).toBe('msg_2');
    });

    it('cuenta los no leídos con el chat cerrado y los marca leídos al abrir', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        const calls = hubFetch({
            '/chat/messages': () =>
                poll(
                    [
                        { id: 'msg_1', from: 'visitor', text: '¿Tienen la talla M?', at: '' },
                        { id: 'msg_2', from: 'agent', name: 'Sofía', text: 'Sí, la tenemos.', at: '' },
                    ],
                    'msg_2',
                    { poll_ms: 30000 },
                ),
        });
        const root = await mount();
        await vi.advanceTimersByTimeAsync(0);
        const bubble = $<HTMLButtonElement>(root, 'button.b');
        expect($(root, '.n').hidden).toBe(false);
        expect($(root, '.n').textContent).toBe('1');
        expect(bubble.getAttribute('aria-label')).toBe('Chatea con nosotros, 1 mensaje nuevo');
        expect(stored()).toMatchObject({ unread: 1, cursor: 'msg_2' });

        bubble.click();
        await vi.advanceTimersByTimeAsync(0);
        expect($(root, '.n').hidden).toBe(true);
        expect(stored()).toMatchObject({ unread: 0 });
        expect(gets(calls).at(-1)?.url.searchParams.get('seen')).toBe('1');
        // El historial no se repite.
        expect(Array.from(root.querySelectorAll('.ls .m')).map((e) => e.textContent)).toEqual(['¡Hola! ¿En qué te ayudo?', '¿Tienen la talla M?', 'Sí, la tenemos.']);
    });

    it('tras un error de red reintenta con el mismo client_id', async () => {
        fakeTracker(true);
        const bodies: Record<string, unknown>[] = [];
        vi.stubGlobal(
            'fetch',
            vi.fn((input: string, init?: RequestInit) => {
                if (!init?.body) return Promise.resolve(new Response(JSON.stringify({ messages: [], cursor: 'msg_1', poll_ms: 8000, agent: { name: 'Sofía', kind: 'ai' } }), { status: 200 }));
                bodies.push(JSON.parse(String(init.body)) as Record<string, unknown>);
                expect(String(input)).toBe(BASE + 'chat/messages');
                return bodies.length === 1 ? Promise.reject(new TypeError('Failed to fetch')) : Promise.resolve(new Response(JSON.stringify({ chat_token: 'tok_1', message: { id: 'msg_1' }, cursor: 'msg_1' }), { status: 201 }));
            }),
        );
        const root = await mount();
        $<HTMLButtonElement>(root, 'button.b').click();
        type(root, 'Hola');
        await vi.advanceTimersByTimeAsync(0);
        const retry = $<HTMLButtonElement>(root, 'button.r');
        expect(retry.textContent).toBe('No se envió. Toca para reintentar');
        expect($(root, '.m.v').className).toContain('f');

        retry.click();
        await vi.advanceTimersByTimeAsync(0);
        expect(bodies).toHaveLength(2);
        expect(bodies[1]?.['client_id']).toBe(bodies[0]?.['client_id']);
        expect(root.querySelector('button.r')).toBeNull();
        expect(root.querySelectorAll('.m.v')).toHaveLength(1);
        expect(stored()).toMatchObject({ token: 'tok_1' });
    });

    it('un 401 al consultar empieza un chat nuevo; al enviar, reenvía el mensaje sin el token', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_viejo', cursor: 'msg_9', unread: 2 }));
        const calls = hubFetch({ '/chat/messages': () => [401, { error: 'chat_expired' }] });
        const root = await mount();
        await vi.advanceTimersByTimeAsync(0);
        expect(stored()).toEqual({ token: null, cursor: null, unread: 0 });
        expect($(root, '.n').hidden).toBe(true);
        await vi.advanceTimersByTimeAsync(60_000);
        expect(gets(calls)).toHaveLength(1);

        // Envío con un token que el hub ya no reconoce: el mismo mensaje inicia la conversación nueva.
        vi.resetModules();
        reset();
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_viejo', cursor: 'msg_9', unread: 0 }));
        const again = hubFetch({
            '/chat/messages': (_u, b) => (b ? (b['chat_token'] ? [401, { error: 'chat_expired' }] : [201, { chat_token: 'tok_nuevo', message: { id: 'msg_1' }, cursor: 'msg_1' }]) : poll([], 'msg_9')),
        });
        const root2 = await mount();
        await vi.advanceTimersByTimeAsync(0);
        $<HTMLButtonElement>(root2, 'button.b').click();
        type(root2, '¿Siguen abiertos?');
        await vi.advanceTimersByTimeAsync(0);
        const sent = posts(again);
        expect(sent.map((c) => (c.body as Record<string, unknown>)['chat_token'])).toEqual(['tok_viejo', null]);
        expect((sent[1]?.body as Record<string, unknown>)['client_id']).toBe((sent[0]?.body as Record<string, unknown>)['client_id']);
        expect(stored()).toMatchObject({ token: 'tok_nuevo', cursor: 'msg_1' });
        expect(Array.from(root2.querySelectorAll('.ls .m')).map((e) => e.textContent)).toEqual(['¡Hola! ¿En qué te ayudo?', '¿Siguen abiertos?']);
    });

    it('el texto nunca se pinta como HTML: negrita, cursiva y enlaces http(s) con nodos', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: null, unread: 0 }));
        hubFetch({
            '/chat/messages': () =>
                poll([{ id: 'msg_1', from: 'agent', name: 'Sofía', text: '<img src=x onerror="alert(1)"> Cuesta *$150.000* y es _nuevo_. Mira https://tienda.co/p?a=1. javascript:alert(1)', at: '' }], 'msg_1'),
        });
        const root = await mount();
        await vi.advanceTimersByTimeAsync(0);
        const m = root.querySelectorAll('.ls .m')[1] as HTMLElement;
        expect(m.querySelector('img')).toBeNull();
        expect(m.textContent).toBe('<img src=x onerror="alert(1)"> Cuesta $150.000 y es nuevo. Mira https://tienda.co/p?a=1. javascript:alert(1)');
        expect(m.querySelector('strong')?.textContent).toBe('$150.000');
        expect(m.querySelector('em')?.textContent).toBe('nuevo');
        const links = Array.from(m.querySelectorAll('a'));
        expect(links.map((a) => a.getAttribute('href'))).toEqual(['https://tienda.co/p?a=1']);
        expect(links[0]?.getAttribute('rel')).toContain('noopener');
    });

    it('«🔊 Escuchar» solo en las respuestas con audio: no suena sola y usa un solo Audio con el token del chat', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok/1', cursor: null, unread: 0 }));
        hubFetch({
            '/chat/messages': () =>
                poll(
                    [
                        { id: 'msg_1', from: 'visitor', text: '¿Cuánto cuesta?', at: '' },
                        { id: 'msg_2', from: 'agent', name: 'Sofía', text: 'Cuesta $85.000.', at: '', audio: true },
                        { id: 'msg_3', from: 'person', name: 'Ana', text: 'Te lo confirmo.', at: '' },
                        { id: 'msg_4', from: 'agent', name: 'Sofía', text: 'Llega mañana.', at: '', audio: true },
                    ],
                    'msg_4',
                ),
        });
        const made: { src: string; played: number }[] = [];
        vi.stubGlobal(
            'Audio',
            vi.fn(function (this: { src: string; played: number; play: () => Promise<void> }) {
                const a = { src: '', played: 0, play: () => ((a.played += 1), Promise.resolve()) };
                made.push(a);
                return a;
            }),
        );
        const root = await mount();
        await vi.advanceTimersByTimeAsync(0);
        const buttons = Array.from(root.querySelectorAll<HTMLButtonElement>('.ls .m button'));
        expect(buttons.map((b) => b.textContent)).toEqual(['🔊 Escuchar', '🔊 Escuchar']);
        expect(buttons.every((b) => b.type === 'button')).toBe(true);
        // Nada suena hasta que el visitante toca.
        expect(made).toHaveLength(0);

        buttons[0]?.click();
        buttons[1]?.click();
        expect(made).toHaveLength(1);
        expect(made[0]?.played).toBe(2);
        expect(made[0]?.src).toBe(BASE + 'chat/messages/msg_4/audio?t=tok%2F1');
    });

    it('una persona toma el chat: su nombre en la cabecera y el aviso para dejar el WhatsApp o el correo', async () => {
        fakeTracker(true);
        document.cookie = '_igr_aid=aid-12345678; Path=/';
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        const calls = hubFetch({
            '/chat/messages': () => poll([{ id: 'msg_2', from: 'person', name: 'Carlos', text: 'Hola, soy Carlos del equipo.', at: '' }], 'msg_2', { agent: { name: 'Carlos', kind: 'person' } }),
            '/chat/contact': () => [200, { ok: true }],
        });
        const root = await mount();
        await vi.advanceTimersByTimeAsync(0);
        expect($(root, '.hd h2').textContent).toBe('Carlos');
        expect($(root, '.hd p').textContent).toBe('En línea');
        expect($(root, '.ls .nm').textContent).toBe('Carlos');
        expect($(root, '.ls .sy').textContent).toContain('déjanos tu WhatsApp o correo');

        $<HTMLButtonElement>(root, 'button.b').click();
        $<HTMLButtonElement>(root, '.ft .lk').click();
        const form = $<HTMLFormElement>(root, 'form.k');
        const boxes = Array.from(form.querySelectorAll<HTMLInputElement>('input[type=checkbox]'));
        expect(boxes.map((b) => b.checked)).toEqual([false, false]);
        expect(Array.from(form.querySelectorAll('.ck span')).map((s) => s.textContent)).toEqual(['Quiero recibir mensajes por WhatsApp.', 'Quiero recibir novedades por correo.']);

        form.dispatchEvent(new Event('submit', { cancelable: true }));
        expect(form.querySelector('[role=alert]')?.textContent).toBe('Escribe tu WhatsApp o tu correo.');
        expect(calls.filter((c) => c.url.pathname.endsWith('/chat/contact'))).toHaveLength(0);

        (form.querySelector('input[name=phone]') as HTMLInputElement).value = '300 123 4567';
        (form.querySelector('input[name=c_whatsapp]') as HTMLInputElement).click();
        form.dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.advanceTimersByTimeAsync(0);
        const sent = calls.filter((c) => c.url.pathname.endsWith('/chat/contact'));
        expect(sent[0]?.url.href).toBe(BASE + 'chat/contact');
        expect(sent[0]?.body).toEqual({ chat_token: 'tok_1', aid: 'aid-12345678', name: null, email: null, phone: '300 123 4567', consents: { email: false, whatsapp: true } });
        expect(form.querySelector('[role=status]')?.textContent).toContain('¡Gracias!');
    });

    it('«Seguir por WhatsApp» lleva la referencia de atribución y envía cta.clicked con wa_ref', async () => {
        const pushed = fakeTracker(true);
        hubFetch({});
        const root = await mount(chatCfg, 'home', { waRef: { enabled: false, widgets: true, format: '{text} (ref: {token})' } });
        const a = $<HTMLAnchorElement>(root, '.hd a');
        expect(a.getAttribute('aria-label')).toBe('Seguir por WhatsApp');
        a.addEventListener('click', (e) => e.preventDefault());
        a.click();
        const url = new URL(a.href);
        expect(url.origin + url.pathname).toBe('https://wa.me/573001234567');
        const m = (url.searchParams.get('text') ?? '').match(/^Hola, vengo del chat de la web \(ref: ([A-HJ-NP-Z2-9]{5})\)$/);
        expect(m).not.toBeNull();
        expect(pushed.find((c) => c[1] === 'cta.clicked')?.[2]).toMatchObject({ kind: 'whatsapp', wa_ref: m?.[1] });
        expect(pushed.some((c) => c[0] === 'flush')).toBe(true);

        // Sin el número del negocio (o con la opción apagada) no hay botón.
        reset();
        vi.resetModules();
        fakeTracker(true);
        const root2 = await mount({ ...chatCfg, chat: { ...chatCfg.chat, whatsapp_number: null } });
        expect(root2.querySelector('.hd a')).toBeNull();
    });

    it('apertura cuando duda: una vez por sesión, solo en los tipos de página elegidos y sin llamar al hub', async () => {
        const pushed = fakeTracker(true);
        const calls = hubFetch({});
        const root = await mount(chatCfg, 'product');
        await vi.advanceTimersByTimeAsync(4900);
        expect(root.querySelector('.t')).toBeNull();
        await vi.advanceTimersByTimeAsync(200);
        const teaser = $(root, '.t');
        expect(teaser.getAttribute('role')).toBe('status');
        expect(teaser.querySelector('button')?.textContent).toBe('¿Te ayudo a elegir?');
        expect(calls).toHaveLength(0);
        expect(tracked(pushed)).toEqual([]);
        (teaser.querySelector('button') as HTMLButtonElement).click();
        expect($(root, '.p').hidden).toBe(false);
        expect(root.querySelector('.t')).toBeNull();

        // Otra página de la misma sesión: ya no sale.
        document.body.innerHTML = '';
        vi.resetModules();
        const again = await mount(chatCfg, 'product');
        await vi.advanceTimersByTimeAsync(10_000);
        expect(again.querySelector('.t')).toBeNull();

        // En una página que no es de las elegidas, nunca.
        reset();
        vi.resetModules();
        fakeTracker(true);
        const home = await mount(chatCfg, 'home');
        await vi.advanceTimersByTimeAsync(10_000);
        expect(home.querySelector('.t')).toBeNull();
    });

    it('funciona sin localStorage (modo privado estricto)', async () => {
        fakeTracker(true);
        const spy = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
            throw new Error('SecurityError');
        });
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('SecurityError');
        });
        const calls = hubFetch({ '/chat/messages': (_u, b) => (b ? [201, { chat_token: 'tok_1', message: { id: 'msg_1' }, cursor: 'msg_1' }] : poll([], 'msg_1')) });
        const root = await mount();
        $<HTMLButtonElement>(root, 'button.b').click();
        type(root, 'Hola');
        await vi.advanceTimersByTimeAsync(1000);
        expect(gets(calls)[0]?.url.searchParams.get('t')).toBe('tok_1');
        spy.mockRestore();
        vi.restoreAllMocks();
    });
});
