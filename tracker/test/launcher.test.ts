import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { ctx, fakeTracker, hubFetch, overlay, renderer, tracked } from './whelpers';
import { cssVars, when } from '../widgets/lib/launcher';
import type { Ctx, WaHours, WidgetCfg } from '../widgets/lib/types';

/*
 * El chat de la web y el botón de WhatsApp a la medida (0.59.0, plugin 0.1.21, docs/diseno/chat-web.md §8): el hub
 * manda solo lo que cambia y los paquetes lo aplican (lib/launcher.ts).
 */

const W = window as unknown as Record<string, unknown>;
const KEY = 'igr_chat:st_1';

const chatCfg = (design: WidgetCfg['design'] = {}, content: WidgetCfg['content'] = {}, chat: WidgetCfg['chat'] = {}): WidgetCfg => ({
    id: 'wg_chat',
    kind: 'web_chat',
    slot: null,
    content: { title: 'Chatea con nosotros', subtitle: 'Respondemos al instante', greeting: '¡Hola!', placeholder: 'Escribe…', whatsapp: true, ...content },
    design: { color: '#4f46e5', position: 'right', ...design },
    chat: { agent_name: 'Sofía', whatsapp_number: '573001234567', ...chat },
});

let x: Ctx;
async function mount(cfg: WidgetCfg, page = 'home'): Promise<{ root: ShadowRoot; ret: unknown }> {
    W['igrPage'] = { type: page };
    x = await ctx([cfg], { siteId: 'st_1' });
    await import('../widgets/chat');
    const ret = renderer('web_chat')(null, x.live(cfg), x, {});
    return { root: overlay('chat'), ret };
}
const $ = <T extends Element = HTMLElement>(root: ShadowRoot, sel: string): T => root.querySelector(sel) as T;
const poll = (more: Record<string, unknown> = {}) => [200, { messages: [], cursor: 'msg_1', typing: false, status: 'open', agent: { name: 'Persona IA', kind: 'ai' }, poll_ms: 4000, ...more }] as [number, unknown];

/** Cambia el alto de la página y el desplazamiento (happy-dom no tiene diseño). */
function page(height: number, y: number): void {
    Object.defineProperty(document.documentElement, 'scrollHeight', { configurable: true, get: () => height });
    Object.defineProperty(window, 'innerHeight', { configurable: true, get: () => 800 });
    Object.defineProperty(window, 'scrollY', { configurable: true, get: () => y });
    window.dispatchEvent(new Event('scroll'));
}

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    sessionStorage.clear();
    setUrl('https://tienda.co/');
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => false });
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    page(800, 0);
});

afterEach(() => {
    vi.useRealTimers();
});

describe('reglas compartidas', () => {
    it('las variables del hub van en línea, solo las que empiezan por --', () => {
        expect(cssVars({ vars: { '--bs': '68px', '--ff': 'Georgia,serif', color: 'red' } })).toBe('--bs:68px;--ff:Georgia,serif;');
        expect(cssVars({})).toBe('');
    });

    it('a los N segundos, al bajar el N % (ya si la página no se puede bajar) o enseguida', () => {
        const fn = vi.fn();
        when(undefined, fn);
        expect(fn).toHaveBeenCalledTimes(1);
        when({ mode: 'time', value: 3 }, fn);
        vi.advanceTimersByTime(2999);
        expect(fn).toHaveBeenCalledTimes(1);
        vi.advanceTimersByTime(1);
        expect(fn).toHaveBeenCalledTimes(2);
        page(2800, 0);
        when({ mode: 'scroll', value: 50 }, fn);
        page(2800, 900);
        expect(fn).toHaveBeenCalledTimes(2);
        page(2800, 1000);
        page(2800, 1500);
        expect(fn).toHaveBeenCalledTimes(3);
        page(700, 0);
        when({ mode: 'scroll', value: 90 }, fn);
        expect(fn).toHaveBeenCalledTimes(4);
    });
});

