/*
 * Runtime de widgets (igr-widgets.js, docs/api-connector.md §8.3). Lo carga el tracker
 * cuando `widgets.json` trae widgets o la página tiene slots. Decide qué mostrar
 * (página, dispositivo, UTM, referido, carrito, frecuencia, visitante y variante),
 * arma los disparadores y descarga el paquete de cada tipo solo cuando hace falta.
 * Nunca corre en el checkout y nunca lanza errores hacia la página.
 */
import { MODAL, OVERLAY, device, freqAllows, needsVisitor, pickVariant, staticMatch, visitorMatch, type Env, type Freq } from './lib/targeting';
import { placed, type Placed } from './lib/dom';
import type { ConsentText, Ctx, Live, Renderer, Res, StoreTheme, Visitor, WidgetCfg } from './lib/types';
import { ID, cleanUrl } from '../src/util';

interface RW {
    igrConfig?: { widgetsUrl?: string; widgetsJs?: string; account?: unknown; currency?: string; siteId?: string; waRef?: { enabled?: boolean; format?: string; widgets?: boolean } };
    igrPage?: { type?: string };
    igrUser?: { token?: string };
    igr?: { push: (...c: unknown[]) => number; consent?: () => { analytics?: boolean }; flush?: () => void };
    __igrWidgets?: { widgets?: WidgetCfg[]; consents?: ConsentText[]; theme?: StoreTheme; rewards?: Record<string, unknown>; referral?: Record<string, unknown> };
    __igrW?: { r: Record<string, Renderer>; x?: Ctx; started?: boolean; h?: Record<string, Placed>; page?: AbortSignal; turn?: typeof turn };
}

const W = window as unknown as RW;
const FREQ = '_igr_wf';

/** Paquete que trae el renderizador de cada tipo de widget o slot. */
export const CHUNKS: Record<string, string> = {
    popup: 'capture',
    bar: 'capture',
    teaser: 'capture',
    two_step: 'capture',
    spin_wheel: 'wheel',
    quiz: 'quiz',
    referral_welcome: 'capture',
    form: 'capture',
    wa_widget: 'wa',
    reco: 'commerce',
    bis: 'commerce',
    points: 'commerce',
    banner: 'notice',
    reviews: 'reviews',
    loyalty: 'loyalty',
    program: 'loyalty',
    rewards: 'loyalty',
    thankyou: 'survey',
    quote: 'quote',
    web_chat: 'chat',
    chat_check: 'verify', // la tarjeta para comprobar quién es (0.90.0): la pide el chat, y solo cuando hace falta
    // Conversión en la tienda (0.55.0, plugin 0.1.18).
    store_bar: 'store',
    sticky_buy: 'store',
    cart_suggest: 'store',
    popularity: 'store',
};

/*
 * Solo en una web sin nuestro plugin (0.95.0, `__WEB__`): la página en la que se está (al pasar a otra, lo que se armó en ella deja de valer), los
 * espacios ya pintados, si ya se oyen los clics y lo que se ha visto sin permiso para guardarlo.
 */
let life = __WEB__ ? new AbortController() : null;
const painted = __WEB__ ? new WeakSet<Element>() : null;
let heard = false;
const mem: Record<string, Freq> = {};

function cookie(name: string): string | null {
    const m = document.cookie.match('(?:^|; )' + name + '=([^;]*)');
    try {
        return m ? decodeURIComponent(m[1] as string) : null;
    } catch {
        return null;
    }
}

function reg(): NonNullable<RW['__igrW']> {
    return (W.__igrW = W.__igrW || { r: {} });
}

function consented(): boolean {
    try {
        return !!W.igr?.consent?.().analytics;
    } catch {
        return false;
    }
}

/** Frecuencia en localStorage con consentimiento de analítica; si no, solo en esta sesión. */
function freqStore(): Storage | null {
    try {
        return consented() ? localStorage : sessionStorage;
    } catch {
        return null;
    }
}
function freqAll(): Record<string, Freq> {
    try {
        const v = JSON.parse(freqStore()?.getItem(FREQ) || '{}') as Record<string, Freq>;
        if (__WEB__) return { ...v, ...mem };
        return v && typeof v === 'object' ? v : {};
    } catch {
        return __WEB__ ? { ...mem } : {};
    }
}

