import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { ctx, fakeTracker, hubFetch, overlay, renderer, type Call } from './whelpers';
import type { ChatCheck, WidgetCfg } from '../widgets/lib/types';

/* Comprobar quién es en el chat de la web (0.90.0, docs/diseno/chat-web.md §12): la tarjeta contra un hub simulado con fetch. */

const W = window as unknown as Record<string, unknown>;
const KEY = 'igr_chat:st_1';

const chatCfg: WidgetCfg = {
    id: 'wg_chat',
    kind: 'web_chat',
    slot: null,
    content: { title: 'Chatea con nosotros', greeting: '¡Hola!', whatsapp: false, sound: false },
    design: { color: '#4f46e5' },
    chat: { agent_name: 'Sofía' },
};

const TO: ChatCheck = { step: 'to', via: ['email'] };
const CODE: ChatCheck = { step: 'code', channel: 'email', to: 'a•••@correo.co', left: 5, expires_in: 600, resend_in: 30, via: ['email'] };
const DONE = { step: 'done', channel: 'email', to: 'a•••@correo.co', until: '2027-11-22T10:42:00Z' } as ChatCheck;
const LOCKED: ChatCheck = { step: 'locked', channel: 'email', to: 'a•••@correo.co', via: ['email'], locked: true };

const ASKED = { id: 'msg_1', from: 'visitor', text: '¿Cómo va mi pedido 1042?', at: '' };
const REPLY = { id: 'msg_2', from: 'agent', name: 'Sofía', text: 'Para mostrártelo, comprueba que eres tú en la tarjeta.', at: '' };

/** Un hub de mentira: `check` es lo que contesta la consulta y `on` lo que contesta cada paso de la tarjeta. */
interface Hub {
    calls: Call[];
    check: ChatCheck | null | undefined;
    messages: Record<string, unknown>[];
    typing: boolean;
    known: boolean;
    /** Los códigos del chat que ya no abren nada. */
    dead: string[];
    on: Record<string, (body: Record<string, unknown>) => [number, unknown]>;
}

let hub: Hub;
let hidden = false;

const $ = <T extends Element = HTMLElement>(root: ShadowRoot, sel: string): T => root.querySelector(sel) as T;
const card = (root: ShadowRoot): HTMLFormElement | null => root.querySelector('.ls form.vk');
const field = (root: ShadowRoot): HTMLInputElement => $(root, '.vk input');
const stored = (): Record<string, unknown> => JSON.parse(localStorage.getItem(KEY) ?? '{}') as Record<string, unknown>;
const texts = (root: ShadowRoot): (string | null)[] => Array.from(root.querySelectorAll('.ls .m .tx')).map((e) => e.textContent);
const sent = (path: string): Record<string, unknown>[] => hub.calls.filter((c) => c.url.pathname.endsWith(path) && c.body).map((c) => c.body as Record<string, unknown>);
const polls = (): Call[] => hub.calls.filter((c) => c.body === null && c.url.pathname.endsWith('/chat/messages'));
const button = (root: ParentNode, name: string): HTMLButtonElement =>
    Array.from(root.querySelectorAll('button')).filter((b) => (b.textContent ?? '').trim() === name || b.getAttribute('aria-label') === name)[0] as HTMLButtonElement;
const flush = (ms = 0): Promise<unknown> => vi.advanceTimersByTimeAsync(ms);

function hubOf(more: Partial<Hub> = {}): Hub {
    hub = { calls: [], check: TO, messages: [ASKED, REPLY], typing: false, known: true, dead: [], on: {}, ...more };
    hub.calls = hubFetch({
        '/chat/check': (_u, b) => (hub.on['check'] ?? (() => [200, { ok: true, check: (hub.check = CODE) }]))(b ?? {}),
        '/chat/check/code': (_u, b) => (hub.on['code'] ?? (() => [200, { ok: true, chat_token: 'tok_2', check: (hub.check = DONE) }]))(b ?? {}),
        '/chat/check/end': (_u, b) => (hub.on['end'] ?? (() => [200, { ok: true, check: (hub.check = null) }]))(b ?? {}),
        '/chat/messages': (u, b) => {
            if (b) return (hub.on['send'] ?? (() => [201, { chat_token: b['chat_token'] ?? 'tok_1', message: { id: 'msg_n', text: b['text'] }, cursor: 'msg_n', check: hub.check }]))(b);
            if (hub.dead.indexOf(u.searchParams.get('t') ?? '') >= 0) return [401, { error: 'chat_expired' }];
            const after = u.searchParams.get('after');
            const at = hub.messages.findIndex((m) => m['id'] === after);
            const locked = hub.check?.locked;
            return [
                200,
                { messages: locked ? [] : hub.messages.slice(at + 1), cursor: locked ? after : hub.messages.at(-1)?.['id'], typing: hub.typing, status: 'open', agent: { name: 'Sofía', kind: 'ai' }, poll_ms: 4000, known: hub.known, check: hub.check },
            ];
        },
    });
    return hub;
}