describe('chat a la medida', () => {
    it('un chat sin cambios se ve como antes: sin variables nuevas, el ícono de siempre y sin clases nuevas', async () => {
        fakeTracker(true);
        hubFetch({});
        const { root, ret } = await mount(chatCfg());
        const wrap = $(root, '.o');
        expect(wrap.className).toBe('o');
        expect(wrap.getAttribute('style')).toBe('--c:#4f46e5;--c2:#3b35ac;--f:#fff;--ob:20px;--os:20px;');
        expect($(root, 'button.b').className).toBe('b i');
        expect($(root, 'button.b svg.c1 path').getAttribute('d')).toBe('M4 3h16a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z');
        expect($(root, 'button.b').hidden).toBe(false);
        expect(ret).toBeUndefined();
    });

    it('aplica las variables, el ícono, la forma, el lado en el celular y la cabecera de color en la conversación', async () => {
        fakeTracker(true);
        hubFetch({});
        const icon = 'M12 3C6.5 3 2 6.6 2 11z';
        const { root } = await mount(
            chatCfg({ launcher: 'rounded', icon, mobile_position: 'left', header_always: true, vars: { '--bs': '68px', '--br': '20px', '--lb': '#111827', '--lf': '#FFFFFF', '--pw': '420px', '--ff': 'Georgia,serif', '--hb': 'var(--bg)', '--vb': '#0EA5E9', '--vf': '#111827' } }),
        );
        const wrap = $(root, '.o');
        expect(wrap.className).toBe('o ml ha');
        const style = wrap.getAttribute('style') ?? '';
        for (const v of ['--bs:68px;', '--br:20px;', '--lb:#111827;', '--pw:420px;', '--ff:Georgia,serif;', '--hb:var(--bg);', '--vb:#0EA5E9;']) expect(style).toContain(v);
        expect($(root, 'button.b').className).toBe('b i');
        expect($(root, 'button.b svg.c1 path').getAttribute('d')).toBe(icon);
    });

    it('una imagen https en el botón en lugar del ícono; lo que no es https se ignora', async () => {
        fakeTracker(true);
        hubFetch({});
        const { root } = await mount(chatCfg({ launcher_image: 'https://tienda.co/bot.png' }));
        expect($<HTMLImageElement>(root, 'button.b img.c1').getAttribute('src')).toBe('https://tienda.co/bot.png');
        expect(root.querySelector('button.b svg.c1')).toBeNull();
        document.body.innerHTML = '';
        vi.resetModules();
        const { root: other } = await mount(chatCfg({ launcher_image: 'http://tienda.co/bot.png' }));
        expect(other.querySelector('button.b img')).toBeNull();
        expect(other.querySelector('button.b svg.c1')).not.toBeNull();
    });

    it('aparece a los N segundos, cuenta la vista al aparecer y llama la atención después', async () => {
        const pushed = fakeTracker(true);
        hubFetch({});
        const { root, ret } = await mount(chatCfg({ appear: { mode: 'time', value: 4 }, animation: { kind: 'bounce', delay: 2 } }));
        const bubble = $(root, 'button.b');
        expect(ret).toBe(false);
        expect(bubble.hidden).toBe(true);
        vi.advanceTimersByTime(4000);
        expect(bubble.hidden).toBe(false);
        expect(tracked(pushed)).toContain('widget.shown');
        expect(bubble.classList.contains('zb')).toBe(false);
        vi.advanceTimersByTime(2000);
        expect(bubble.classList.contains('zb')).toBe(true);
    });

    it('con una conversación abierta aparece enseguida aunque se pidiera esperar', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        hubFetch({ '/chat/messages': () => poll() });
        const { root, ret } = await mount(chatCfg({ appear: { mode: 'scroll', value: 60 } }));
        expect(ret).toBeUndefined();
        expect($(root, 'button.b').hidden).toBe(false);
    });

    it('aparece al bajar el N % de la página', async () => {
        fakeTracker(true);
        hubFetch({});
        page(2800, 0);
        const { root } = await mount(chatCfg({ appear: { mode: 'scroll', value: 50 } }));
        expect($(root, 'button.b').hidden).toBe(true);
        page(2800, 1100);
        expect($(root, 'button.b').hidden).toBe(false);
    });

    it('se abre solo una vez por sesión, sin llevarse el foco ni contar como clic', async () => {
        const pushed = fakeTracker(true);
        hubFetch({});
        const { root } = await mount(chatCfg({ auto_open: { mode: 'time', value: 10 } }));
        expect($(root, '.p').hidden).toBe(true);
        vi.advanceTimersByTime(10000);
        expect($(root, '.p').hidden).toBe(false);
        expect(root.activeElement).toBeNull();
        expect(pushed.filter((c) => c[1] === 'cta.clicked')).toHaveLength(0);
        expect(sessionStorage.getItem('igr_chat_o')).toBe('1');
        document.body.innerHTML = '';
        vi.resetModules();
        const { root: again } = await mount(chatCfg({ auto_open: { mode: 'time', value: 10 } }));
        vi.advanceTimersByTime(20000);
        expect($(again, '.p').hidden).toBe(true);
    });

    it('quien llega con #igr-chat (el enlace de la página de ayuda) lo encuentra abierto, también en el celular, y una sola vez', async () => {
        const pushed = fakeTracker(true);
        hubFetch({});
        vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('600'), media: q, addEventListener() {}, removeEventListener() {} }));
        setUrl('https://tienda.co/?utm_source=ayuda#igr-chat');
        const cfg = chatCfg({ appear: { mode: 'time', value: 30 } }, { proactive: { enabled: true, text: '¿Te ayudo?', page_types: ['home'], delay: 1 } });
        const { root } = await mount(cfg);
        expect($(root, 'button.b').hidden).toBe(false); // lo pidió: no espera a que toque aparecer
        expect($(root, '.p').hidden).toBe(false);
        expect(root.activeElement?.tagName).toBe('TEXTAREA');
        expect(pushed.filter((c) => c[1] === 'cta.clicked')).toHaveLength(1);
        // La dirección queda limpia: volver atrás desde un producto no le tapa otra vez la pantalla.
        expect(location.href).toBe('https://tienda.co/?utm_source=ayuda');
        document.body.innerHTML = '';
        vi.resetModules();
        const { root: again } = await mount(chatCfg());
        expect($(again, '.p').hidden).toBe(true);
    });

    it('en el celular no se abre solo', async () => {
        fakeTracker(true);
        hubFetch({});
        vi.stubGlobal('matchMedia', (q: string) => ({ matches: q.includes('600'), media: q, addEventListener() {}, removeEventListener() {} }));
        const { root } = await mount(chatCfg({ auto_open: { mode: 'time', value: 1 } }));
        vi.advanceTimersByTime(5000);
        expect($(root, '.p').hidden).toBe(true);
    });

    it('sin el contador de no leídos si se apagó', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        let n = 0;
        hubFetch({ '/chat/messages': () => (n++ ? poll({ messages: [{ id: 'msg_2', from: 'agent', text: 'Hola', at: '' }], cursor: 'msg_2', poll_ms: 1000 }) : poll({ poll_ms: 1000 })) });
        const { root } = await mount(chatCfg({ badge: false }));
        await vi.advanceTimersByTimeAsync(0);
        await vi.advanceTimersByTimeAsync(1000);
        expect($(root, 'button.b .n').hidden).toBe(true);
        expect($(root, 'button.b').getAttribute('aria-label')).toContain('1 mensaje nuevo');
    });

    it('el nombre del agente del chat manda sobre el del agente con IA; una persona sigue con el suyo', async () => {
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        let agent = { name: 'Persona IA', kind: 'ai' };
        let messages: unknown[] = [{ id: 'msg_2', from: 'agent', name: 'Persona IA', text: 'Hola', at: '' }];
        hubFetch({ '/chat/messages': () => poll({ agent, messages, cursor: 'msg_2', poll_ms: 1000 }) });
        const { root } = await mount(chatCfg({}, { agent_name: 'Luna' }));
        await vi.advanceTimersByTimeAsync(0);
        expect($(root, '.hd h2').textContent).toBe('Luna');
        expect(Array.from(root.querySelectorAll('.ls .nm span:last-child')).map((e) => e.textContent)).toEqual(['Luna']);
        agent = { name: 'Carlos', kind: 'person' };
        messages = [{ id: 'msg_3', from: 'person', name: 'Carlos', text: 'Soy Carlos', at: '' }];
        await vi.advanceTimersByTimeAsync(1000);
        expect($(root, '.hd h2').textContent).toBe('Carlos');
    });

    it('los textos de las tarjetas de WhatsApp y de la calificación que escribió el negocio', async () => {
        fakeTracker(true);
        hubFetch({});
        const { root } = await mount(chatCfg({}, { whatsapp_title: '¿Mejor por WhatsApp?', whatsapp_body: 'Te atendemos igual.' }));
        $(root, 'button.b').click();
        expect($(root, '.ls .kc b').textContent).toBe('¿Mejor por WhatsApp?');
        expect($(root, '.ls .kc p').textContent).toBe('Te atendemos igual.');

        reset();
        vi.resetModules();
        fakeTracker(true);
        localStorage.setItem(KEY, JSON.stringify({ token: 'tok_1', cursor: 'msg_1', unread: 0 }));
        hubFetch({ '/chat/messages': () => poll({ status: 'closed' }) });
        const { root: closed } = await mount(chatCfg({}, { rating_title: '¿Qué tal te fue?', rating_body: 'Cuéntanos.' }));
        await vi.advanceTimersByTimeAsync(0);
        expect($(closed, '.ls .kc b').textContent).toBe('¿Qué tal te fue?');
        expect($(closed, '.ls .rt').getAttribute('aria-label')).toBe('¿Qué tal te fue?');
    });

    it('fuera del horario del negocio: cuándo responden y el punto gris; dentro, el subtítulo', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] });
        vi.setSystemTime(Date.parse('2026-12-10T19:00:00-05:00')); // jueves, 7 p. m. en Bogotá
        fakeTracker(true);
        hubFetch({});
        const hours: WaHours = { tz: 'America/Bogota', days: [1, 2, 3, 4, 5], start: 480, end: 1080, off: [], open: 'Respondemos al instante', closed: ['Te respondemos hoy a las 8:00', 'Te respondemos mañana a las 8:00', 'Te respondemos el {d} a las 8:00'] };
        const { root } = await mount(chatCfg({}, {}, { hours }));
        $(root, 'button.b').click();
        expect($(root, '.hd p').textContent).toBe('Te respondemos mañana a las 8:00');
        expect($(root, '.hd .dt').className).toBe('dt dz');

        reset();
        vi.resetModules();
        vi.setSystemTime(Date.parse('2026-12-10T10:00:00-05:00'));
        fakeTracker(true);
        hubFetch({});
        const { root: open } = await mount(chatCfg({}, {}, { hours }));
        $(open, 'button.b').click();
        expect($(open, '.hd p').textContent).toBe('Respondemos al instante');
        expect($(open, '.hd .dt').className).toBe('dt');
    });
});