function touches(): { utm?: Record<string, string>; referral_code?: string }[] {
    try {
        const s = JSON.parse(cookie('_igr_src') || '{}') as Record<string, { utm?: Record<string, string>; referral_code?: string }>;
        return [s['l'], s['f']].filter(Boolean) as { utm?: Record<string, string>; referral_code?: string }[];
    } catch {
        return [];
    }
}

function urlRef(): string | null {
    const r = new URL(location.href).searchParams.get('ref');
    return r && /^[A-Za-z0-9_-]{3,32}$/.test(r) ? r : null;
}

export function env(): Env {
    const url = new URL(location.href);
    const now: Record<string, string> = {};
    url.searchParams.forEach((v, k) => {
        if (k.indexOf('utm_') === 0) now[k.slice(4)] = v.toLowerCase();
    });
    const lower = (u?: Record<string, string>): Record<string, string> => {
        const o: Record<string, string> = {};
        for (const k in u || {}) o[k] = String(u?.[k]).toLowerCase();
        return o;
    };
    let coarse = false;
    try {
        coarse = matchMedia('(pointer:coarse)').matches;
    } catch {
        /* sin matchMedia */
    }
    return {
        pageType: W.igrPage?.type || 'other',
        path: location.pathname,
        device: device(innerWidth, coarse),
        utm: [now].concat(touches().map((t) => lower(t.utm))),
        ref: urlRef() || touches().map((t) => t.referral_code).filter(Boolean)[0] || null,
        cart: Number(cookie('_igr_ct')) || 0,
    };
}

/** Los botones flotantes de la página: su orden, el botón y lo más alto de su grupo (en WhatsApp, el de llamar). */
const pile: [number, HTMLElement, HTMLElement][] = [];

/**
 * Los botones flotantes no se tapan (0.84.0): el que cae sobre otro sube lo justo con `--igs` en su `<igr-w>`, que suman sus
 * estilos. El orden es fijo (chat, WhatsApp, recompensas, quiz, recordatorio) y no el de carga: no cambian de lugar entre
 * páginas. Se mide con `offset*` porque las animaciones no lo mueven.
 */
function restack(): void {
    const used: [number, number, number, number][] = [];
    for (const [, el, top] of pile.sort((a, b) => a[0] - b[0])) {
        const host = (el.getRootNode() as ShadowRoot).host as HTMLElement | undefined;
        if (!host || !el.offsetHeight) continue;
        host.style.setProperty('--igs', '0px');
        const low = (e: HTMLElement): number => parseFloat(getComputedStyle(e).bottom) || 0;
        const left = el.offsetLeft;
        const right = left + el.offsetWidth;
        const from = low(el);
        const tall = low(top) + top.offsetHeight - from;
        let at = from;
        for (const u of used) if (u[0] < right + 8 && u[1] > left - 8 && u[2] < at + tall + 8 && u[3] > at - 8) at = u[3] + 10;
        host.style.setProperty('--igs', at - from + 'px');
        used.push([left, right, at, at + tall]);
        used.sort((a, b) => a[2] - b[2]);
    }
}

function stack(n: number, el: HTMLElement, top = el): void {
    if (__WEB__ && pile.some((b) => b[1] === el)) return;
    pile.push([n, el, top]);
    // Avisa al pintarse, al cambiar de tamaño y al quitarse; el lado puede cambiar con el ancho de la ventana.
    if (typeof ResizeObserver === 'function') new ResizeObserver(restack).observe(el);
    else restack();
    addEventListener('resize', restack);
}

/** Sin permiso, de qué página se trata y nada más. Hay webs que lo dicen en la consulta (`producto.php?id=88`), y el agente lo necesita para responder. */
function bareUrl(): string {
    const url = cleanUrl(location.href);
    for (const k of Array.from(url.searchParams.keys())) if (!ID.test(k)) url.searchParams.delete(k);
    url.hash = '';
    return url.href;
}