async function mount(cfg: WidgetCfg = chatCfg, pack = true): Promise<ShadowRoot> {
    W['igrPage'] = { type: 'home' };
    const x = await ctx([cfg], { siteId: 'st_1', widgetsJs: 'https://tienda.co/wp-content/plugins/imagina-growth-connector/assets/igr-widgets.js?ver=1' });
    if (pack) await import('../widgets/verify');
    await import('../widgets/chat');
    renderer('web_chat')(null, x.live(cfg), x, {});
    await flush();
    return overlay('chat');
}

/** Con una conversación empezada y el chat abierto. */
async function open(more: Partial<Hub> = {}, token: string | null = 'tok_1'): Promise<ShadowRoot> {
    if (token) localStorage.setItem(KEY, JSON.stringify({ token, cursor: 'msg_2', unread: 0 }));
    hubOf(more);
    const root = await mount();
    $<HTMLButtonElement>(root, 'button.b').click();
    await flush();
    await flush();
    return root;
}

function write(input: HTMLInputElement, value: string): void {
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
}

async function submit(root: ShadowRoot): Promise<void> {
    (card(root) as HTMLFormElement).dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
    await flush();
}

async function toCode(root: ShadowRoot): Promise<void> {
    write(field(root), 'ana@correo.co');
    await submit(root);
}

async function say(root: ShadowRoot, text: string): Promise<void> {
    $<HTMLTextAreaElement>(root, 'textarea').value = text;
    $(root, 'form.w').dispatchEvent(new Event('submit', { cancelable: true }));
    await flush();
}

beforeEach(() => {
    reset();
    document.head.querySelectorAll('script').forEach((s) => s.remove());
    vi.resetModules();
    vi.unstubAllGlobals();
    setUrl('https://tienda.co/');
    fakeTracker(true);
    hidden = false;
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => hidden });
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
    vi.setSystemTime(new Date('2027-11-21T15:00:00Z'));
});

afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
});

describe('comprobar quién es: cuándo carga', () => {
    const asked = (): string[] => Array.from(document.head.querySelectorAll('script')).map((s) => s.getAttribute('src') ?? '');

    it('no baja nada mientras no haya algo que comprobar ni con el chat cerrado', async () => {
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_2', unread: 0 }));
        hubOf({ check: null });
        const root = await mount(chatCfg, false);
        $<HTMLButtonElement>(root, 'button.b').click();
        await flush(20_000);
        expect(polls().length).toBeGreaterThan(2);
        expect(polls()[0]?.url.searchParams.get('v')).toBe('5');
        expect(asked().join()).not.toContain('verify');

        // Hay algo que comprobar, con el chat cerrado: tampoco.
        $<HTMLButtonElement>(root, 'button.b').click();
        hub.check = TO;
        await flush(20_000);
        expect(asked().join()).not.toContain('verify');

        $<HTMLButtonElement>(root, 'button.b').click();
        await flush();
        expect(asked().filter((s) => s.indexOf('igr-w-verify.js') >= 0)).toHaveLength(1);
    });

    it('con un hub de antes (sin `check`) el chat sigue igual', async () => {
        const root = await open({ check: undefined });
        expect(card(root)).toBeNull();
        expect($(root, 'form.w').hidden).toBe(false);
        await say(root, 'Gracias');
        expect(sent('/chat/messages')[0]).toMatchObject({ text: 'Gracias', v: 5 });
        expect(card(root)).toBeNull();
    });
});