describe('botón de WhatsApp a la medida', () => {
    const wa = (design: WidgetCfg['design'] = {}): WidgetCfg => ({ id: 'wg_wa', kind: 'wa_widget', design, wa: { number: '573001234567', text: 'Hola', bg: '#13803A', fg: '#FFFFFF' }, content: { title: 'Escríbenos' } });

    it('sin cambios, como antes: el texto y sin variables nuevas', async () => {
        fakeTracker(true);
        const w = wa();
        const xx = await ctx([w]);
        await import('../widgets/wa');
        expect(renderer('wa_widget')(null, xx.live(w), xx, {})).toBeUndefined();
        const host = document.querySelector('[data-igr-w="wa"]') as HTMLElement;
        expect(host.getAttribute('style')).toBe('--b:#13803A;--f:#FFFFFF');
        expect((overlay('wa').querySelector('a') as HTMLElement).className).toBe('');
    });

    it('solo el ícono, las variables del hub, el otro lado en el celular y aparecer al bajar', async () => {
        const pushed = fakeTracker(true);
        page(3000, 0);
        const w = wa({ launcher: 'rounded', mobile_position: 'left', appear: { mode: 'scroll', value: 30 }, animation: { kind: 'pulse', delay: 0 }, vars: { '--bs': '64px', '--br': '19px', '--ob': '32px' } });
        const xx = await ctx([w]);
        await import('../widgets/wa');
        expect(renderer('wa_widget')(null, xx.live(w), xx, {})).toBe(false);
        const host = document.querySelector('[data-igr-w="wa"]') as HTMLElement;
        expect(host.getAttribute('style')).toBe('--bs:64px;--br:19px;--ob:32px;--b:#13803A;--f:#FFFFFF');
        expect(overlay('wa').querySelector('a')).toBeNull();
        page(3000, 700);
        const a = overlay('wa').querySelector('a') as HTMLElement;
        expect(a.className).toBe('ml i');
        expect(tracked(pushed)).toContain('widget.shown');
        vi.advanceTimersByTime(0);
        expect(a.classList.contains('zp')).toBe(true);
    });
});