/** Contexto que se comparte con los paquetes. */
export function makeCtx(base: string): Ctx {
    const cfg = W.igrConfig || {};
    const data = W.__igrWidgets || {};
    const qs = (q: Record<string, unknown> = {}): string => {
        const p: string[] = [];
        for (const k in q) {
            const v = q[k];
            if (v !== undefined && v !== null && v !== '') p.push(encodeURIComponent(k) + '=' + encodeURIComponent(String(v)));
        }
        return p.length ? '?' + p.join('&') : '';
    };
    const parse = <T>(r: Response): Promise<Res<T>> =>
        r
            .json()
            .catch(() => null)
            .then((d) => ({ status: r.status, data: (d || {}) as T }));
    // Con tiempo máximo (0.84.0): si el hub no contesta, responde como sin red y cada widget recoge su espacio.
    const ask = <T>(path: string, ms: number, init?: RequestInit): Promise<Res<T>> => {
        const c = new AbortController();
        const t = setTimeout(() => c.abort(), ms);
        return fetch(base + path, { credentials: 'omit', signal: c.signal, ...init })
            .then((r) => parse<T>(r))
            .catch(() => ({ status: 0, data: {} as T }))
            .then((r) => {
                clearTimeout(t);
                return r;
            });
    };
    const x: Ctx = {
        base,
        currency: cfg.currency || 'COP',
        pageType: W.igrPage?.type || 'other',
        aid: () => (consented() ? cookie('_igr_aid') : null),
        token: () => W.igrUser?.token,
        ref: () => env().ref,
        track: (name, w) => {
            const p = __WEB__ && name === 'widget.shown' && placed(w.id);
            if (__WEB__ && p) p.seen = true;
            try {
                W.igr?.push(['track', name, { widget_id: w.id.slice(0, 64), variant: w.variant ? w.variant.slice(0, 32) : null, kind: w.kind.slice(0, 40) }]);
            } catch {
                /* sin tracker */
            }
        },
        mark: (w, what) => {
            const all = freqAll();
            let f: Freq = all[w.id] || {};
            const now = Date.now();
            if (what === 'view') {
                f.v = (f.v || 0) + 1;
                f.t = now;
                if (w.variant) f.k = w.variant;
            } else if (what === 'submit') f.s = now;
            // Se quedó sin su cupón (0.84.0): le sale otra vez, y si entonces lo cierra vuelve a la frecuencia de siempre.
            else if (what === 'again') f = { k: f.k, r: 1 };
            else {
                f.c = now;
                delete f.r;
            }
            all[w.id] = f;
            if (__WEB__) {
                if (what === 'close') delete (reg().h as Record<string, Placed>)[w.id];
                // Sin permiso, verlo no deja nada guardado. Cerrarlo o enviarlo sí, en esta visita: es lo que la persona pidió, y si no le volvería a salir.
                if (what === 'view' && !consented()) return void (mem[w.id] = f);
                delete mem[w.id];
            }
            try {
                freqStore()?.setItem(FREQ, JSON.stringify(all));
            } catch {
                /* sin almacenamiento */
            }
            if (what === 'close' && MODAL.indexOf(w.kind) >= 0) busy = false;
        },
        get: <T>(path: string, q?: Record<string, unknown>) => ask<T>(path + qs(q), 6e3),
        post: <T>(path: string, body: Record<string, unknown>) => ask<T>(path, 2e4, { method: 'POST', body: JSON.stringify(body), headers: { 'Content-Type': 'text/plain;charset=UTF-8' } }),
        need,
        stack,
        // Sin claves de pedido, tokens ni correos en la consulta, igual que el tracker (0.67.0, G7).
        pageUrl: () => (consented() ? cleanUrl(location.href).href : __WEB__ ? bareUrl() : location.origin + location.pathname),
        widget: (id) => (data.widgets || []).find((w) => w && w.id === id),
        live: (w): Live => {
            const aid = x.aid();
            const v = pickVariant(w, aid ? aid + ':' + w.id : null, freqAll()[w.id]?.k);
            return { id: w.id, kind: w.kind, variant: v ? v.key : null, content: { ...(w.content || {}), ...(v?.content || {}) }, design: { ...(w.design || {}), ...(v?.design || {}) }, raw: w };
        },
        consents: Array.isArray(data.consents) ? data.consents : [],
        theme: data.theme,
        waRef: cfg.waRef,
        flush: () => {
            try {
                W.igr?.push(['flush']);
            } catch {
                /* sin tracker */
            }
        },
    };
    return x;
}

