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
        suggestions: ['¿Qué medios de pago aceptan?', 'Quiero hablar con una persona'],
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
const texts = (root: ShadowRoot): (string | null)[] => Array.from(root.querySelectorAll('.ls .m .tx')).map((e) => e.textContent);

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
    it('burbuja accesible: abre el inicio con el saludo, las sugeridas y WhatsApp; enfoca la caja, Esc cierra y devuelve el foco', async () => {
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
        // Inicio: la cabecera alta con el título, el saludo con el nombre del agente, las preguntas sugeridas y WhatsApp.
        expect(panel.classList.contains('hm')).toBe(true);
        expect($(root, '.hd .he').textContent).toBe('Chatea con nosotros');
        expect($(root, '.ls').getAttribute('aria-live')).toBe('polite');
        expect($(root, '.ls .nm span:last-child').textContent).toBe('Sofía');
        expect(texts(root)).toEqual(['¡Hola! ¿En qué te ayudo?']);
        expect(Array.from(root.querySelectorAll('.ls .cp button')).map((b) => b.textContent)).toEqual(['¿Qué medios de pago aceptan?', 'Quiero hablar con una persona']);
        expect($(root, '.ls .kc a.wg').textContent).toBe('Seguir por WhatsApp');
        expect(root.activeElement).toBe($(root, 'textarea'));
        expect($<HTMLButtonElement>(root, 'button.sd').disabled).toBe(true);
        expect($<HTMLAnchorElement>(root, '.ft a').href).toBe('https://tienda.co/privacidad');
        // Abrir y mirar el inicio no deja nada guardado en el navegador.
        expect(localStorage.getItem(KEY)).toBeNull();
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
            v: 5,
        });
        expect(stored()).toEqual({ token: 'tok_1', cursor: 'msg_1', unread: 0 });

        // Primera consulta al segundo, con el token, el cursor y `seen` porque el chat está abierto y visible.
        await vi.advanceTimersByTimeAsync(1000);
        expect(gets(calls)).toHaveLength(1);
        const q = gets(calls)[0]?.url.searchParams;
        // `v`: las opciones aparte del texto, las tarjetas (chat-web.md §7.3), las fotos y los PDF del negocio en `media`
        // (`v=3`), la conexión abierta (0.72.0) y, con `v=5`, lo que hay que comprobar (0.90.0); sin él, el hub manda el texto como
        // antes (con el enlace del archivo dentro).
        expect([q?.get('t'), q?.get('after'), q?.get('seen'), q?.get('v')]).toEqual(['tok_1', 'msg_1', '1', '5']);
        expect(texts(root)).toEqual(['¡Hola! ¿En qué te ayudo?', 'Hola, ¿tienen envío a Cali?', 'Sí, enviamos a Cali en 2 días.']);
        // Ya no es el inicio: sin sugeridas ni la tarjeta de WhatsApp, y la hora en cada mensaje.
        expect($(root, '.p').classList.contains('hm')).toBe(false);
        expect(root.querySelector('.ls .cp')).toBeNull();
        expect(root.querySelector('.ls .kc')).toBeNull();
        expect($(root, '.ls .m:last-of-type time').getAttribute('datetime')).toBe('2026-12-06T15:00:05Z');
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
        document.title = 'Tienda';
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
        // La vista previa de la respuesta sobre la burbuja y el número en el título de la pestaña.
        expect($(root, '.t .tt').textContent).toBe('Sí, la tenemos.');
        expect($(root, '.t .tb b').textContent).toBe('Sofía');
        expect(document.title).toBe('(1) Tienda');

        bubble.click();
        await vi.advanceTimersByTimeAsync(0);
        expect($(root, '.n').hidden).toBe(true);
        expect(root.querySelector('.t')).toBeNull();
        expect(document.title).toBe('Tienda');
        expect(stored()).toMatchObject({ unread: 0 });
        expect(gets(calls).at(-1)?.url.searchParams.get('seen')).toBe('1');
        // El título que va al hub es el de la página, sin el número.
        expect(gets(calls)[0]?.url.searchParams.get('page_title')).toBe('Tienda');
        // El historial no se repite.
        expect(texts(root)).toEqual(['¡Hola! ¿En qué te ayudo?', '¿Tienen la talla M?', 'Sí, la tenemos.']);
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

    it('«Hola» y enseguida la pregunta son una sola conversación: el segundo mensaje espera el código del chat (0.84.0, S5)', async () => {
        fakeTracker(true);
        const waiting: (() => void)[] = [];
        const bodies: Record<string, unknown>[] = [];
        vi.stubGlobal(
            'fetch',
            vi.fn((_input: string, init?: RequestInit) => {
                if (!init?.body) return Promise.resolve(new Response(JSON.stringify({ messages: [], cursor: 'msg_1', poll_ms: 8000, agent: { name: 'Sofía', kind: 'ai' } }), { status: 200 }));
                const b = JSON.parse(String(init.body)) as Record<string, unknown>;
                bodies.push(b);
                const n = bodies.length;
                return new Promise((ok) => waiting.push(() => ok(new Response(JSON.stringify({ chat_token: 'tok_1', message: { id: 'msg_' + n }, cursor: 'msg_' + n }), { status: 201 }))));
            }),
        );
        const root = await mount();
        $<HTMLButtonElement>(root, 'button.b').click();
        type(root, 'Hola');
        type(root, '¿Tienen envío a Cali?');
        type(root, '¿Y a Pasto?');
        await vi.advanceTimersByTimeAsync(0);
        // Los tres se ven en el chat, pero solo salió el primero: sin el código, cada uno abriría una conversación.
        expect(texts(root)).toEqual(['¡Hola! ¿En qué te ayudo?', 'Hola', '¿Tienen envío a Cali?', '¿Y a Pasto?']);
        expect(bodies.map((b) => b['text'])).toEqual(['Hola']);

        waiting.shift()?.();
        await vi.advanceTimersByTimeAsync(0);
        expect(bodies.map((b) => [b['text'], b['chat_token']])).toEqual([
            ['Hola', null],
            ['¿Tienen envío a Cali?', 'tok_1'],
        ]);
        // Y en el orden en que los escribió.
        waiting.shift()?.();
        await vi.advanceTimersByTimeAsync(0);
        expect(bodies.map((b) => b['text'])).toEqual(['Hola', '¿Tienen envío a Cali?', '¿Y a Pasto?']);
        expect(stored()).toMatchObject({ token: 'tok_1' });
    });

    it('si el primero falla, el siguiente sale igual y abre la conversación', async () => {
        fakeTracker(true);
        const bodies: Record<string, unknown>[] = [];
        vi.stubGlobal(
            'fetch',
            vi.fn((_input: string, init?: RequestInit) => {
                if (!init?.body) return Promise.resolve(new Response(JSON.stringify({ messages: [], cursor: 'msg_1', poll_ms: 8000 }), { status: 200 }));
                bodies.push(JSON.parse(String(init.body)) as Record<string, unknown>);
                return bodies.length === 1 ? Promise.reject(new TypeError('Failed to fetch')) : Promise.resolve(new Response(JSON.stringify({ chat_token: 'tok_1', message: { id: 'msg_1' }, cursor: 'msg_1' }), { status: 201 }));
            }),
        );
        const root = await mount();
        $<HTMLButtonElement>(root, 'button.b').click();
        type(root, 'Hola');
        type(root, '¿Tienen envío a Cali?');
        await vi.advanceTimersByTimeAsync(0);
        expect(bodies.map((b) => [b['text'], b['chat_token']])).toEqual([
            ['Hola', null],
            ['¿Tienen envío a Cali?', null],
        ]);
        expect(root.querySelectorAll('button.r')).toHaveLength(1);
        // El que falló se reintenta dentro de la misma conversación.
        $<HTMLButtonElement>(root, 'button.r').click();
        await vi.advanceTimersByTimeAsync(0);
        expect(bodies[2]).toMatchObject({ text: 'Hola', chat_token: 'tok_1', client_id: bodies[0]?.['client_id'] });
    });

    it('con muchas personas en la misma red: confirma con un toque que es una persona y sigue, o se va a WhatsApp (0.84.0, S17)', async () => {
        fakeTracker(true);
        const calls = hubFetch({
            '/chat/messages': (_u, b) => (!b ? poll([], 'msg_1') : b['human'] ? [201, { chat_token: 'tok_1', message: { id: 'msg_1' }, cursor: 'msg_1' }] : [429, { error: 'rate_limited', message: 'Espera un momento.', retry_after: 3600, verify: 'sello.123' }]),
        });
        const root = await mount();
        $<HTMLButtonElement>(root, 'button.b').click();
        type(root, 'Hola, ¿tienen envío a Cali?');
        await vi.advanceTimersByTimeAsync(0);
        const ask = $<HTMLButtonElement>(root, 'button.r');
        expect(ask.textContent).toBe('Toca para confirmar que eres una persona');
        // Todavía no hay conversación: WhatsApp a la vista, una sola vez.
        expect(Array.from(root.querySelectorAll('.ls a.wg')).map((a) => a.textContent)).toEqual(['Seguir por WhatsApp']);

        ask.click();
        await vi.advanceTimersByTimeAsync(0);
        const sent = posts(calls).map((c) => c.body as Record<string, unknown>);
        expect(sent).toHaveLength(2);
        expect(sent[0]).not.toHaveProperty('human');
        expect(sent[1]).toMatchObject({ human: 'sello.123', client_id: sent[0]?.['client_id'], text: 'Hola, ¿tienen envío a Cali?' });
        expect(root.querySelector('button.r')).toBeNull();
        expect(root.querySelector('.ls a.wg')).toBeNull();
        expect(stored()).toMatchObject({ token: 'tok_1' });
    });

    it('un tope sin confirmación pide esperar; con la conversación empezada no ofrece irse a WhatsApp', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        hubFetch({ '/chat/messages': (_u, b) => (b ? [429, { error: 'rate_limited', message: 'Espera un momento.', retry_after: 40, verify: null }] : poll([], 'msg_1')) });
        const root = await mount();
        await vi.advanceTimersByTimeAsync(0);
        $<HTMLButtonElement>(root, 'button.b').click();
        type(root, 'Hola');
        await vi.advanceTimersByTimeAsync(0);
        expect($(root, 'button.r').textContent).toBe('Espera un momento y toca para reintentar');
        expect(root.querySelector('.ls a.wg')).toBeNull();
    });

    it('en el celular el cursor se queda dentro del chat a pantalla completa; en el computador, no (0.84.0, S25)', async () => {
        fakeTracker(true);
        hubFetch({});
        let phone = true;
        vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.indexOf('max-width:600px') >= 0 && phone, addEventListener: () => undefined }));
        const root = await mount();
        $<HTMLButtonElement>(root, 'button.b').click();
        const panel = $(root, '.p');
        const first = $<HTMLButtonElement>(root, '.hd button.ib');
        const last = $<HTMLAnchorElement>(root, '.ft a');
        const tab = (shiftKey = false): boolean => {
            const e = new KeyboardEvent('keydown', { key: 'Tab', shiftKey, bubbles: true, composed: true, cancelable: true });
            (root.activeElement ?? panel).dispatchEvent(e);
            return e.defaultPrevented;
        };
        expect(panel.getAttribute('aria-modal')).toBe('true');
        last.focus();
        expect(tab()).toBe(true);
        expect(root.activeElement).toBe(first);
        expect(tab(true)).toBe(true);
        expect(root.activeElement).toBe(last);
        // En el medio, el orden natural.
        $<HTMLTextAreaElement>(root, 'textarea').focus();
        expect(tab()).toBe(false);

        phone = false;
        $<HTMLButtonElement>(root, 'button.b').click();
        $<HTMLButtonElement>(root, 'button.b').click();
        expect(panel.getAttribute('aria-modal')).toBe('false');
        last.focus();
        expect(tab()).toBe(false);
    });

    it('la hora de los mensajes propios se lee sobre el color de la marca (0.84.0, S25)', async () => {
        fakeTracker(true);
        hubFetch({});
        const root = await mount();
        const css = root.querySelector('style')?.textContent ?? '';
        // El texto de la burbuja ya se elige con 4,5:1 sobre el color: con transparencia bajaba a 4,26:1.
        expect(/\.v \.tm\{opacity:1\}/.test(css)).toBe(true);
    });

    it('un 401 al consultar empieza un chat nuevo; al enviar, reenvía el mensaje sin el token', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_viejo', cursor: 'msg_9', unread: 2 }));
        const calls = hubFetch({ '/chat/messages': () => [401, { error: 'chat_expired' }] });
        const root = await mount();
        await vi.advanceTimersByTimeAsync(0);
        expect(localStorage.getItem(KEY)).toBeNull();
        expect($(root, '.n').hidden).toBe(true);
        // De vuelta al inicio, con las sugeridas.
        expect($(root, '.p').classList.contains('hm')).toBe(true);
        expect(root.querySelector('.ls .cp')).not.toBeNull();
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
        expect(texts(root2)).toEqual(['¡Hola! ¿En qué te ayudo?', '¿Siguen abiertos?']);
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
        const m = root.querySelectorAll('.ls .m .tx')[1] as HTMLElement;
        expect(m.querySelector('img')).toBeNull();
        expect(m.textContent).toBe('<img src=x onerror="alert(1)"> Cuesta $150.000 y es nuevo. Mira https://tienda.co/p?a=1. javascript:alert(1)');
        expect(m.querySelector('strong')?.textContent).toBe('$150.000');
        expect(m.querySelector('em')?.textContent).toBe('nuevo');
        const links = Array.from(m.querySelectorAll('a'));
        expect(links.map((a) => a.getAttribute('href'))).toEqual(['https://tienda.co/p?a=1']);
        expect(links[0]?.getAttribute('rel')).toContain('noopener');
    });

    it('una persona toma el chat: su nombre en la cabecera y la tarjeta para dejar el WhatsApp o el correo', async () => {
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
        // La persona va con su inicial, no con la foto del agente.
        expect($(root, '.hd .av').textContent).toBe('C');
        expect(Array.from(root.querySelectorAll('.ls .nm span:last-child')).map((e) => e.textContent)).toEqual(['Sofía', 'Carlos']);

        // Con «handoff» (de fábrica), la tarjeta sale sola en la conversación, una vez, con las casillas sin marcar.
        const form = $<HTMLFormElement>(root, '.ls form.k');
        expect(form.querySelector('b')?.textContent).toBe('¿Seguimos por WhatsApp o correo?');
        expect(stored()).toMatchObject({ k: 1 });
        const boxes = Array.from(form.querySelectorAll<HTMLInputElement>('input[type=checkbox]'));
        expect(boxes.map((b) => b.checked)).toEqual([false, false]);
        expect(Array.from(form.querySelectorAll('.ck span')).map((s) => s.textContent)).toEqual(['Quiero recibir mensajes por WhatsApp.', 'Quiero recibir novedades por correo.']);

        form.dispatchEvent(new Event('submit', { cancelable: true }));
        expect(form.querySelector('[role=alert]')?.textContent).toBe('Escribe tu WhatsApp o tu correo.');
        expect(calls.filter((c) => c.url.pathname.endsWith('/chat/contact'))).toHaveLength(0);

        (form.querySelector('input[name=name]') as HTMLInputElement).value = 'Ana María';
        (form.querySelector('input[name=phone]') as HTMLInputElement).value = '300 123 4567';
        (form.querySelector('input[name=c_whatsapp]') as HTMLInputElement).click();
        form.dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.advanceTimersByTimeAsync(0);
        const sent = calls.filter((c) => c.url.pathname.endsWith('/chat/contact'));
        expect(sent[0]?.url.href).toBe(BASE + 'chat/contact');
        expect(sent[0]?.body).toEqual({ chat_token: 'tok_1', aid: 'aid-12345678', name: 'Ana María', email: null, phone: '300 123 4567', consents: { email: false, whatsapp: true } });
        expect(form.querySelector('[role=status]')?.textContent).toBe('¡Gracias, Ana!');
        // Ya la dejó: el menú no la vuelve a ofrecer.
        expect(Array.from(root.querySelectorAll('.mu button:not([hidden])')).map((b) => b.textContent)).not.toContain('Dejar mi WhatsApp o correo');

        // En otra página de la misma conversación no se vuelve a ofrecer sola.
        document.body.innerHTML = '';
        vi.resetModules();
        const again = await mount();
        await vi.advanceTimersByTimeAsync(0);
        expect(again.querySelector('form.k')).toBeNull();
    });

    it('cuándo ofrecer dejar el contacto: después de la primera respuesta, solo desde el menú o nunca si ya se conoce', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        const reply = poll([{ id: 'msg_2', from: 'agent', name: 'Sofía', text: 'Claro que sí.', at: '' }], 'msg_2');
        hubFetch({ '/chat/messages': () => reply });
        const early = await mount({ ...chatCfg, content: { ...chatCfg.content, contact: 'early' } });
        await vi.advanceTimersByTimeAsync(0);
        expect(early.querySelector('.ls form.k')).not.toBeNull();

        // `off`: no sale sola; desde «⋯» → «Dejar mi WhatsApp o correo», con el foco en el nombre. «Ahora no» la quita.
        reset();
        vi.resetModules();
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        hubFetch({ '/chat/messages': () => poll([{ id: 'msg_2', from: 'person', name: 'Carlos', text: 'Hola.', at: '' }], 'msg_2', { agent: { name: 'Carlos', kind: 'person' } }) });
        const off = await mount({ ...chatCfg, content: { ...chatCfg.content, contact: 'off' } });
        await vi.advanceTimersByTimeAsync(0);
        expect(off.querySelector('form.k')).toBeNull();
        $<HTMLButtonElement>(off, 'button.b').click();
        const more = $<HTMLButtonElement>(off, '.hd button[aria-label="Más opciones"]');
        more.click();
        expect(more.getAttribute('aria-expanded')).toBe('true');
        const item = Array.from(off.querySelectorAll<HTMLButtonElement>('.mu button')).find((b) => b.textContent === 'Dejar mi WhatsApp o correo');
        item?.click();
        expect($(off, '.mu').hidden).toBe(true);
        expect(off.activeElement).toBe($(off, 'form.k input[name=name]'));
        $<HTMLButtonElement>(off, 'form.k .ln').click();
        expect(off.querySelector('form.k')).toBeNull();

        // Si el hub dice que ya dejó cómo seguir la conversación, nunca se le pide.
        reset();
        vi.resetModules();
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        hubFetch({ '/chat/messages': () => poll([], 'msg_1', { agent: { name: 'Carlos', kind: 'person' }, known: true }) });
        const known = await mount();
        await vi.advanceTimersByTimeAsync(0);
        expect(known.querySelector('form.k')).toBeNull();
        expect(Array.from(known.querySelectorAll('.mu button')).find((b) => b.textContent === 'Dejar mi WhatsApp o correo')?.hasAttribute('hidden')).toBe(true);
    });

    it('«Seguir por WhatsApp» lleva la referencia de atribución y envía cta.clicked con wa_ref', async () => {
        const pushed = fakeTracker(true);
        hubFetch({});
        const root = await mount(chatCfg, 'home', { waRef: { enabled: false, widgets: true, format: '{text} (ref: {token})' } });
        const a = $<HTMLAnchorElement>(root, '.mu a');
        expect(a.textContent).toBe('Seguir por WhatsApp');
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
        expect(root2.querySelector('.mu a')).toBeNull();
        expect(root2.querySelector('.ls .kc')).toBeNull();
    });

    it('«Llamar por WhatsApp» (0.36.0) en el menú solo con el enlace del hub y WhatsApp encendido', async () => {
        fakeTracker(true);
        hubFetch({});
        const root = await mount({ ...chatCfg, chat: { ...chatCfg.chat, whatsapp_call: 'https://wa.me/call/573001234567' } });
        const call = Array.from(root.querySelectorAll<HTMLAnchorElement>('.mu a')).find((a) => a.textContent === 'Llamar por WhatsApp');
        expect(call?.getAttribute('href')).toBe('https://wa.me/call/573001234567');

        // Un enlace que no es de llamadas de WhatsApp no se pinta.
        reset();
        vi.resetModules();
        fakeTracker(true);
        const root2 = await mount({ ...chatCfg, chat: { ...chatCfg.chat, whatsapp_call: 'https://otro.co/llamar' } });
        expect(Array.from(root2.querySelectorAll('.mu a')).some((a) => a.textContent === 'Llamar por WhatsApp')).toBe(false);
    });

    it('el pie (0.91.0): la página de peticiones, quejas y reclamos que manda el hub y la política, cada una en otra pestaña', async () => {
        const foot = async (chat: WidgetCfg['chat']) => {
            reset();
            vi.resetModules();
            fakeTracker(true);
            const root = await mount({ ...chatCfg, chat: { ...chatCfg.chat, ...chat } });
            return root.querySelector('.ft') && Array.from(root.querySelectorAll<HTMLAnchorElement>('.ft a')).map((a) => [a.textContent, a.getAttribute('href'), a.target, a.rel].join(' | '));
        };
        hubFetch({});
        const cases = { cases_url: 'https://go.test/p/pk_1/pqr', cases_label: 'Peticiones, quejas y reclamos' };
        const privacy = 'Política de privacidad | https://tienda.co/privacidad | _blank | noopener';
        expect(await foot(cases)).toEqual(['Peticiones, quejas y reclamos | https://go.test/p/pk_1/pqr | _blank | noopener', privacy]);

        // Sin la página prendida, o con algo que no es un enlace, queda como siempre; sin ninguno de los dos no hay pie.
        expect(await foot({})).toEqual([privacy]);
        expect(await foot({ ...cases, cases_url: 'javascript:alert(1)' })).toEqual([privacy]);
        expect(await foot({ ...cases, privacy_url: null })).toHaveLength(1);
        expect(await foot({ privacy_url: null })).toBeNull();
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
        expect(teaser.querySelector('.tt')?.textContent).toBe('¿Te ayudo a elegir?');
        expect(teaser.querySelector('.tb b')?.textContent).toBe('Sofía');
        expect(calls).toHaveLength(0);
        expect(tracked(pushed)).toEqual([]);
        (teaser.querySelector('.tb') as HTMLButtonElement).click();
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

    it('tocar una pregunta sugerida la envía y deja el inicio', async () => {
        fakeTracker(true);
        const calls = hubFetch({ '/chat/messages': (_u, b) => (b ? [201, { chat_token: 'tok_1', message: { id: 'msg_1' }, cursor: 'msg_1' }] : poll([], 'msg_1')) });
        const root = await mount();
        $<HTMLButtonElement>(root, 'button.b').click();
        Array.from(root.querySelectorAll<HTMLButtonElement>('.ls .cp button'))[0]?.click();
        await vi.advanceTimersByTimeAsync(0);
        expect((posts(calls)[0]?.body as Record<string, unknown>)['text']).toBe('¿Qué medios de pago aceptan?');
        expect(texts(root)).toEqual(['¡Hola! ¿En qué te ayudo?', '¿Qué medios de pago aceptan?']);
        expect(root.querySelector('.ls .cp')).toBeNull();
        expect(root.querySelector('.ls .kc')).toBeNull();
        expect($(root, '.p').classList.contains('hm')).toBe(false);
    });

    it('las opciones del último mensaje se tocan: envían su título y desaparecen con la respuesta', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        let n = 0;
        const calls = hubFetch({
            '/chat/messages': (_u, b) =>
                b
                    ? [201, { chat_token: 'tok_1', message: { id: 'msg_3' }, cursor: 'msg_3' }]
                    : n++ < 2
                      ? poll([{ id: 'msg_2', from: 'agent', name: 'Sofía', text: '¿Qué talla buscas?', at: '', options: [{ n: 1, title: 'S' }, { n: 2, title: 'M' }, { n: 3, title: 'L' }] }], 'msg_2')
                      : poll([{ id: 'msg_4', from: 'agent', name: 'Sofía', text: 'Listo, la M.', at: '', options: [{ n: 1, title: 'Agregar al carrito' }] }], 'msg_4'),
        });
        const root = await mount();
        await vi.advanceTimersByTimeAsync(0);
        $<HTMLButtonElement>(root, 'button.b').click();
        await vi.advanceTimersByTimeAsync(0);
        const chips = Array.from(root.querySelectorAll<HTMLButtonElement>('.ls .cp button'));
        expect(chips.map((b) => b.textContent)).toEqual(['S', 'M', 'L']);
        chips[1]?.click();
        await vi.advanceTimersByTimeAsync(0);
        expect((posts(calls)[0]?.body as Record<string, unknown>)['text']).toBe('M');
        expect(texts(root)).toEqual(['¡Hola! ¿En qué te ayudo?', '¿Qué talla buscas?', 'M']);
        expect(root.querySelectorAll('.ls .cp')).toHaveLength(0);
        // Solo el último mensaje lleva opciones.
        await vi.advanceTimersByTimeAsync(1000);
        expect(Array.from(root.querySelectorAll('.ls .cp button')).map((b) => b.textContent)).toEqual(['Agregar al carrito']);
    });

    it('productos y carrito como tarjetas, sin repetir el enlace en el texto', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        const camiseta = 'https://hub.test/c/abc12345';
        const gorra = 'https://hub.test/c/def67890';
        const carrito = 'https://hub.test/c/car11111';
        hubFetch({
            '/chat/messages': () =>
                poll(
                    [
                        {
                            id: 'msg_2',
                            from: 'agent',
                            name: 'Sofía',
                            text: 'Te recomiendo estas: ' + camiseta + ' y ' + gorra,
                            at: '',
                            cards: [
                                { kind: 'product', url: camiseta, title: 'Camiseta de algodón', image: 'https://tienda.co/camiseta.jpg', price: '45000', regular_price: '60000', currency: 'COP' },
                                { kind: 'product', url: gorra, title: 'Gorra', image: 'http://tienda.co/gorra.jpg', price: '20000', out_of_stock: true },
                                { kind: 'product', url: 'javascript:alert(1)', title: 'Mala', price: '1' },
                            ],
                        },
                        { id: 'msg_3', from: 'agent', name: 'Sofía', text: 'Aquí tienes tu carrito: ' + carrito, at: '', cards: [{ kind: 'cart', url: carrito }] },
                    ],
                    'msg_3',
                ),
        });
        const root = await mount();
        await vi.advanceTimersByTimeAsync(0);
        expect(texts(root)).toEqual(['¡Hola! ¿En qué te ayudo?', 'Te recomiendo estas:  y', 'Aquí tienes tu carrito:']);
        const [shirt, cap, cart] = Array.from(root.querySelectorAll<HTMLAnchorElement>('.ls .cs a.cd'));
        expect(root.querySelectorAll('.ls .cs a.cd')).toHaveLength(3);
        expect(shirt?.getAttribute('href')).toBe(camiseta);
        expect(shirt?.hasAttribute('target')).toBe(false);
        expect(shirt?.querySelector('img')?.getAttribute('src')).toBe('https://tienda.co/camiseta.jpg');
        expect(shirt?.querySelector('b')?.textContent).toBe('Camiseta de algodón');
        expect(shirt?.querySelector('.pr')?.textContent?.replace(/\s/g, ' ')).toMatch(/45\.000.*Antes.*60\.000/);
        expect(shirt?.querySelector('.go')?.textContent).toBe('Ver producto');
        // Una foto que no es https no se pide; agotado se dice.
        expect(cap?.querySelector('img')).toBeNull();
        expect(cap?.querySelector('.ag')?.textContent).toBe('Agotado');
        expect(cart?.getAttribute('href')).toBe(carrito);
        expect(cart?.classList.contains('kt')).toBe(true);
        expect(cart?.querySelector('b')?.textContent).toBe('Tu carrito está listo');
        expect(cart?.querySelector('.go')?.textContent).toBe('Ir a pagar');
    });

    it('la foto y el PDF del negocio: la foto se ve y se abre aparte, el PDF con su nombre; nada que no sea https', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        const foto = 'https://hub.test/m/tok1/foto.jpg?signature=abc';
        const pdf = 'https://hub.test/m/tok2/catalogo.pdf?signature=def';
        hubFetch({
            '/chat/messages': () =>
                poll(
                    [
                        { id: 'msg_2', from: 'person', name: 'Ana', text: 'Así queda el sofá:', at: '', media: { type: 'image', url: foto } },
                        { id: 'msg_3', from: 'person', name: 'Ana', text: '', at: '', media: { type: 'document', url: pdf, name: 'catalogo.pdf' } },
                        { id: 'msg_4', from: 'person', name: 'Ana', text: '', at: '', media: { type: 'image', url: 'http://hub.test/m/x/y.jpg' } },
                        { id: 'msg_5', from: 'person', name: 'Ana', text: '', at: '', media: { type: 'image', url: 'javascript:alert(1)' } },
                    ],
                    'msg_5',
                ),
        });
        const root = await mount();
        await vi.advanceTimersByTimeAsync(0);
        expect(texts(root)).toEqual(['¡Hola! ¿En qué te ayudo?', 'Así queda el sofá:']);
        const photos = root.querySelectorAll<HTMLAnchorElement>('.ls a.mi');
        expect(photos).toHaveLength(1);
        expect(photos[0]?.getAttribute('href')).toBe(foto);
        expect(photos[0]?.getAttribute('target')).toBe('_blank');
        expect(photos[0]?.getAttribute('rel')).toBe('noopener');
        expect(photos[0]?.querySelector('img')?.getAttribute('src')).toBe(foto);
        const files = root.querySelectorAll<HTMLAnchorElement>('.ls a.fl');
        expect(files).toHaveLength(1);
        expect(files[0]?.getAttribute('href')).toBe(pdf);
        expect(files[0]?.querySelector('b')?.textContent).toBe('catalogo.pdf');
        // Lo que no es https (o no es un enlace) no se pinta ni se pide.
        expect(root.querySelectorAll('.ls img')).toHaveLength(1);
    });

    it('«¿Cómo te atendimos?» al cerrar: cinco caras, una calificación por cierre', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        let status = 'closed';
        const calls = hubFetch({
            '/chat/messages': () => poll([], 'msg_1', { status, poll_ms: 2000 }),
            '/chat/rating': (_u, b) => (b?.['score'] === 4 ? [200, { ok: true }] : [409, { ok: false, error: 'not_closed' }]),
        });
        const root = await mount();
        await vi.advanceTimersByTimeAsync(0);
        const faces = Array.from(root.querySelectorAll<HTMLButtonElement>('.ls .rt button'));
        expect(faces.map((b) => b.getAttribute('aria-label'))).toEqual(['Muy mal', 'Mal', 'Regular', 'Bien', 'Excelente']);
        faces[3]?.click();
        await vi.advanceTimersByTimeAsync(0);
        const rated = calls.filter((c) => c.url.pathname.endsWith('/chat/rating'));
        expect(rated[0]?.url.href).toBe(BASE + 'chat/rating');
        expect(rated[0]?.body).toEqual({ chat_token: 'tok_1', score: 4 });
        expect($(root, '.ls .kc [role=status]').textContent).toBe('¡Gracias por contarnos!');
        // Las consultas siguientes con el chat cerrado no la vuelven a pedir.
        await vi.advanceTimersByTimeAsync(2000);
        expect(root.querySelectorAll('.ls .rt')).toHaveLength(0);

        // Si el chat se reabre, se quita; un cierre nuevo la vuelve a pedir.
        status = 'open';
        await vi.advanceTimersByTimeAsync(2000);
        expect(root.querySelector('.ls .kc')).toBeNull();
        status = 'closed';
        await vi.advanceTimersByTimeAsync(2000);
        expect(root.querySelectorAll('.ls .rt button')).toHaveLength(5);

        // Ya calificada en otra página, o apagada por el negocio: no sale.
        reset();
        vi.resetModules();
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        hubFetch({ '/chat/messages': () => poll([], 'msg_1', { status: 'closed', rated: true }) });
        const done = await mount();
        await vi.advanceTimersByTimeAsync(0);
        expect(done.querySelector('.rt')).toBeNull();
        reset();
        vi.resetModules();
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        hubFetch({ '/chat/messages': () => poll([], 'msg_1', { status: 'closed' }) });
        const offRating = await mount({ ...chatCfg, content: { ...chatCfg.content, rating: false } });
        await vi.advanceTimersByTimeAsync(0);
        expect(offRating.querySelector('.rt')).toBeNull();
    });

    it('tema oscuro, botón con texto, foto del agente y separación del borde', async () => {
        fakeTracker(true);
        hubFetch({});
        const root = await mount({
            ...chatCfg,
            content: { ...chatCfg.content, launcher_text: '¿Hablamos?' },
            design: { color: '#facc15', position: 'left', mode: 'dark', launcher: 'label', avatar: 'https://tienda.co/sofia.jpg', offset_bottom: 40, offset_side: 500 },
        });
        const wrap = root.querySelector('div.o') as HTMLElement;
        expect(wrap.className).toBe('o l dk');
        const style = wrap.getAttribute('style') ?? '';
        // Amarillo: texto oscuro encima; la separación se limita a 160 px.
        expect(style).toContain('--c:#facc15');
        expect(style).toContain('--f:#111827');
        expect(style).toContain('--ob:40px');
        expect(style).toContain('--os:160px');
        const bubble = $<HTMLButtonElement>(root, 'button.b');
        expect(bubble.classList.contains('i')).toBe(false);
        expect($(root, '.b .lb').textContent).toBe('¿Hablamos?');
        expect(bubble.getAttribute('aria-label')).toBe('¿Hablamos?');
        expect($(root, '.hd .av img').getAttribute('src')).toBe('https://tienda.co/sofia.jpg');

        reset();
        vi.resetModules();
        fakeTracker(true);
        const auto = await mount({ ...chatCfg, design: { color: 'rojo', mode: 'auto', avatar: 'http://tienda.co/sofia.jpg' } });
        expect((auto.querySelector('div.o') as HTMLElement).className).toBe('o au');
        expect(auto.querySelector('div.o')?.getAttribute('style')).toContain('--c:#4f46e5');
        expect(auto.querySelector('.hd .av img')).toBeNull();
        expect($(auto, '.hd .av').textContent).toBe('S');
    });

    it('suena con cada respuesta después de abrir el chat, y se puede silenciar', async () => {
        fakeTracker(true);
        const started: number[] = [];
        class FakeAudio {
            currentTime = 0;
            destination = {};
            resume = (): Promise<void> => Promise.resolve();
            createOscillator() {
                return { frequency: { setValueAtTime: () => undefined, exponentialRampToValueAtTime: () => undefined }, connect: () => undefined, start: () => started.push(1), stop: () => undefined };
            }
            createGain() {
                return { gain: { setValueAtTime: () => undefined, exponentialRampToValueAtTime: () => undefined }, connect: () => undefined };
            }
        }
        vi.stubGlobal('AudioContext', FakeAudio);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        let n = 1;
        hubFetch({ '/chat/messages': () => (n++, poll([{ id: 'msg_' + n, from: 'agent', name: 'Sofía', text: 'Respuesta ' + n, at: '' }], 'msg_' + n, { poll_ms: 2000 })) });
        const root = await mount();
        await vi.advanceTimersByTimeAsync(0);
        // Sin un toque del visitante el navegador no deja sonar.
        expect(started).toHaveLength(0);
        $<HTMLButtonElement>(root, 'button.b').click();
        await vi.advanceTimersByTimeAsync(0);
        expect(started).toHaveLength(1);
        const mute = Array.from(root.querySelectorAll<HTMLButtonElement>('.mu button')).find((b) => b.textContent === 'Silenciar el sonido');
        mute?.click();
        expect(stored()).toMatchObject({ mute: true });
        await vi.advanceTimersByTimeAsync(2000);
        expect(started).toHaveLength(1);
        expect(Array.from(root.querySelectorAll('.mu button')).map((b) => b.textContent)).toContain('Activar el sonido');
    });

    describe('conexión abierta (0.72.0, §9)', () => {
        class FakeSource {
            static all: FakeSource[] = [];
            readyState = 0;
            onopen: (() => void) | null = null;
            onmessage: (() => void) | null = null;
            onerror: (() => void) | null = null;
            constructor(public url: string) {
                FakeSource.all.push(this);
            }
            open(): void {
                this.readyState = 1;
                this.onopen?.();
            }
            fail(state: number): void {
                this.readyState = state;
                this.onerror?.();
            }
            close(): void {
                this.readyState = 2;
            }
        }
        const URL1 = '//hub.test/.well-known/mercure?topic=t&authorization=a';
        const flags = (calls: Parameters<typeof gets>[0]) => gets(calls).map((c) => c.url.searchParams.get('live'));
        let next: unknown[] = [];
        const start = async (live: string | null = URL1) => {
            FakeSource.all = [];
            next = [];
            vi.stubGlobal('EventSource', FakeSource);
            localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
            const calls = hubFetch({
                '/chat/messages': (u) => {
                    const on = u.searchParams.get('live') === '1';
                    const m = next.shift();
                    return poll(m ? [m] : [], m ? 'msg_2' : 'msg_1', { poll_ms: on ? 60_000 : 8000, live: on ? null : live });
                },
            });
            const root = await mount();
            await vi.advanceTimersByTimeAsync(0);
            return { root, calls };
        };

        it('la abre con la dirección del hub, consulta al recibir un aviso y deja de preguntar a cada rato', async () => {
            const { root, calls } = await start();
            expect(FakeSource.all.map((e) => e.url)).toEqual([URL1]);
            FakeSource.all[0]?.open();
            await vi.advanceTimersByTimeAsync(0);
            expect(flags(calls)).toEqual([null, '1']);
            await vi.advanceTimersByTimeAsync(59_000);
            expect(gets(calls)).toHaveLength(2);
            next = [{ id: 'msg_2', from: 'agent', name: 'Sofía', text: 'Ya llegó.', at: '' }];
            FakeSource.all[0]?.onmessage?.();
            await vi.advanceTimersByTimeAsync(0);
            expect(texts(root)).toContain('Ya llegó.');
            expect(FakeSource.all).toHaveLength(1);
        });

        it('un aviso durante una consulta no se pierde', async () => {
            const { calls } = await start();
            FakeSource.all[0]?.open();
            FakeSource.all[0]?.onmessage?.();
            await vi.advanceTimersByTimeAsync(1);
            expect(gets(calls)).toHaveLength(3);
        });

        it('se cierra con la pestaña oculta y vuelve al mostrarla', async () => {
            const { calls } = await start();
            FakeSource.all[0]?.open();
            await vi.advanceTimersByTimeAsync(0);
            setHidden(true);
            expect(FakeSource.all[0]?.readyState).toBe(2);
            await vi.advanceTimersByTimeAsync(120_000);
            expect(gets(calls)).toHaveLength(2);
            setHidden(false);
            await vi.advanceTimersByTimeAsync(0);
            expect(FakeSource.all).toHaveLength(2);
        });

        it('si se corta sigue por consultas; tras tres rechazos no insiste', async () => {
            const { calls } = await start();
            FakeSource.all[0]?.open();
            await vi.advanceTimersByTimeAsync(0);
            // El navegador la está rehaciendo: mientras tanto, consultas.
            FakeSource.all[0]?.fail(0);
            await vi.advanceTimersByTimeAsync(3000);
            expect(flags(calls)).toEqual([null, '1', null]);
            expect(FakeSource.all).toHaveLength(1);
            for (let i = 0; i < 5; i++) {
                FakeSource.all[FakeSource.all.length - 1]?.fail(2);
                await vi.advanceTimersByTimeAsync(3000);
            }
            expect(FakeSource.all).toHaveLength(3);
            const n = gets(calls).length;
            await vi.advanceTimersByTimeAsync(16_000);
            expect(gets(calls).length).toBeGreaterThan(n);
        });

        it('sin dirección (hub de antes, chat cerrado) o sin EventSource todo sigue igual', async () => {
            await start(null);
            expect(FakeSource.all).toHaveLength(0);
            vi.stubGlobal('EventSource', undefined);
            await vi.advanceTimersByTimeAsync(8000);
            expect(FakeSource.all).toHaveLength(0);
        });
    });
});