describe('comprobar quién es: el recorrido', () => {
    it('la tarjeta aparece debajo del mensaje del agente, no mientras escribe, y no se lleva el cursor', async () => {
        const root = await open({ typing: true, messages: [ASKED] });
        const ta = $<HTMLTextAreaElement>(root, 'textarea');
        expect(card(root)).toBeNull();
        expect(root.activeElement).toBe(ta);
        hub.typing = false;
        hub.messages = [ASKED, REPLY];
        await flush(4000);
        const c = card(root) as HTMLFormElement;
        expect(c.getAttribute('aria-label')).toBe('Comprueba que eres tú');
        expect(c.textContent).toContain('Escribe el correo que usas con nosotros y te mandamos un código.');
        expect($(root, '.ls').lastElementChild).toBe(c);
        expect(texts(root).at(-1)).toBe(REPLY.text);
        expect(root.activeElement).toBe(ta);
        // Un lector de pantalla sabe qué es cada cosa, y en el celular sale el teclado de correo.
        expect(field(root).getAttribute('aria-label')).toBe('Tu correo');
        expect([field(root).type, field(root).inputMode, field(root).getAttribute('autocomplete')]).toEqual(['email', 'email', 'email']);
        expect($(root, '.vk [role=alert]').textContent).toBe('');
        expect(button(c, 'Mandarme el código').type).toBe('submit');
        expect(button(c, 'Ahora no').type).toBe('button');
    });

    it('escribe su correo, pega el código y sigue conversando sin repetir la pregunta', async () => {
        const root = await open();
        await toCode(root);
        expect(sent('/chat/check')).toEqual([{ chat_token: 'tok_1', aid: null, to: 'ana@correo.co' }]);
        const c = card(root) as HTMLFormElement;
        expect(c.getAttribute('aria-label')).toBe('Escribe el código');
        // Dice lo mismo exista o no ese correo.
        expect(c.textContent).toContain('Si tenemos tu correo a•••@correo.co, te llegó un código de seis números. Vence en 10 minutos.');
        expect(field(root).getAttribute('aria-label')).toBe('Código de seis números');
        expect([field(root).inputMode, field(root).getAttribute('autocomplete'), field(root).hasAttribute('maxlength')]).toEqual(['numeric', 'one-time-code', false]);
        expect(root.activeElement).toBe(field(root));

        // Cinco números no lo mandan; pegado con espacio (como se ve en el correo), sí y sin tocar nada más.
        write(field(root), '48291');
        await flush();
        expect(sent('/chat/check/code')).toHaveLength(0);
        write(field(root), ' 482 913 ');
        await flush();
        expect(sent('/chat/check/code')).toEqual([{ chat_token: 'tok_1', aid: null, code: '482913', client_id: expect.stringMatching(/^[0-9a-f-]{36}$/) as string }]);
        // Sigue con el código nuevo del chat; lo conversado no se repinta y la tarjeta deja un aviso corto.
        expect(card(root)).toBeNull();
        expect(stored()).toMatchObject({ token: 'tok_2' });
        const note = $(root, '.ls [role=status]');
        expect(note.textContent).toBe('✓ Listo, ya comprobamos que eres tú.');
        expect(root.activeElement).toBe(note);
        expect(texts(root)).toEqual(['¡Hola!', ASKED.text, REPLY.text]);

        // La respuesta a lo que ya había preguntado llega debajo.
        hub.messages = [ASKED, REPLY, { id: 'msg_3', from: 'agent', name: 'Sofía', text: 'Tu pedido 1042 va en camino.', at: '' }];
        await flush(4000);
        expect(polls().at(-1)?.url.searchParams.get('t')).toBe('tok_2');
        expect(texts(root).at(-1)).toBe('Tu pedido 1042 va en camino.');
        // El código no queda en ningún lado del navegador.
        expect(JSON.stringify(stored()) + $(root, '.ls').textContent).not.toContain('482');
        expect(sent('/chat/messages')).toHaveLength(0);
    });

    it('pega el mensaje completo y saca el código', async () => {
        const root = await open({ check: CODE });
        write(field(root), 'Tu código es 482913. No se lo des a nadie.');
        await flush();
        expect(sent('/chat/check/code')[0]).toMatchObject({ code: '482913' });
    });

    it('un código equivocado lo dice, deja el campo listo y muestra cuántos quedan; sin intentos, ofrece otro', async () => {
        const root = await open({ check: CODE, on: { code: () => [422, { ok: false, error: 'wrong_code', message: 'Ese código no es. Te quedan 4 intentos.', check: { ...CODE, left: 4 } }] } });
        write(field(root), '111111');
        await flush();
        const error = $(root, '.vk [role=alert]');
        expect(error.textContent).toBe('Ese código no es. Te quedan 4 intentos.');
        expect(field(root).getAttribute('aria-invalid')).toBe('true');
        expect(field(root).getAttribute('aria-describedby')).toBe(error.id);
        expect(root.activeElement).toBe(field(root));
        expect(stored()).toMatchObject({ token: 'tok_1' });

        hub.on['code'] = () => [422, { ok: false, error: 'wrong_code', message: 'Ese código ya no sirve. Pide otro.', check: { ...CODE, left: 0, expires_in: 0, resend_in: 0 } }];
        write(field(root), '222222');
        await flush();
        const c = card(root) as HTMLFormElement;
        expect(c.getAttribute('aria-label')).toBe('Ese código ya no sirve');
        expect(c.querySelector('input')).toBeNull();
        expect(root.activeElement).toBe(button(c, 'Mandarme otro'));
        button(c, 'Mandarme otro').click();
        await flush();
        expect(sent('/chat/check')).toEqual([{ chat_token: 'tok_1', aid: null, again: true }]);
        expect(card(root)?.getAttribute('aria-label')).toBe('Escribe el código');
    });

    it('lo que crece la tarjeta (el error, la cuenta atrás) no la deja detrás de la caja de texto', async () => {
        const root = await open({ check: TO, on: { code: () => [422, { ok: false, error: 'wrong_code', message: 'Ese código no es. Te quedan 4 intentos.', check: { ...CODE, left: 4 } }] } });
        const list = $(root, '.ls');
        // Un renglón más con el error y otro con la cuenta atrás de «Mandar otro».
        const height = (): number => 500 + ($(root, '.vk .e')?.textContent ? 20 : 0) + (/ en \d+ s/.test(card(root)?.textContent ?? '') ? 40 : 0);
        Object.defineProperty(list, 'scrollHeight', { configurable: true, get: height });
        await toCode(root);
        expect(list.scrollTop).toBe(540);
        write(field(root), '111111');
        await flush();
        expect(list.scrollTop).toBe(560);

        // Con mensajes debajo de la tarjeta, no se va para abajo: taparía lo que la persona está escribiendo.
        list.append(document.createElement('p'));
        list.scrollTop = 300;
        write(field(root), '222222');
        await flush();
        expect(list.scrollTop).toBe(300);
    });

    it('con el tiempo vencido ofrece otro sin esperar al hub', async () => {
        const root = await open({ check: { ...CODE, expires_in: 60 } });
        expect(card(root)?.textContent).toContain('Vence en 1 minuto.');
        hidden = true;
        await flush(61_000);
        expect(card(root)?.getAttribute('aria-label')).toBe('Ese código ya no sirve');
        expect(field(root)).toBeNull();
    });

    it('sin red reintenta con el mismo client_id: si el primero sí llegó, el hub contesta lo mismo', async () => {
        const root = await open({ check: CODE, on: { code: () => [500, {}] } });
        write(field(root), '482913');
        await flush();
        expect($(root, '.vk [role=alert]').textContent).toBe('No se pudo enviar. Revisa tu conexión e inténtalo otra vez.');
        delete hub.on['code'];
        await submit(root);
        const ids = sent('/chat/check/code').map((b) => b['client_id']);
        expect(ids).toHaveLength(2);
        expect(ids[0]).toBe(ids[1]);
        expect(stored()).toMatchObject({ token: 'tok_2' });
        // Otro código es otro intento.
        expect(card(root)).toBeNull();
    });

    it('«Mandar otro» espera su cuenta atrás y «Cambiar el correo» deja corregirlo sin perder el código que ya pidió', async () => {
        const root = await open();
        await toCode(root);
        const again = (): HTMLButtonElement => $(root, '.vk .vr button');
        expect(again().textContent).toBe('Mandar otro en 30 s');
        expect(again().disabled).toBe(true);
        // La cuenta atrás no se lee cada segundo.
        expect(again().getAttribute('aria-live')).toBe('off');
        await flush(12_000);
        expect(again().textContent).toMatch(/^Mandar otro en (18|30) s$/);
        hub.check = { ...CODE, resend_in: 0 };
        await flush(31_000);
        expect(again().textContent).toBe('Mandar otro');
        hub.on['check'] = () => [200, { ok: true, check: (hub.check = CODE) }];
        again().click();
        await flush();
        expect(sent('/chat/check').at(-1)).toEqual({ chat_token: 'tok_1', aid: null, again: true });
        expect($(root, '.vk [role=alert]').textContent).toBe('Listo, pedimos otro código.');
        expect($(root, '.vk [role=alert]').className).not.toBe('e');

        button(root, 'Cambiar el correo').click();
        expect(field(root).getAttribute('aria-label')).toBe('Tu correo');
        expect(field(root).value).toBe('ana@correo.co');
        expect(root.activeElement).toBe(field(root));
        // Una consulta mientras lo corrige no se lo quita.
        write(field(root), 'ana@otro.co');
        await flush(9000);
        expect(field(root).value).toBe('ana@otro.co');
        button(root, 'Ya tengo el código').click();
        expect(field(root).getAttribute('aria-label')).toBe('Código de seis números');
    });

    it('«Ahora no» cierra la tarjeta y el cursor vuelve al mensaje', async () => {
        const root = await open();
        button(root, 'Ahora no').click();
        await flush();
        expect(sent('/chat/check/end')).toEqual([{ chat_token: 'tok_1', aid: null }]);
        expect(card(root)).toBeNull();
        expect(root.activeElement).toBe($(root, 'textarea'));
        expect(stored()).toMatchObject({ token: 'tok_1' });
    });

    it('un correo mal escrito o un tope se dicen en la tarjeta, sin perder lo escrito', async () => {
        const root = await open({ on: { check: () => [422, { ok: false, error: 'invalid_address', message: 'Escribe tu correo completo, por ejemplo nombre@correo.com.' }] } });
        write(field(root), 'ana@');
        await submit(root);
        expect($(root, '.vk [role=alert]').textContent).toBe('Escribe tu correo completo, por ejemplo nombre@correo.com.');
        expect(field(root).value).toBe('ana@');
        hub.on['check'] = () => [429, { ok: false, error: 'rate_limited', message: 'Espera unos minutos antes de intentarlo otra vez.', retry_after: 900, check: TO }];
        write(field(root), 'ana@correo.co');
        await submit(root);
        expect($(root, '.vk [role=alert]').textContent).toBe('Espera unos minutos antes de intentarlo otra vez.');
        expect(field(root).value).toBe('ana@correo.co');
        // Vacío no llama a nadie.
        write(field(root), ' ');
        await submit(root);
        expect(sent('/chat/check')).toHaveLength(2);
        expect($(root, '.vk [role=alert]').textContent).toBe('Escribe tu correo.');
    });

    it('por WhatsApp sale el teclado de teléfono; con los dos, uno solo sirve para ambos', async () => {
        let root = await open({ check: { step: 'to', via: ['whatsapp'] } });
        expect(card(root)?.textContent).toContain('Escribe el WhatsApp que usas con nosotros');
        expect([field(root).getAttribute('aria-label'), field(root).type, field(root).getAttribute('autocomplete')]).toEqual(['Tu WhatsApp', 'tel', 'tel']);
        hub.on['check'] = () => [200, { ok: true, check: (hub.check = { ...CODE, channel: 'whatsapp', to: '••• 4567', via: ['whatsapp'] }) }];
        write(field(root), '300 123 4567');
        await submit(root);
        expect(card(root)?.textContent).toContain('Si tenemos tu WhatsApp ••• 4567, te llegó un código');
        expect(button(root, 'Cambiar el WhatsApp')).toBeTruthy();
        expect(card(root)?.textContent).not.toContain('correo no deseado');

        reset();
        vi.resetModules();
        root = await open({ check: { step: 'to', via: ['email', 'whatsapp'] } });
        expect(card(root)?.textContent).toContain('Escribe el correo o el WhatsApp que usas con nosotros');
        expect([field(root).getAttribute('aria-label'), field(root).type, field(root).inputMode]).toEqual(['Tu correo o tu WhatsApp', 'text', 'email']);
    });

    it('la tarjeta sigue al final de la conversación, menos mientras la persona escribe en ella', async () => {
        const root = await open();
        const c = card(root) as HTMLFormElement;
        hub.messages = [ASKED, REPLY, { id: 'msg_3', from: 'agent', name: 'Sofía', text: '¿Pudiste?', at: '' }];
        await flush(4000);
        expect(card(root)).toBe(c);
        expect($(root, '.ls').lastElementChild).toBe(c);
        field(root).focus();
        write(field(root), 'ana@');
        hub.messages = [...hub.messages, { id: 'msg_4', from: 'agent', name: 'Sofía', text: 'Aquí sigo.', at: '' }];
        await flush(4000);
        expect($(root, '.ls').lastElementChild).not.toBe(c);
        expect(root.activeElement).toBe(field(root));
        expect(field(root).value).toBe('ana@');
    });

    it('mientras lo comprueba no pide además su WhatsApp o su correo', async () => {
        const early: WidgetCfg = { ...chatCfg, content: { ...chatCfg.content, contact: 'early' } };
        const contact = async (check: ChatCheck | null): Promise<Element | null> => {
            reset();
            vi.resetModules();
            localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_2', unread: 0 }));
            hubOf({ check, known: false });
            const root = await mount(early);
            $<HTMLButtonElement>(root, 'button.b').click();
            await flush();
            await flush();
            return root.querySelector('.ls form.k');
        };
        expect(await contact(TO)).toBeNull();
        expect(await contact(null)).not.toBeNull();
    });

    it('una consulta no le mueve el cursor a quien va por los botones con el teclado', async () => {
        const root = await open();
        const no = button(root, 'Ahora no');
        no.focus();
        await flush(9000);
        expect(root.activeElement).toBe(no);
    });

    it('si ya no se le puede mandar un código lo dice en la conversación', async () => {
        const root = await open({ on: { check: () => [409, { ok: false, error: 'not_asked', message: 'Por ahora no podemos mandarte un código. Sigue por aquí y te ayuda una persona.', check: (hub.check = null) }] } });
        await toCode(root);
        expect(card(root)).toBeNull();
        expect($(root, '.ls .dy[role=status]').textContent).toBe('Por ahora no podemos mandarte un código. Sigue por aquí y te ayuda una persona.');
    });
});