let x: Ctx;
let busy = false;
const shown: Record<string, boolean> = {};
const loading: Record<string, Promise<void>> = {};

function chunkUrl(name: string): string {
    const js = W.igrConfig?.widgetsJs || '';
    return js.replace(/igr-widgets\.js/, 'igr-w-' + name + '.js');
}

/** Descarga el paquete del tipo (una vez) si su renderizador no está registrado. */
export function need(kind: string): Promise<Renderer | undefined> {
    const have = reg().r[kind];
    if (have) return Promise.resolve(have);
    const name = CHUNKS[kind];
    if (!name) return Promise.resolve(undefined);
    loading[name] =
        loading[name] ||
        new Promise<void>((ok) => {
            const s = document.createElement('script');
            s.async = true;
            s.src = chunkUrl(name);
            s.onload = s.onerror = () => ok();
            document.head.appendChild(s);
        });
    return loading[name].then(() => reg().r[kind]);
}

/** `false` si no hay paquete, falla o todavía no se ve (el renderizador devolvió `false` y contará su vista al aparecer). */
function run(kind: string, host: HTMLElement | null, live: Live | null, ctx: Record<string, unknown>): Promise<boolean> {
    const here = __WEB__ && (life as AbortController).signal;
    return need(kind).then((fn) => {
        // Llegó cuando la web ya estaba en otra página.
        if (__WEB__ && (host ? !host.isConnected : (here as AbortSignal).aborted)) return false;
        if (!fn) return false;
        try {
            return fn(host, live, x, ctx) !== false;
        } catch {
            return false;
        }
    });
}

/** Muestra un widget flotante (o al hacer clic en `[data-igr-open]`). */
export function show(w: WidgetCfg, forced = false): void {
    const here = __WEB__ && (life as AbortController).signal;
    const modal = MODAL.indexOf(w.kind) >= 0;
    if ((shown[w.id] && !forced) || (modal && busy)) return;
    shown[w.id] = true;
    if (modal) busy = true;
    const live = x.live(w);
    void run(w.kind, null, live, { asked: forced }).then((ok) => {
        if (ok) {
            x.mark(live, 'view');
            x.track('widget.shown', live);
        } else if (modal && !(__WEB__ && (here as AbortSignal).aborted)) busy = false;
    });
}

let visitorP: Promise<Visitor> | undefined;
function visitor(): Promise<Visitor> {
    const aid = x.aid();
    visitorP = visitorP || x.get<Visitor>('visitor.json', aid ? { aid } : {}).then((r) => (r.status === 200 && r.data ? r.data : {}));
    return visitorP;
}

/** Widgets con el disparador «al hacer clic en un elemento»: el selector guardado y el widget (un solo oyente, en `start`). */
const clicks: [string, WidgetCfg][] = [];

/**
 * Botón flotante para un widget de clic sin selector ni un elemento con su `data-igr-open` en la página (el «Quiz de
 * productos» de fábrica): con el acento del widget y su texto (legibles desde el hub), abajo a la izquierda o a la derecha.
 */
function launcher(w: WidgetCfg): void {
    const { design: d, content: c } = x.live(w);
    const host = document.createElement('igr-w');
    const css = document.createElement('style');
    const b = document.createElement('button');
    css.textContent =
        ':host{all:initial;font-family:inherit}button{position:fixed;bottom:calc(16px + var(--igb,0px) + var(--igs,0px));' +
        (d.position === 'right' ? 'right' : 'left') +
        ':16px;z-index:2147482998;max-width:calc(100% - 32px);padding:12px 20px;border:0;border-radius:99px;font:inherit;font-weight:600;cursor:pointer;box-shadow:0 6px 20px rgba(0,0,0,.25);background:' +
        (d.accent || '#1d4ed8') +
        ';color:' +
        (d.accent_text || '#fff') +
        '}button:focus-visible{outline:3px solid #2563eb;outline-offset:2px}';
    b.textContent = c.teaser || c.title || 'Abrir';
    b.setAttribute('aria-haspopup', 'dialog');
    b.onclick = () => show(w, true);
    host.setAttribute('data-igr-w', 'launcher');
    host.attachShadow({ mode: 'open' }).append(css, b);
    document.body.appendChild(host);
    stack(3, b);
}

const t0 = Date.now();

/**
 * ¿Abrir algo encima estorba (0.84.0)? La persona escribe (en la página, en el chat o dentro de un `iframe`), tiene el chat
 * abierto o le falta responder el aviso de cookies propio (hasta 15 segundos: hay quien no lo responde nunca). Un campo que
 * el tema enfoca solo al cargar no cuenta: la persona todavía no ha tocado nada.
 */
function occupied(): boolean {
    if (document.querySelector('[data-igr-banner]') && Date.now() - t0 < 15e3) return true;
    if (document.querySelector('[data-igr-w=chat]')?.shadowRoot?.querySelector('.on')) return true;
    if (navigator.userActivation && !navigator.userActivation.hasBeenActive) return false;
    let a = document.activeElement;
    while (a?.shadowRoot?.activeElement) a = a.shadowRoot.activeElement;
    return !!a && (/^(TEXTAREA|SELECT|IFRAME)$/.test(a.tagName) || (a.tagName === 'INPUT' && !/^(checkbox|radio|submit|button|reset|image|range|file|color)$/.test((a as HTMLInputElement).type)) || (a as HTMLElement).isContentEditable);
}

/** Disparadores: tiempo, scroll, intención de salida (escritorio) o de volver atrás (celular), inmediato o clic. */
function arm(w: WidgetCfg, fire: () => void): void {
    const here = __WEB__ && (life as AbortController).signal;
    const tr = w.targeting?.trigger || {};
    const val = Number(tr.value) || 0;
    let once = false;
    const go = (): void => {
        if (once || (__WEB__ && (here as AbortSignal).aborted)) return;
        // Un popup espera a que la persona termine; la intención de salida no se gasta: sirve la siguiente.
        if (MODAL.indexOf(w.kind) >= 0 && occupied()) {
            if (tr.type !== 'exit_intent') setTimeout(go, 2e3);
            return;
        }
        once = true;
        fire();
    };
    if (tr.type === 'click') {
        const sel = typeof tr.value === 'string' ? tr.value.trim() : '';
        if (sel) {
            try {
                document.querySelector(sel);
                clicks.push([sel, w]);
            } catch {
                /* selector inválido: no se arma */
            }
        } else if (!Array.prototype.some.call(document.querySelectorAll('[data-igr-open]'), (e: Element) => e.getAttribute('data-igr-open') === w.id) && freqAllows(freqAll()[w.id], w.targeting, w.kind, Date.now())) launcher(w);
        return;
    }
    if (tr.type === 'time') setTimeout(go, val * 1000);
    else if (tr.type === 'scroll') {
        const onScroll = (): void => {
            if (__WEB__ && (here as AbortSignal).aborted) return removeEventListener('scroll', onScroll);
            const max = document.documentElement.scrollHeight - innerHeight;
            if (max <= 0 || (scrollY / max) * 100 >= (val || 50)) {
                removeEventListener('scroll', onScroll);
                go();
            }
        };
        addEventListener('scroll', onScroll, { passive: true });
        onScroll();
    } else if (tr.type === 'exit_intent') {
        const start = Date.now();
        if (env().device === 'desktop') {
            document.addEventListener('mouseout', (e) => {
                if (!e.relatedTarget && e.clientY <= 0 && Date.now() - start > 3000) go();
            });
        } else {
            // Celular: subir rápido después de haber bajado (camino a la barra de direcciones o a «atrás»).
            let maxY = 0;
            let lastY = scrollY;
            let lastT = Date.now();
            addEventListener(
                'scroll',
                () => {
                    const y = scrollY;
                    const t = Date.now();
                    maxY = Math.max(maxY, y);
                    if (t - start > 3000 && maxY > innerHeight * 0.5 && lastY - y > innerHeight * 0.2 && t - lastT < 250) go();
                    if (t - lastT > 100) {
                        lastY = y;
                        lastT = t;
                    }
                },
                { passive: true },
            );
        }
    } else setTimeout(go, 0);
}