describe('comprobar quién es: lo que se escribe en el mensaje', () => {
    it('el código escrito en el mensaje se tapa en el chat y también sirve', async () => {
        const root = await open({ check: CODE });
        hub.on['send'] = () => [201, { chat_token: 'tok_2', message: { id: 'msg_n', text: 'es ••••••' }, cursor: 'msg_n', check: (hub.check = DONE) }];
        await say(root, 'es 482913');
        expect(texts(root).at(-1)).toBe('es ••••••');
        expect($(root, '.ls').textContent).not.toContain('482913');
        expect(stored()).toMatchObject({ token: 'tok_2' });
        expect(card(root)).toBeNull();
        expect($(root, '.ls .dy[role=status]').textContent).toContain('ya comprobamos que eres tú');
    });

    it('uno equivocado lo dice en la tarjeta', async () => {
        const root = await open({ check: CODE });
        hub.on['send'] = () => [201, { chat_token: 'tok_1', message: { id: 'msg_n', text: '••••••' }, cursor: 'msg_n', check: { ...CODE, left: 4, error: 'Ese código no es. Te quedan 4 intentos.' } }];
        await say(root, '111111');
        expect($(root, '.vk [role=alert]').textContent).toBe('Ese código no es. Te quedan 4 intentos.');
        // Se queda a la vista aunque la siguiente consulta ya no lo traiga.
        await flush(4000);
        expect($(root, '.vk [role=alert]').textContent).toBe('Ese código no es. Te quedan 4 intentos.');
        // Escribía en el mensaje: el cursor sigue ahí.
        expect(root.activeElement).toBe($(root, 'textarea'));
    });
});