/** Evalúa un widget flotante y, si aplica, arma su disparador (el de clic, sin frecuencia: lo pidió la persona). */
export function consider(w: WidgetCfg, e: Env = env()): void {
    const f = freqAll()[w.id];
    if (!staticMatch(w, e) || (w.targeting?.trigger?.type !== 'click' && !freqAllows(f, w.targeting, w.kind, Date.now()))) return;
    // A quien se quedó sin su cupón no se le mira si ya es suscriptor: lo es porque lo pidió aquí.
    if (f?.r || !needsVisitor(w)) arm(w, () => show(w));
    else
        void visitor().then((v) => {
            if (visitorMatch(w, v)) arm(w, () => show(w));
        });
}

function slots(): void {
    const list = W.__igrWidgets?.widgets || [];
    document.querySelectorAll<HTMLElement>('[data-igr-slot]').forEach((slot) => {
        // Una web que guarda la página y la vuelve a poner copia los atributos, pero no lo que pintamos: ahí la marca no sirve.
        if (__WEB__ ? painted?.has(slot) : slot.getAttribute('data-igr-done')) return;
        if (__WEB__) painted?.add(slot);
        else slot.setAttribute('data-igr-done', '1');
        const kind = slot.getAttribute('data-igr-slot') || '';
        let ctx: Record<string, unknown> = {};
        try {
            ctx = JSON.parse(slot.getAttribute('data-igr-ctx') || '{}') as Record<string, unknown>;
        } catch {
            ctx = {};
        }
        if (kind === 'thankyou') {
            const sv = list.find((w) => w && w.kind === 'hdyhau_survey' && (w.slot || 'thankyou') === 'thankyou');
            const rf = W.__igrWidgets?.referral;
            if (sv || rf) void run('thankyou', slot, null, { widget: sv, referral: rf });
            return;
        }
        if (kind === 'form' || kind === 'quiz') {
            const w = x.widget(String(ctx['widgetId'] || ''));
            if (!w) {
                slot.style.minHeight = '0';
                slot.hidden = true;
                return;
            }
            const live = x.live(w);
            // El slot `form` puede traer una ruleta (igr-w-wheel.js) o un formulario (igr-w-capture.js).
            const rk = kind === 'quiz' || w.kind === 'quiz' ? 'quiz' : w.kind === 'spin_wheel' ? 'spin_wheel' : 'form';
            void run(rk, slot, live, ctx).then((ok) => {
                if (ok) {
                    x.mark(live, 'view');
                    x.track('widget.shown', live);
                }
            });
            return;
        }
        if (CHUNKS[kind] && kind !== 'wallet') void run(kind, slot, null, ctx);
    });
}

/**
 * La web pasó a otra página sin recargar (0.95.0): los widgets siguen sus reglas como si hubiera cargado de cero. Sin `data` (el hub no respondió), con
 * los que había. En el pago no queda nada a la vista.
 */
function turn(data: RW['__igrWidgets'] | null | undefined, type: string): void {
    const r = reg();
    if (data) W.__igrWidgets = data;
    life?.abort();
    life = new AbortController();
    r.page = life.signal;
    clicks.length = 0;
    visitorP = undefined;
    busy = false;
    for (const id in shown) delete shown[id];
    document.querySelectorAll('[data-igr-w=launcher]').forEach((e) => e.remove());
    r.started = false;
    if (type === 'checkout') keep([]);
    else start();
    for (let i = pile.length; i--; ) if (!pile[i]?.[1].isConnected) pile.splice(i, 1);
}