describe('comprobar quién es: 24 horas y salir', () => {
    it('con lo comprobado vencido no queda nada a la vista ni se puede escribir hasta comprobarlo otra vez', async () => {
        const root = await open({ check: DONE });
        expect(texts(root)).toEqual(['¡Hola!', ASKED.text, REPLY.text]);
        hub.check = LOCKED;
        await flush(4000);
        expect(texts(root)).toEqual([]);
        expect($(root, 'form.w').hidden).toBe(true);
        const c = card(root) as HTMLFormElement;
        // Estaba en la caja del mensaje, que ya no se ve: el cursor pasa a la tarjeta.
        expect(root.activeElement).toBe(button(c, 'Mandarme el código'));
        expect(c.getAttribute('aria-label')).toBe('Comprueba otra vez que eres tú');
        expect(c.textContent).toContain('a•••@correo.co');
        expect(button(c, 'Ahora no')).toBeUndefined();

        hub.on['check'] = () => [200, { ok: true, check: (hub.check = { ...CODE, locked: true }) }];
        button(c, 'Mandarme el código').click();
        await flush();
        expect(sent('/chat/check')).toEqual([{ chat_token: 'tok_1', aid: null, again: true }]);
        expect(button(root, 'Empezar otro chat')).toBeTruthy();
        write(field(root), '482913');
        await flush();
        await flush();
        expect($(root, 'form.w').hidden).toBe(false);
        expect(texts(root)).toEqual([ASKED.text, REPLY.text]);
        expect(stored()).toMatchObject({ token: 'tok_2' });
    });

    it('si vence mientras escribe, el mensaje vuelve a la caja y no se pierde', async () => {
        const root = await open({ check: DONE });
        hub.on['send'] = () => [401, { error: 'chat_expired', check: (hub.check = LOCKED) }];
        await say(root, '¿Y cuándo llega?');
        expect($(root, 'form.w').hidden).toBe(true);
        expect($<HTMLTextAreaElement>(root, 'textarea').value).toBe('¿Y cuándo llega?');
        expect($(root, '.ls').textContent).not.toContain('¿Y cuándo llega?');
        expect(card(root)?.getAttribute('aria-label')).toBe('Comprueba otra vez que eres tú');
        expect(stored()).toMatchObject({ token: 'tok_1' });
    });

    it('«Empezar otro chat» y «Salir de este chat» lo olvidan en ese navegador', async () => {
        let root = await open({ check: LOCKED });
        button(root, 'Empezar otro chat').click();
        await flush();
        expect(sent('/chat/check/end')).toEqual([{ chat_token: 'tok_1', aid: null, leave: true }]);
        expect(localStorage.getItem(KEY)).toBeNull();
        expect($(root, '.p').classList.contains('hm')).toBe(true);
        expect($(root, 'form.w').hidden).toBe(false);
        expect(card(root)).toBeNull();
        expect(root.activeElement).toBe($(root, 'textarea'));

        reset();
        vi.resetModules();
        root = await open({ check: DONE });
        // Nada que mostrar en la conversación, pero sí la salida, para un computador prestado.
        expect(root.querySelector('.ls [role=status]')).toBeNull();
        expect($(root, '.hd .ib').hidden).toBe(false);
        button(root, 'Más opciones').click();
        button($(root, '.mu'), 'Salir de este chat').click();
        await flush();
        expect(sent('/chat/check/end')).toEqual([{ chat_token: 'tok_1', aid: null, leave: true }]);
        expect(localStorage.getItem(KEY)).toBeNull();
        expect(button($(root, '.mu'), 'Salir de este chat')).toBeUndefined();
        expect($(root, '.mu').hidden).toBe(true);
        expect(texts(root)).toEqual(['¡Hola!']);
    });
});