/** Los que ya están puestos: el que vale en la página nueva sigue y cuenta otra vista (uno abierto, no); el que no, se va sin contar un cierre. */
function keep(list: WidgetCfg[], e?: Env): void {
    const all = reg().h as Record<string, Placed>;
    for (const id in all) {
        const p = all[id] as Placed;
        const w = list.find((w) => w.id === id);
        const open = !!p.host.shadowRoot?.querySelector('.dl');
        if (w && e && staticMatch(w, e) && (open || freqAllows(freqAll()[id], w.targeting, w.kind, Date.now()))) {
            shown[id] = true;
            // La web cambió todo el cuerpo de la página: vuelve a su sitio con lo que tenía.
            if (!p.host.isConnected) document.body.appendChild(p.host);
            const mine = p.turn?.(true);
            if (open) busy = busy || MODAL.indexOf(w.kind) >= 0;
            else if (p.seen) {
                const live = x.live(w);
                x.mark(live, 'view');
                x.track('widget.shown', live);
            } else if (!mine) p.wait?.();
        } else if (!p.turn?.(false)) {
            p.host.remove();
            delete all[id];
        }
    }
}

export function start(): void {
    const cfg = W.igrConfig;
    const r = reg();
    if (r.started || !cfg?.widgetsUrl || (W.igrPage?.type || '') === 'checkout') return;
    r.started = true;
    // Los que ya están puestos guardan este contexto: en la página nueva se actualiza el mismo.
    if (__WEB__) x = r.x = Object.assign(r.x || {}, makeCtx(cfg.widgetsUrl.replace(/widgets\.json(\?.*)?$/, '')));
    else x = r.x = makeCtx(cfg.widgetsUrl.replace(/widgets\.json(\?.*)?$/, ''));
    slots();
    // Hay webs que pintan la página por partes.
    if (__WEB__) for (const ms of [500, 2e3, 5e3]) setTimeout(slots, ms);
    // El botón de recompensas (W6): con Mi cuenta en el plugin, en toda página menos donde ya está «Mis recompensas».
    const rw = W.__igrWidgets?.rewards;
    if (rw && cfg.account && !document.querySelector('[data-igr-slot=loyalty],[data-igr-slot=program]')) void run('rewards', null, null, rw);
    const e = env();
    const floating = (W.__igrWidgets?.widgets || []).filter((w) => w && typeof w.id === 'string' && !w.slot && OVERLAY.indexOf(w.kind) >= 0);
    // Una sola burbuja: con el chat de la web y WhatsApp dentro, el botón de WhatsApp aparte no se muestra.
    const chatWa = floating.some((w) => w.kind === 'web_chat' && w.content?.whatsapp && w.chat?.whatsapp_number && staticMatch(w, e));
    if (__WEB__) keep(floating.filter((w) => !(chatWa && w.kind === 'wa_widget')), e);
    for (const w of floating) if (!(chatWa && w.kind === 'wa_widget')) consider(w, e);
    if (__WEB__) {
        if (heard) return;
        heard = true;
    }
    // Un solo oyente por carga: `data-igr-open="wg_…"` y los selectores del disparador de clic.
    document.addEventListener('click', (ev) => {
        const el = ev.target instanceof Element ? ev.target : null;
        const t = el?.closest('[data-igr-open]');
        let w = t ? x.widget(t.getAttribute('data-igr-open') || '') : undefined;
        let stop = !!t;
        if (!w && el) {
            for (const [sel, cw] of clicks) {
                const m = el.closest(sel);
                if (m) {
                    w = cw;
                    // Un enlace que solo abre el widget («#», vacío o javascript:) no navega; un botón de la tienda (agregar al carrito) sigue haciendo lo suyo.
                    const href = m.closest('a')?.getAttribute('href');
                    stop = href != null && /^(#|javascript:|$)/i.test(href.trim());
                    break;
                }
            }
        }
        if (w && OVERLAY.indexOf(w.kind) >= 0) {
            if (stop) ev.preventDefault();
            show(w, true);
        }
    });
}

if (__WEB__) {
    const r = reg();
    r.h = {};
    r.page = life?.signal;
    r.turn = turn;
}
try {
    start();
} catch {
    /* nunca hacia la página */
}