describe('comprobar quién es: dos pestañas, sin almacenamiento y con el teclado', () => {
    it('la otra pestaña lo comprobó: esta sigue con el código nuevo y no empieza otro chat', async () => {
        const root = await open({ check: CODE });
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_2', cursor: 'msg_2', unread: 0 }));
        hub.dead = ['tok_1'];
        hub.check = DONE;
        await flush(4000);
        await flush();
        expect(polls().at(-1)?.url.searchParams.get('t')).toBe('tok_2');
        expect(stored()).toMatchObject({ token: 'tok_2' });
        expect(texts(root)).toEqual(['¡Hola!', ASKED.text, REPLY.text]);
        expect(card(root)).toBeNull();
    });

    it('al volver a una pestaña usa el código nuevo aunque lo primero sea abrir el chat', async () => {
        const root = await open({ check: CODE });
        $<HTMLButtonElement>(root, 'button.b').click();
        hidden = true;
        document.dispatchEvent(new Event('visibilitychange'));
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_2', cursor: 'msg_2', unread: 0 }));
        hub.dead = ['tok_1'];
        hub.check = DONE;
        hidden = false;
        document.dispatchEvent(new Event('visibilitychange'));
        $<HTMLButtonElement>(root, 'button.b').click();
        await flush();
        await flush();
        expect(stored()).toMatchObject({ token: 'tok_2' });
        expect(texts(root)).toEqual(['¡Hola!', ASKED.text, REPLY.text]);
    });

    it('dos ventanas a la vista: la que perdió el chat lo recupera cuando la otra guarda el código nuevo', async () => {
        const root = await open({ check: CODE });
        // El aviso del hub llegó antes de que la otra ventana guardara su código.
        hub.dead = ['tok_1'];
        await flush(4000);
        expect(localStorage.getItem(KEY)).toBeNull();
        hub.check = DONE;
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_2', cursor: 'msg_2', unread: 0 }));
        window.dispatchEvent(Object.assign(new Event('storage'), { key: KEY }));
        await flush();
        await flush();
        expect(texts(root)).toEqual(['¡Hola!', ASKED.text, REPLY.text]);
        expect($(root, '.p').classList.contains('hm')).toBe(false);
    });

    it('un aviso del hub mientras se comprueba el código no cierra el chat', async () => {
        const root = await open({ check: CODE });
        let answer: (r: Response) => void = () => undefined;
        const real = globalThis.fetch;
        vi.stubGlobal('fetch', (url: string, init?: RequestInit) => (String(url).endsWith('/chat/check/code') ? new Promise<Response>((ok) => (answer = ok)) : real(url, init)));
        write(field(root), '482913');
        await flush();
        hub.dead = ['tok_1'];
        await flush(9000);
        expect(texts(root)).toEqual(['¡Hola!', ASKED.text, REPLY.text]);
        expect(stored()).toMatchObject({ token: 'tok_1' });
        hub.check = DONE;
        answer(new Response(JSON.stringify({ ok: true, chat_token: 'tok_2', check: DONE }), { status: 200 }));
        await flush();
        expect(stored()).toMatchObject({ token: 'tok_2' });
        expect($(root, '.ls .dy[role=status]').textContent).toContain('ya comprobamos que eres tú');
    });

    it('lo que iba saliendo con el código de antes no pisa el nuevo y sale con ese', async () => {
        const root = await open({ check: CODE });
        const waiting: ((r: Response) => void)[] = [];
        const real = globalThis.fetch;
        vi.stubGlobal('fetch', (url: string, init?: RequestInit) => {
            if (!String(url).endsWith('/chat/messages') || !init?.body) return real(url, init);
            const body = JSON.parse(String(init.body)) as Record<string, unknown>;
            return body['chat_token'] === 'tok_1' ? new Promise<Response>((ok) => waiting.push(ok)) : real(url, init);
        });
        await say(root, 'Y otra cosa');
        write(field(root), '482913');
        await flush();
        expect(stored()).toMatchObject({ token: 'tok_2' });
        waiting[0]?.(new Response(JSON.stringify({ error: 'chat_expired' }), { status: 401 }));
        await flush();
        expect(sent('/chat/messages').at(-1)).toMatchObject({ chat_token: 'tok_2', text: 'Y otra cosa' });
        expect(stored()).toMatchObject({ token: 'tok_2' });
        expect(texts(root).filter((t) => t === 'Y otra cosa')).toHaveLength(1);
    });

    it('sin almacenamiento también funciona mientras la página esté abierta', async () => {
        vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
            throw new Error('SecurityError');
        });
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('SecurityError');
        });
        vi.spyOn(Storage.prototype, 'removeItem').mockImplementation(() => {
            throw new Error('SecurityError');
        });
        hubOf({ check: null });
        const root = await mount();
        $<HTMLButtonElement>(root, 'button.b').click();
        await say(root, ASKED.text);
        hub.check = TO;
        await flush(5000);
        await toCode(root);
        write(field(root), '482913');
        await flush();
        await flush(4000);
        expect(polls().at(-1)?.url.searchParams.get('t')).toBe('tok_2');
        expect($(root, '.ls .dy[role=status]').textContent).toContain('ya comprobamos que eres tú');
    });

    it('en el celular, con el chat bloqueado, el cursor da la vuelta por lo que se ve', async () => {
        vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.indexOf('max-width:600px') >= 0, addEventListener: () => undefined }));
        const root = await open({ check: LOCKED });
        const last = button(root, 'Empezar otro chat');
        last.focus();
        const e = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, composed: true, cancelable: true });
        last.dispatchEvent(e);
        expect(e.defaultPrevented).toBe(true);
        expect(root.activeElement).toBe(button(root, 'Más opciones').hidden ? button($(root, '.hd'), 'Cerrar') : button(root, 'Más opciones'));
    });

    it('en modo oscuro usa los colores del chat: ninguno fijo', async () => {
        const root = await open({}, 'tok_1');
        const own = $(root, '.vk style').textContent ?? '';
        expect(own).not.toMatch(/#[0-9a-f]{3,8}\b|rgb/i);
        // 16 px o más: con menos, el iPhone agranda la página al tocar el campo.
        expect(own).toContain('font-size:16px');
    });
});
