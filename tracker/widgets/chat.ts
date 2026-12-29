/*
 * Chat de la web con el mismo agente (igr-w-chat.js, docs/diseno/chat-web.md §2, §4, §5 y §7): burbuja y panel en
 * Shadow DOM (pantalla completa en el celular), inicio con el saludo, las preguntas sugeridas y WhatsApp, mensajes
 * agrupados con avatar, hora y «escribiendo», productos y carrito como tarjetas, opciones para tocar, las fotos y los PDF
 * que manda el negocio (0.32.0, `v=3`), la tarjeta para dejar el contacto, «¿Cómo te atendimos?» al cerrar, tema claro u
 * oscuro y un sonido suave.
 *
 * Mensajes por consulta al ritmo de `poll_ms` (nada con la pestaña oculta ni sin conversación) y, desde la 0.72.0 (§9),
 * con una conexión abierta que avisa cuándo consultar (sin ella, o si se corta, sigue al ritmo). `{token, cursor, unread}`
 * en `localStorage` solo con conversación (sin él, mientras la página esté abierta), reintento con el mismo `client_id`
 * y `401` → chat nuevo. El texto se pinta con nodos del DOM (nunca como HTML): `*negrita*`, `_cursiva_` y enlaces http(s).
 *
 * A la medida (0.59.0, plugin 0.1.21, chat-web.md §8): el botón (ícono, imagen, tamaño, forma, colores, sombra,
 * animación, contador), la ventana (ancho, alto, esquinas, fuente, cabecera y burbujas), el estado según el horario, los
 * textos de las tarjetas, cuándo aparece o se abre solo y el lado y la separación en el celular. Todo llega del hub como
 * variables CSS o llaves que solo se aplican (lib/launcher.ts); sin ellas se ve como antes.
 *
 * Comprobar quién es (0.90.0, plugin 0.1.31, chat-web.md §10): la tarjeta va en `igr-w-verify.js` y solo baja con el chat
 * abierto y algo que comprobar. Aquí queda lo que toca la conversación: el código nuevo del chat, las otras pestañas y el
 * chat bloqueado cuando lo comprobado vence.
 */
import { h, loc, money, overlayHost, place, pageSignal, placed, register, safeUrl, uid } from './lib/dom';
import { appear, cssVars, nudge, NUDGE_CSS, when } from './lib/launcher';
import type { ChatCfg, ChatCheck, CheckAnswer, ConsentText, Res } from './lib/types';
import { waGreeting, waLink } from './lib/wa';

interface Saved {
    token: string | null;
    cursor: string | null;
    unread: number;
    mute?: boolean;
    k?: number;
}
interface Card {
    kind: string;
    url: string;
    title?: string;
    image?: string;
    price?: string;
    regular_price?: string;
    plus_tax?: boolean;
    currency?: string;
    out_of_stock?: boolean;
}
interface Msg {
    id: string;
    from: string;
    name?: string | null;
    text: string;
    at?: string | null;
    options?: { n: number; title: string }[];
    cards?: Card[];
    /** 0.32.0: la foto o el PDF que mandó el negocio, con un enlace firmado del hub. */
    media?: { type: string; url: string; name?: string | null };
}
interface Agent {
    name?: string;
    kind?: string;
}
interface Poll {
    messages?: Msg[];
    cursor?: string;
    typing?: boolean;
    status?: string;
    agent?: Agent | null;
    poll_ms?: number;
    rated?: boolean;
    known?: boolean;
    /** 0.72.0: la dirección de la conexión abierta (`v=4`), o null si no aplica. */
    live?: string | null;
    /** 0.90.0 (`v=5`): lo que hay que comprobar ahora, o null. Un hub de antes no lo manda. */
    check?: ChatCheck | null;
}
interface Sent {
    chat_token?: string;
    message?: { id?: string; text?: string };
    cursor?: string;
    check?: ChatCheck | null;
    /** 0.84.0: muchas personas en la misma red; este sello vuelve en `human` cuando la persona lo confirma con un toque. */
    verify?: string | null;
}

const W = window as unknown as {
    igrConfig?: { siteId?: string };
    igrPage?: { objectId?: unknown; objectType?: string; product?: { id?: unknown } };
    igr?: { push: (...c: unknown[]) => number };
    AudioContext?: typeof AudioContext;
    webkitAudioContext?: typeof AudioContext;
};
const SEEN = 'igr_chat_p';

const DK = '--bg:#1c1c21;--in:#2a2a31;--tx:#f4f4f5;--mt:#a7a7b1;--bd:#34343c;--ib:#74747e;--er:#fca5a5';
const CSS =
    ':host{all:initial;font-family:inherit;font-size:15px;line-height:1.45}*{box-sizing:border-box}h2,p{margin:0}' +
    'button,input,textarea{font:inherit;color:inherit}button{cursor:pointer;border:0;background:none;padding:0}a{color:inherit}' +
    ':focus-visible{outline:2px solid #2563eb;outline-offset:2px}textarea:focus-visible{outline:0}[hidden]{display:none!important}' +
    '.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}' +
    '.o{--bg:#fff;--in:#f0f0f3;--tx:#18181b;--mt:#5d5f6b;--bd:#e5e5ea;--ib:#8a8c97;--er:#b91c1c;--y:calc(var(--ob) + var(--igb,0px));--x:var(--os);color:var(--tx);font-family:var(--ff,inherit)}' +
    '.dk{' +
    DK +
    '}@media (prefers-color-scheme:dark){.au{' +
    DK +
    '}}' +
    // Burbuja: redonda o con texto; el ícono pasa a una X con el chat abierto.
    // Desde la 0.59.0, tamaño (`--bs`), radio (`--br`), colores (`--lb`, `--lf`), sombra (`--sh`) e imagen del hub.
    '.b{position:fixed;bottom:var(--y);right:var(--x);z-index:2147482999;display:flex;align-items:center;gap:8px;height:var(--bs,60px);min-width:var(--bs,60px);padding:0 20px 0 16px;border-radius:var(--br,999px);background:var(--lb,var(--c));color:var(--lf,var(--f));font-weight:600;box-shadow:var(--sh,0 10px 28px rgba(0,0,0,.22),0 2px 6px rgba(0,0,0,.12));transition:transform .2s}' +
    '.b:hover{transform:scale(1.05)}.b svg{width:calc(var(--bs,60px)*.467);height:calc(var(--bs,60px)*.467);fill:currentColor;flex:none}.i,.on .b{width:var(--bs,60px);padding:0;justify-content:center}.c2,.on .c1,.on .lb{display:none}.on .c2{display:block}' +
    '.b img{flex:none;width:36px;height:36px;border-radius:50%;object-fit:cover}.i img{width:100%;height:100%;border-radius:inherit}' +
    '.n{position:absolute;top:-3px;right:-3px;min-width:22px;height:22px;padding:0 6px;border:2px solid #fff;border-radius:11px;background:#dc2626;color:#fff;font-size:11px;font-weight:700;line-height:18px;text-align:center}' +
    '.p{position:fixed;bottom:calc(var(--y) + var(--bs,60px) + 14px);right:var(--x);z-index:2147483000;display:flex;flex-direction:column;width:var(--pw,384px);max-width:calc(100vw - 24px);height:var(--ph,640px);max-height:calc(100vh - var(--y) - var(--bs,60px) - 36px);background:var(--bg);color:var(--tx);border-radius:var(--pr,20px);overflow:hidden;box-shadow:0 24px 64px rgba(0,0,0,.24),0 4px 14px rgba(0,0,0,.1);transform-origin:100% 100%}' +
    '.l .b,.l .p,.l .t{right:auto;left:var(--x)}.l .p{transform-origin:0 100%}' +
    // Cabecera: compacta en la conversación; alta, del color de la marca y con el título en el inicio.
    '.hd{position:relative;display:flex;flex-wrap:wrap;align-items:center;gap:10px;padding:12px 8px 12px 14px;border-bottom:1px solid var(--bd)}.hd>div{flex:1;min-width:0}' +
    '.hd h2{font-size:15px;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.hd p{font-size:12.5px;color:var(--mt)}' +
    '.he{display:none;flex-basis:100%;margin:12px 0 4px;font-size:24px;line-height:1.2}' +
    // La cabecera del inicio (y en la conversación con `header_always`): el degradado de la marca o la del hub (`--hb`, `--hf`).
    '.hm .hd,.ha .hd{background:var(--hb,linear-gradient(150deg,var(--c),var(--c2)));color:var(--hf,var(--f));border:0}.hm .hd{padding:18px 8px 20px 20px}.hm .hd p,.ha .hd p{color:inherit}.hm .he{display:block}.hm .hd .av,.ha .hd .av{box-shadow:0 0 0 2px var(--hf,var(--f))}' +
    '.ib{display:flex;align-items:center;justify-content:center;flex:none;width:36px;height:36px;border-radius:10px}.ib:hover{background:rgba(128,128,128,.16)}.ib svg{width:20px;height:20px;fill:currentColor}' +
    '.av{position:relative;flex:none;display:flex;align-items:center;justify-content:center;width:38px;height:38px;border-radius:50%;background:var(--c);color:var(--f);font-weight:600}.av img{width:100%;height:100%;border-radius:50%;object-fit:cover}' +
    '.dt{position:absolute;right:-1px;bottom:-1px;width:11px;height:11px;border:2px solid var(--bg);border-radius:50%;background:#22c55e}.dz{background:#a1a1aa}' +
    '.mu{position:absolute;top:60px;right:10px;z-index:3;min-width:230px;padding:6px;border:1px solid var(--bd);border-radius:14px;background:var(--bg);box-shadow:0 14px 36px rgba(0,0,0,.2)}' +
    '.mu a,.mu button{display:block;width:100%;padding:10px 12px;border-radius:9px;text-align:left;text-decoration:none;font-size:14px}.mu a:hover,.mu button:hover,.cp button:hover{background:var(--in)}' +
    // Conversación.
    '.ls{flex:1;overflow-y:auto;overscroll-behavior:contain;display:flex;flex-direction:column;gap:4px;padding:14px 14px 6px}.ls>*{flex-shrink:0}' +
    '.dy{align-self:center;margin:10px 0 4px;font-size:12px;font-weight:500;color:var(--mt)}' +
    '.nm{display:flex;align-items:center;gap:7px;margin:10px 0 2px;font-size:12.5px;color:var(--mt)}.nm .av{width:24px;height:24px;font-size:11px}' +
    '.m{align-self:flex-start;max-width:84%;padding:9px 13px;border-radius:18px 18px 18px 6px;background:var(--ab,var(--in));color:var(--af,var(--tx));font-size:14.5px;white-space:pre-wrap;overflow-wrap:anywhere}' +
    '.v{align-self:flex-end;border-radius:18px 18px 6px 18px;background:var(--vb,var(--c));color:var(--vf,var(--f))}.tm{float:right;margin:7px 0 -3px 10px;font-size:11px;line-height:1;opacity:.75}.v .tm{opacity:1}.f{opacity:.6}' +
    '.mi{display:block;align-self:flex-start;max-width:72%;border-radius:16px;overflow:hidden;background:var(--in)}.mi img{display:block;max-width:100%;max-height:260px;object-fit:cover}' +
    '.fl{align-self:flex-start;display:flex;align-items:center;gap:8px;max-width:84%;padding:10px 14px;border:1px solid var(--bd);border-radius:14px;font-size:14px;text-decoration:none}.fl b{font-weight:500;overflow-wrap:anywhere}' +
    '.r{align-self:flex-end;font-size:12.5px;color:var(--er);text-decoration:underline}' +
    '.ty{display:flex;gap:4px;align-self:flex-start;width:max-content;margin:2px 14px 6px;padding:13px 14px;border-radius:18px 18px 18px 6px;background:var(--ab,var(--in))}.ty i{width:7px;height:7px;border-radius:50%;background:var(--mt);opacity:.5}' +
    '.cp{display:flex;flex-wrap:wrap;justify-content:flex-end;gap:6px;margin:6px 0 2px}.cp button{padding:7px 13px;border:1.5px solid var(--c);border-radius:18px;background:var(--bg);font-size:14px;line-height:1.3;text-align:left}' +
    // Tarjetas de producto y de carrito o pago.
    '.cs{display:flex;gap:10px;overflow-x:auto;scroll-snap-type:x mandatory;margin:4px -14px;padding:2px 14px 6px;scrollbar-width:none}' +
    '.cd{position:relative;flex:none;display:flex;flex-direction:column;width:208px;border:1px solid var(--bd);border-radius:16px;overflow:hidden;background:var(--bg);text-decoration:none;scroll-snap-align:start}.cd:only-child{width:240px}' +
    '.cd img,.ph{display:block;width:100%;height:150px;object-fit:cover;background:var(--in)}.cd b{margin:10px 12px 2px;font-size:14px;line-height:1.3;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}' +
    '.pr{margin:0 12px 10px;font-size:14px}.pr del{margin-left:6px;font-size:12.5px;color:var(--mt)}.ag{position:absolute;top:8px;left:8px;padding:2px 8px;border-radius:8px;background:#18181b;color:#fff;font-size:12px;font-weight:600}' +
    '.go{margin:auto 12px 12px;padding:8px;border-radius:10px;background:var(--c);color:var(--f);font-size:14px;font-weight:600;text-align:center}' +
    '.cd.kt{display:grid;grid-template-columns:auto 1fr;align-items:center;width:270px;padding-top:12px}.kt b{margin:0 12px 0 10px}.kt .pr{margin:0 12px 0 10px;font-size:13px;color:var(--mt)}.kt .go{grid-column:1/-1;margin-top:12px}' +
    '.ki{grid-row:span 2;display:flex;align-items:center;justify-content:center;width:42px;height:42px;margin-left:12px;border-radius:12px;background:var(--in);font-size:22px}' +
    // Tarjetas de contacto, WhatsApp y calificación.
    '.kc{margin:8px 0;padding:14px;border:1px solid var(--bd);border-radius:16px;background:var(--bg);box-shadow:0 4px 14px rgba(0,0,0,.06)}.kc>b{display:block;font-size:15px}.kc>p:not(.e){margin:2px 0 6px;font-size:13.5px;color:var(--mt)}' +
    '.kc input:not([type=checkbox]){display:block;width:100%;margin-top:8px;padding:9px 12px;border:1px solid var(--ib);border-radius:10px;background:var(--bg);color:var(--tx)}' +
    '.ck{display:flex;gap:8px;margin:8px 0 2px;font-size:12.5px}.ck input{flex:none;margin:2px 0 0;accent-color:var(--c)}' +
    '.bt{display:block;width:100%;margin-top:10px;padding:10px;border-radius:10px;background:var(--c);color:var(--f);font-weight:600;text-align:center;text-decoration:none}.bt:disabled{opacity:.6}.wg{background:#075e54;color:#fff}' +
    '.ln{display:block;margin:8px auto 0;font-size:13px;color:var(--mt);text-decoration:underline}.e{margin-top:6px;font-size:13px;color:var(--er)}' +
    '.rt{display:flex;justify-content:space-between;margin-top:6px}.rt button{width:46px;height:46px;border-radius:12px;font-size:26px;transition:transform .15s}.rt button:hover{background:var(--in);transform:scale(1.12)}' +
    // Caja de texto.
    '.w{display:flex;align-items:flex-end;gap:8px;margin:6px 12px 8px;padding:5px 5px 5px 14px;border:1px solid var(--ib);border-radius:24px;background:var(--bg)}.w:focus-within{border-color:var(--c);box-shadow:0 0 0 1px var(--c)}' +
    'textarea{flex:1;min-height:36px;max-height:120px;padding:8px 0;border:0;resize:none;background:none;line-height:20px}' +
    '.sd{display:flex;align-items:center;justify-content:center;flex:none;width:36px;height:36px;border-radius:50%;background:var(--c);color:var(--f)}.sd:disabled{opacity:.35;cursor:default}.sd svg{width:18px;height:18px;fill:currentColor}' +
    '.ft{padding:0 12px 4px;text-align:center;font-size:11.5px;color:var(--mt)}.ft a{display:inline-block;margin:0 7px;padding:4px 0}' +
    // Vista previa sobre la burbuja (apertura cuando duda y mensajes con el chat cerrado).
    '.t{position:fixed;bottom:calc(var(--y) + var(--bs,60px) + 12px);right:var(--x);z-index:2147482999;display:flex;align-items:flex-start;gap:2px;width:300px;max-width:calc(100vw - 24px);padding:12px 6px 12px 12px;border-radius:16px;background:var(--bg);color:var(--tx);box-shadow:0 12px 36px rgba(0,0,0,.2)}' +
    '.tb{flex:1;display:flex;gap:10px;min-width:0;text-align:left}.tb b{display:block;font-size:12.5px;font-weight:500;color:var(--mt)}.tt{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;font-size:14px}.t .ib{width:28px;height:28px}' +
    '@media (max-width:600px){.o{--y:calc(var(--obm,var(--ob)) + var(--igb,0px));--x:var(--osm,var(--os))}.ml .b,.ml .t{right:auto;left:var(--x)}.mr .b,.mr .t{left:auto;right:var(--x)}.p{inset:0;width:auto;max-width:none;height:100%;height:100dvh;max-height:none;border-radius:0}.on .b{display:none}textarea{font-size:16px}.hd{padding-top:max(12px,env(safe-area-inset-top))}.p>:last-child{margin-bottom:max(8px,env(safe-area-inset-bottom))}}' +
    '@media (prefers-reduced-motion:no-preference){.b{animation:igb .4s cubic-bezier(.2,.9,.3,1.3)}.p{animation:igp .24s cubic-bezier(.2,.9,.3,1.1)}.t{animation:igp .3s ease-out}.ty i{animation:igd 1.2s infinite}.ty i:nth-child(3){animation-delay:.15s}.ty i:nth-child(4){animation-delay:.3s}' +
    '@keyframes igb{from{opacity:0;transform:scale(.4)}}@keyframes igp{from{opacity:0;transform:translateY(14px) scale(.97)}}@keyframes igd{30%{opacity:1;transform:translateY(-4px)}}}' +
    NUDGE_CSS;

const CHAT = 'M4 3h16a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z';
const X = 'M18.3 5.7a1 1 0 0 0-1.4 0L12 10.6 7.1 5.7a1 1 0 0 0-1.4 1.4l4.9 4.9-4.9 4.9a1 1 0 1 0 1.4 1.4l4.9-4.9 4.9 4.9a1 1 0 0 0 1.4-1.4L13.4 12l4.9-4.9a1 1 0 0 0 0-1.4z';
const MORE = 'M6 10a2 2 0 1 0 0 4 2 2 0 0 0 0-4zm6 0a2 2 0 1 0 0 4 2 2 0 0 0 0-4zm6 0a2 2 0 1 0 0 4 2 2 0 0 0 0-4z';
const SEND = 'M3.4 20.4 20.9 12.9a1 1 0 0 0 0-1.8L3.4 3.6A1 1 0 0 0 2 4.5L2 9.1c0 .5.4.9.9 1L17 12 2.9 13.9c-.5.1-.9.5-.9 1v4.6a1 1 0 0 0 1.4.9z';
const FACES = ['😞', '😕', '😐', '🙂', '😍'];
const FACE_NAMES = ['Muy mal', 'Mal', 'Regular', 'Bien', 'Excelente'];

/** Texto claro u oscuro sobre el color de la marca, el que tenga contraste AA. */
function fg(hex: string): string {
    const n = parseInt(hex.slice(1), 16);
    const l = [n >> 16, (n >> 8) & 255, n & 255].map((v) => ((v /= 255) <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4)));
    return 1.05 / (0.2126 * (l[0] ?? 0) + 0.7152 * (l[1] ?? 0) + 0.0722 * (l[2] ?? 0) + 0.05) >= 4.5 ? '#fff' : '#111827';
}

/** El color hacia el negro (a < 0) o hacia el blanco (a > 0): el segundo tono del degradado, con más contraste aún. */
function shade(hex: string, a: number): string {
    const n = parseInt(hex.slice(1), 16);
    return '#' + [16, 8, 0].map((s) => ((v: number) => Math.round(a < 0 ? v * (1 + a) : v + (255 - v) * a).toString(16).padStart(2, '0'))((n >> s) & 255)).join('');
}

/** `*negrita*`, `_cursiva_` y enlaces http(s) como en WhatsApp, con nodos del DOM (nunca HTML). */
export function rich(text: string): Node[] {
    const out: Node[] = [];
    const re = /(https?:\/\/[^\s<>"]+)|\*([^*\n]+)\*|_([^_\n]+)_/g;
    const txt = (s: string): void => void (s && out.push(document.createTextNode(s)));
    let last = 0;
    let m: RegExpExecArray | null;
    while ((m = re.exec(text))) {
        txt(text.slice(last, m.index));
        if (m[1]) {
            const tail = (/[.,;:!?)]+$/.exec(m[1]) ?? [''])[0];
            const url = m[1].slice(0, m[1].length - tail.length);
            out.push(h('a', { href: url, target: '_blank', rel: 'noopener noreferrer nofollow' }, url));
            txt(tail);
        } else out.push(h(m[2] ? 'strong' : 'em', null, m[2] ?? m[3]));
        last = re.lastIndex;
    }
    txt(text.slice(last));
    return out;
}

/** Los textos legales de cada canal (`{email: {label, version}}` o la lista `[{channel, label, version}]`). */
function legal(c: ChatCfg['consent']): Record<string, ConsentText> {
    const o: Record<string, ConsentText> = {};
    if (Array.isArray(c)) for (const t of c) o[t.channel] = t;
    else
        for (const k in c ?? {}) {
            const t = (c?.[k] ?? {}) as { label?: string; text?: string; version?: string };
            if (t.label || t.text) o[k] = { channel: k, label: String(t.label || t.text), version: t.version };
        }
    return o;
}

function uuid(): string {
    try {
        return crypto.randomUUID();
    } catch {
        return '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (d) => (Number(d) ^ ((crypto.getRandomValues(new Uint8Array(1))[0] ?? 0) & (15 >> (Number(d) / 4)))).toString(16));
    }
}

const ico = (d: string, cls?: string): SVGSVGElement => {
    const ns = 'http://www.w3.org/2000/svg';
    const s = document.createElementNS(ns, 'svg');
    const p = document.createElementNS(ns, 'path');
    s.setAttribute('viewBox', '0 0 24 24');
    s.setAttribute('aria-hidden', 'true');
    if (cls) s.setAttribute('class', cls);
    p.setAttribute('d', d);
    s.append(p);
    return s;
};

/** «10:32 a. m.» y «Hoy», «Ayer» o «5 de diciembre», en el español de la página. */
const clock = (t: Date): string => t.toLocaleTimeString(loc(), { hour: 'numeric', minute: '2-digit' });
function dayLabel(t: Date): string {
    const n = new Date();
    const y = new Date(n.getFullYear(), n.getMonth(), n.getDate() - 1);
    return t.toDateString() === n.toDateString() ? 'Hoy' : t.toDateString() === y.toDateString() ? 'Ayer' : t.toLocaleDateString(loc(), { day: 'numeric', month: 'long' });
}

register({
    web_chat: (_h, live, x) => {
        // Solo en una web que no recarga (0.95.0): el título que pusimos con los no leídos, y si el chat está escondido.
        const web = (__WEB__ ? { title: '', aside: false } : undefined) as { title: string; aside: boolean };
        if (!live || document.querySelector('[data-igr-w=chat]')) throw new Error('chat');
        const c = live.content;
        const d = live.design;
        const cfg: ChatCfg = live.raw.chat ?? {};
        const hex = /^#[0-9a-f]{6}$/i;
        const color = [d.color, d.accent].filter((v): v is string => !!v && hex.test(v))[0] ?? '#4f46e5';
        const f = fg(color);
        const title = c.title || 'Chatea con nosotros';
        const label = d.launcher === 'label';
        const name0 = label ? c.launcher_text || '¿Te ayudamos?' : title;
        const agentName = cfg.agent_name || title;
        const photo = typeof d.avatar === 'string' && /^https:\/\//i.test(d.avatar) ? d.avatar : null;
        const off = (v: unknown): number => Math.min(160, Math.max(8, Number(v) || 20));
        const key = 'igr_chat:' + (W.igrConfig?.siteId || x.base);
        const read = (): Partial<Saved> => {
            try {
                return JSON.parse(localStorage.getItem(key) || '{}') as Saved;
            } catch {
                return {}; // sin almacenamiento: vive mientras la página esté abierta
            }
        };
        let S: Saved = { token: null, cursor: null, unread: 0, ...read() };
        // Solo con conversación: abrir el chat o mirar el inicio no deja nada guardado.
        const save = (): void => {
            try {
                if (S.token) localStorage.setItem(key, JSON.stringify(S));
                else localStorage.removeItem(key);
            } catch {
                /* modo privado estricto */
            }
        };

        const host = overlayHost('chat');
        const root = host.attachShadow({ mode: 'open' });
        root.append(h('style', null, CSS));
        const mp = d.mobile_position;
        const wrap = h('div', {
            class: 'o' + (d.position === 'left' ? ' l' : '') + (d.mode === 'dark' ? ' dk' : d.mode === 'auto' ? ' au' : '') + (mp === 'left' || mp === 'right' ? ' m' + mp[0] : '') + (d.header_always ? ' ha' : ''),
            style: '--c:' + color + ';--c2:' + shade(color, f === '#fff' ? -0.25 : 0.25) + ';--f:' + f + ';--ob:' + off(d.offset_bottom) + 'px;--os:' + off(d.offset_side) + 'px;' + cssVars(d),
        });
        // Fuera del horario del negocio (0.59.0, «En línea según el horario»): el texto de cuándo responden y el punto gris.
        const away = (): string => {
            const g = cfg.hours ? waGreeting(cfg.hours) : '';
            return g !== cfg.hours?.open ? g : '';
        };
        const avatar = (name: string, img: string | null, dot?: boolean): HTMLElement =>
            h('span', { class: 'av', 'aria-hidden': 'true' }, img ? h('img', { src: img, alt: '' }) : (name.trim()[0] || '?').toUpperCase(), dot ? h('i', { class: away() ? 'dt dz' : 'dt' }) : null);

        const pid = uid('c');
        const hid = uid('h');
        const badge = h('span', { class: 'n', 'aria-hidden': 'true', hidden: true });
        // El ícono que eligió el negocio (el trazo llega del hub) o una imagen https propia.
        const img = typeof d.launcher_image === 'string' && /^https:\/\//i.test(d.launcher_image) ? h('img', { class: 'c1', src: d.launcher_image, alt: '' }) : null;
        const bubble = h('button', { type: 'button', class: label ? 'b' : 'b i', 'aria-expanded': 'false', 'aria-controls': pid }, img || ico(d.icon || CHAT, 'c1'), ico(X, 'c2'), label ? h('span', { class: 'lb' }, name0) : null, badge);
        let hav: HTMLElement = h('span');
        const who = h('h2', { id: hid });
        const state = h('p');
        const more = h('button', { type: 'button', class: 'ib', 'aria-label': 'Más opciones', 'aria-expanded': 'false' }, ico(MORE));
        const close = h('button', { type: 'button', class: 'ib', 'aria-label': 'Cerrar' }, ico(X));
        const num = String(cfg.whatsapp_number ?? '').replace(/\D/g, '');
        const waA = (cls: string | null): HTMLAnchorElement | null => {
            if (!c.whatsapp || num.length < 8 || num.length > 15) return null;
            const a = h('a', { href: 'https://wa.me/' + num, target: '_blank', rel: 'noopener', class: cls }, 'Seguir por WhatsApp');
            a.addEventListener('click', () => {
                a.setAttribute('href', waLink(x, num, 'Hola, vengo del chat de la web', 'Seguir por WhatsApp'));
                x.flush();
                menu(false);
            });
            return a;
        };
        /** Un enlace del hub que abre en otra pestaña, o nada. */
        const link = (url: unknown, label?: string | null) => {
            const href = label ? safeUrl(url) : null;
            return href ? h('a', { href, target: '_blank', rel: 'noopener' }, label) : null;
        };
        // «Llamar por WhatsApp» (0.36.0): el hub manda el enlace solo si el número tiene las llamadas activas.
        const callUrl = c.whatsapp && /^https:\/\/wa\.me\/call\/\d{8,15}$/.test(cfg.whatsapp_call ?? '') ? cfg.whatsapp_call : null;
        const callA = link(callUrl, 'Llamar por WhatsApp');
        const leave = h('button', { type: 'button' }, 'Dejar mi WhatsApp o correo');
        const sound = c.sound !== false ? h('button', { type: 'button' }) : null;
        const mu = h('div', { class: 'mu', hidden: true }, waA(null), callA, leave, sound);
        const list = h('div', { class: 'ls', role: 'log', 'aria-live': 'polite', 'aria-labelledby': hid });
        const typing = h('div', { class: 'ty', role: 'status', hidden: true }, h('span', { class: 'sr' }, 'Escribiendo…'), h('i'), h('i'), h('i'));
        const ta = h('textarea', { rows: 1, maxlength: 1000, placeholder: c.placeholder || 'Escribe tu mensaje…', 'aria-label': c.placeholder || 'Escribe tu mensaje' });
        const sendB = h('button', { type: 'submit', class: 'sd', 'aria-label': 'Enviar', disabled: true }, ico(SEND));
        const form = h('form', { class: 'w' }, ta, sendB);
        // El pie: la página de peticiones, quejas y reclamos (0.91.0, solo si el hub la manda) y la política.
        const cases = link(cfg.cases_url, cfg.cases_label);
        const privacy = link(cfg.privacy_url, 'Política de privacidad');
        const panel = h(
            'div',
            { class: 'p', id: pid, role: 'dialog', 'aria-labelledby': hid, hidden: true },
            h('div', { class: 'hd' }, hav, h('div', null, who, state), more, close, h('strong', { class: 'he' }, title)),
            mu,
            list,
            typing,
            form,
            cases || privacy ? h('p', { class: 'ft' }, cases, privacy) : null,
        );
        wrap.append(panel, bubble);
        root.append(wrap);

        let open = false;
        let opened = false;
        let loaded = false;
        let inflight = false;
        /** Llegó un aviso durante una consulta: se consulta otra vez al terminar. */
        let again = false;
        let es: EventSource | null = null;
        let up = false;
        let fails = 0;
        let talked = false;
        let known = false;
        let replied = false;
        let ratedNow = false;
        let agentKey = '';
        let lastKey = '';
        let lastDay = '';
        let title0: string | null = null;
        let timer: ReturnType<typeof setTimeout> | undefined;
        let teaser: HTMLElement | null = null;
        let opts: HTMLElement | null = null;
        let kf: HTMLElement | null = null;
        let rf: HTMLElement | null = null;
        let extras: HTMLElement[] = [];
        /** «Seguir por WhatsApp» cuando el primer mensaje no pudo salir. */
        let alt: HTMLElement | null = null;
        /** Los mensajes salen de a uno y en orden: dos a la vez, sin el código del chat, abrían dos conversaciones (0.84.0). */
        let line: Promise<void> = Promise.resolve();
        let ac: AudioContext | undefined;
        let seen: Record<string, 1> = {};
        /** Lo que se está comprobando (0.90.0): el paso a la vista. */
        let step: string | undefined;
        /** Peticiones en camino que pueden traer otro código del chat: mientras tanto, un `401` de la consulta no lo cierra. */
        let hold = 0;
        const visible = (): boolean => (__WEB__ ? !document.hidden && !web.aside : !document.hidden);
        const small = (): boolean => !!window.matchMedia?.('(max-width:600px)').matches;
        const down = (): void => void (list.scrollTop = list.scrollHeight);

        /** Cabecera: foto (o inicial), nombre y una línea de estado según quién atiende (y, si se pidió, el horario). */
        const setAgent = (ag: Agent | null): void => {
            const name = (ag?.kind !== 'person' && c.agent_name) || ag?.name || agentName;
            const out = ag?.kind !== 'person' && away();
            state.textContent = !ag ? 'Te respondemos pronto' : ag.kind === 'person' ? 'En línea' : out || c.subtitle || 'Responde al instante';
            if (agentKey === name + ag?.kind + out) return;
            agentKey = name + ag?.kind + out;
            who.textContent = name;
            const n = avatar(name, ag?.kind === 'person' ? null : photo, !!ag);
            hav.replaceWith(n);
            hav = n;
        };
        // Los no leídos también en el título de la pestaña («(2) Mi tienda»), y de vuelta al original.
        const pageTitle = (): string => {
            // La web ya le puso título a la página nueva: el que se había guardado es de la anterior.
            if (__WEB__ && document.title !== web.title) title0 = null;
            return (title0 ?? document.title).slice(0, 200);
        };
        const paint = (): void => {
            if (__WEB__ && document.title !== web.title) title0 = null;
            const n = open ? 0 : S.unread;
            badge.hidden = !n || d.badge === false;
            badge.textContent = n > 9 ? '9+' : String(n);
            bubble.setAttribute('aria-label', name0 + (n ? ', ' + n + (n > 1 ? ' mensajes nuevos' : ' mensaje nuevo') : ''));
            panel.classList.toggle('hm', !S.token && !talked);
            leave.hidden = !S.token || known;
            if (sound) sound.textContent = S.mute ? 'Activar el sonido' : 'Silenciar el sonido';
            more.hidden = !mu.querySelector('a,button:not([hidden])');
            if (n) {
                title0 = title0 ?? document.title;
                document.title = '(' + n + ') ' + title0;
                if (__WEB__) web.title = document.title;
            } else if (title0 != null) {
                document.title = title0;
                title0 = null;
            }
        };
        const menu = (on: boolean): void => {
            mu.hidden = !on;
            more.setAttribute('aria-expanded', String(on));
        };

        /** Un sonido corto y suave (WebAudio, sin archivos): solo después de que el visitante tocó el chat. */
        const unlock = (): void => {
            if (!sound) return;
            try {
                const A = W.AudioContext || W.webkitAudioContext;
                ac = ac || (A ? new A() : undefined);
                void ac?.resume().catch(() => undefined);
            } catch {
                /* sin audio */
            }
        };
        const ding = (): void => {
            if (!ac || S.mute) return;
            try {
                const t = ac.currentTime;
                const o = ac.createOscillator();
                const g = ac.createGain();
                o.frequency.setValueAtTime(660, t);
                o.frequency.exponentialRampToValueAtTime(990, t + 0.09);
                g.gain.setValueAtTime(0.0001, t);
                g.gain.exponentialRampToValueAtTime(0.12, t + 0.02);
                g.gain.exponentialRampToValueAtTime(0.0001, t + 0.3);
                o.connect(g);
                g.connect(ac.destination);
                o.start(t);
                o.stop(t + 0.32);
            } catch {
                /* sin audio */
            }
        };

        /** Fichas para tocar: las preguntas sugeridas del inicio y las opciones del último mensaje. */
        const chips = (items: string[]): HTMLElement => {
            const box = h('div', { class: 'cp' });
            for (const t of items) {
                const b = h('button', { type: 'button' }, t);
                b.addEventListener('click', () => {
                    box.remove();
                    say(t);
                });
                box.append(b);
            }
            return box;
        };
        const cards = (all: Card[]): HTMLElement => {
            const box = h('div', { class: 'cs' });
            for (const k of all) {
                const url = safeUrl(k.url);
                if (!url) continue;
                const cur = k.currency || x.currency;
                const cart = k.kind === 'cart';
                // El mismo enlace rastreado del texto, en la misma pestaña: la tienda sigue con el chat abierto.
                box.append(
                    k.kind === 'product'
                        ? h(
                              'a',
                              { class: 'cd', href: url },
                              k.image && /^https:\/\//i.test(k.image) ? h('img', { src: k.image, alt: '', loading: 'lazy', decoding: 'async' }) : h('span', { class: 'ph' }),
                              k.out_of_stock ? h('span', { class: 'ag' }, 'Agotado') : null,
                              h('b', null, k.title || ''),
                              h('span', { class: 'pr' }, money(k.price, cur, k.plus_tax), k.regular_price ? h('del', null, h('span', { class: 'sr' }, 'Antes '), money(k.regular_price, cur)) : null),
                              h('span', { class: 'go' }, 'Ver producto'),
                          )
                        : h(
                              'a',
                              { class: 'cd kt', href: url },
                              h('span', { class: 'ki', 'aria-hidden': 'true' }, cart ? '🛒' : '💳'),
                              h('b', null, cart ? 'Tu carrito está listo' : 'Tu enlace de pago'),
                              h('span', { class: 'pr' }, cart ? 'Tus productos ya están en el carrito.' : 'Paga de forma segura en la tienda.'),
                              h('span', { class: 'go' }, cart ? 'Ir a pagar' : 'Pagar ahora'),
                          ),
                );
            }
            return box;
        };

        /** La foto (se abre grande en otra pestaña) o el PDF del negocio; solo enlaces https del hub. */
        const media = (f: NonNullable<Msg['media']>): HTMLElement[] => {
            const url = safeUrl(f.url);
            if (!url || !/^https:/i.test(url)) return [];
            const a = { href: url, target: '_blank', rel: 'noopener' };
            return [
                f.type === 'image'
                    ? h('a', { class: 'mi', ...a }, h('img', { src: url, alt: 'Foto', loading: 'lazy', decoding: 'async' }))
                    : h('a', { class: 'fl', ...a }, h('span', { 'aria-hidden': 'true' }, '📄'), h('b', null, f.name || 'Archivo')),
            ];
        };
        /** Un mensaje: separador del día, nombre y avatar al empezar un grupo, la burbuja con su hora, tarjetas y opciones. */
        const add = (m: Msg): HTMLElement | null => {
            opts?.remove();
            opts = null;
            const v = m.from === 'visitor';
            const at = m.at ? new Date(m.at) : null;
            const ok = !!at && !isNaN(at.getTime());
            if (at && ok) {
                const day = at.toDateString();
                if (lastDay ? day !== lastDay : day !== new Date().toDateString()) list.append(h('p', { class: 'dy' }, dayLabel(at)));
                lastDay = day;
            }
            const name = (m.from !== 'person' && c.agent_name) || m.name || agentName;
            const k = v ? 'v' : m.from + name;
            if (!v && k !== lastKey) list.append(h('p', { class: 'nm' }, avatar(name, m.from === 'person' ? null : photo), h('span', null, name)));
            lastKey = k;
            // La URL que ya va como tarjeta no se repite en el texto.
            let text = m.text;
            for (const cd of m.cards ?? []) text = text.split(cd.url).join('');
            text = text.replace(/[ \t]+\n/g, '\n').replace(/\n{3,}/g, '\n\n').trim();
            const el = text ? h('div', { class: v ? 'm v' : 'm' }, h('span', { class: 'tx' }, ...rich(text)), at && ok ? h('time', { class: 'tm', datetime: m.at }, clock(at)) : null) : null;
            if (el) list.append(el);
            if (m.media) list.append(...media(m.media));
            if (m.cards?.length) list.append(cards(m.cards));
            if (!v && m.options?.length) list.append((opts = chips(m.options.map((o) => o.title))));
            return el;
        };
        const wipe = (): void => {
            list.replaceChildren();
            lastKey = lastDay = '';
            opts = kf = rf = null;
            extras = [];
            seen = {};
            loaded = false;
        };
        /** El saludo y, antes de la primera pregunta, las sugeridas y WhatsApp. */
        const greet = (): void => {
            wipe();
            if (c.greeting) add({ id: '', from: 'agent', text: c.greeting });
            if (S.token || talked) return;
            const sg = (Array.isArray(c.suggestions) ? c.suggestions : []).filter((s) => typeof s === 'string' && s.trim()).slice(0, 4);
            if (sg.length) extras.push(chips(sg));
            const wa = waA('bt wg');
            if (wa) extras.push(h('div', { class: 'kc' }, h('b', null, c.whatsapp_title || '¿Prefieres WhatsApp?'), h('p', null, c.whatsapp_body || 'Escríbenos y seguimos la conversación por ahí.'), wa));
            list.append(...extras);
        };
        const hang = (): void => {
            es?.close();
            es = null;
            up = false;
        };
        const reset = (): void => {
            hang();
            S = { token: null, cursor: null, unread: 0, mute: S.mute };
            known = replied = false;
            clearTimeout(timer);
            greet();
            save();
            paint();
            check(null);
        };
        /** El chat sigue con otro código: el que llega al comprobar quién es o el que guardó otra pestaña (`clean`: se pinta de nuevo). */
        const enter = (o: Partial<Saved>, clean?: boolean): void => {
            hang();
            S = { ...S, ...o };
            if (clean) greet();
            save();
            paint();
            poll();
        };
        /** ¿Otra pestaña lo comprobó o escribió? Entonces esta sigue con el código que dejó guardado. */
        const pull = (): boolean => {
            const o = read();
            if (!o.token || o.token === S.token) return false;
            enter(o, true);
            return true;
        };
        const lost = (): void => {
            if (!pull()) reset();
        };
        /**
         * Lo que hay que comprobar ahora (0.90.0). La tarjeta va en otro paquete, que baja con el chat abierto. Si lo que comprobó ya
         * venció, lo conversado sale de la vista y no se escribe hasta comprobarlo otra vez.
         */
        const check = (k?: ChatCheck | null): void => {
            if (k === undefined) return;
            const shut = !!k?.locked;
            if (shut && !form.hidden) wipe();
            form.hidden = shut;
            if (k ? !open : !step) return;
            // Con lo comprobado puede ser otra conversación: la conexión abierta era de la de antes.
            if (k?.step === 'done' && step !== 'done') hang();
            step = k?.step;
            void x.need('chat_check').then((fn) => fn?.(host, live, x, { k, list, mu, ta, ask, restart, paint, down, uuid }));
        };
        const ask = (path: string, body: Record<string, unknown>): Promise<Res<CheckAnswer>> => {
            hold++;
            return x.post<CheckAnswer & Sent>('chat/check' + path, { ...body, chat_token: S.token, aid: x.aid() }).then((r) => {
                hold--;
                if (r.status === 401) lost();
                else if (r.data.chat_token) enter({ token: r.data.chat_token });
                return r;
            });
        };
        const restart = (): void => {
            talked = false;
            menu(false);
            reset();
            ta.focus();
        };

        /** La vista previa sobre la burbuja: la apertura cuando duda o lo último que respondieron con el chat cerrado. */
        const tease = (name: string, text: string, img: string | null): void => {
            teaser?.remove();
            const go = h('button', { type: 'button', class: 'tb' }, avatar(name, img), h('span', null, h('b', null, name), h('span', { class: 'tt' }, text)));
            const x2 = h('button', { type: 'button', class: 'ib', 'aria-label': 'Cerrar' }, ico(X));
            const t = (teaser = h('div', { class: 't', role: 'status' }, go, x2));
            go.addEventListener('click', () => toggle(true));
            x2.addEventListener('click', () => {
                t.remove();
                teaser = null;
            });
            wrap.append(t);
        };

        const schedule = (ms: number): void => {
            clearTimeout(timer);
            if (S.token && visible()) timer = setTimeout(poll, ms);
        };
        const apply = (r: Poll, first: boolean): void => {
            const ms = r.messages ?? [];
            const i = first && S.cursor ? ms.map((m) => m.id).indexOf(S.cursor) : -1;
            const fresh = first && S.cursor && i < 0 ? [] : ms.slice(i + 1);
            let last: Msg | null = null;
            for (const m of ms) {
                if (seen[m.id] || !m.id) continue;
                seen[m.id] = 1;
                // Un mensaje propio que todavía espera la respuesta del envío: el mismo, no otro.
                const mine = m.from === 'visitor' ? Array.from(list.querySelectorAll('[data-t]')).filter((e) => e.getAttribute('data-t') === m.text)[0] : null;
                if (mine) mine.removeAttribute('data-t');
                else add(m);
                if (m.from === 'visitor') continue;
                replied = true;
                if (fresh.indexOf(m) < 0) continue;
                last = m;
                if (!(open && visible())) S.unread++;
            }
            loaded = !r.check?.locked;
            S.cursor = r.cursor || S.cursor;
            typing.hidden = !r.typing;
            const ag = r.agent ?? null;
            setAgent(ag);
            known = known || !!r.known;
            if (last) {
                ding();
                if (!open) tease((last.from !== 'person' && c.agent_name) || last.name || agentName, last.text.trim() || last.cards?.[0]?.title || (last.media ? (last.media.type === 'image' ? '📷' : '📄 ' + (last.media.name || '')) : '…'), last.from === 'person' ? null : photo);
            }
            // «Déjanos tu WhatsApp o correo» en la conversación, según lo que eligió el negocio (y una sola vez).
            const mode = c.contact || 'handoff';
            if (!known && !S.k && !r.check && (mode === 'early' ? replied : mode === 'handoff' && (!ag || ag.kind === 'person'))) contact(true);
            rating(r);
            // La tarjeta sale debajo de lo que el agente está escribiendo, no antes.
            if (!r.typing || step) check(r.check);
            if (ms.length || r.typing) down();
            save();
            paint();
        };
        /** La conexión abierta: el aviso no trae nada, solo dice que hay que consultar. Si se corta, el navegador la rehace. */
        const listen = (url?: string | null): void => {
            if (es || !url || fails > 2 || !visible() || !window.EventSource) return;
            const e = (es = new EventSource(url));
            e.onopen = () => {
                up = true;
                fails = 0;
                poll();
            };
            e.onmessage = poll;
            e.onerror = () => {
                up = false;
                if (e.readyState > 1) {
                    fails++;
                    hang();
                }
                schedule(3000);
            };
        };
        function poll(): void {
            if (!host.isConnected) return hang();
            if (inflight) again = true;
            if (!S.token || !visible() || inflight) return;
            inflight = true;
            const first = !loaded;
            const t = S.token;
            void x.get<Poll>('chat/messages', { t, v: 5, after: first ? null : S.cursor, seen: open ? 1 : null, live: up ? 1 : null, page_url: x.pageUrl().slice(0, 2048), page_title: pageTitle() }).then((r) => {
                inflight = false;
                if (t !== S.token) return poll(); // cambió mientras tanto: esta respuesta es del código de antes
                if (r.status === 401) return hold ? schedule(3000) : lost();
                if (r.status === 200) {
                    apply(r.data, first);
                    listen(r.data.live);
                }
                schedule(again ? 0 : r.status === 200 ? Math.min(60000, Math.max(1000, Number(r.data.poll_ms) || 8000)) : 15000);
                again = false;
            });
        }

        const send = (text: string, cid: string, el?: HTMLElement | null, human?: string): void => {
            if (!el) {
                el = add({ id: '', from: 'visitor', text, at: new Date().toISOString() });
                el?.setAttribute('data-t', text);
                down();
            }
            const node = el as HTMLElement;
            node.classList.remove('f');
            const pg = W.igrPage ?? {};
            const product = pg.product?.id ?? (pg.objectType === 'product' ? pg.objectId : null);
            const page = { url: x.pageUrl().slice(0, 2048), title: pageTitle(), type: x.pageType, product_id: product != null ? String(product) : null };
            const go = (): Promise<void> => {
                const t = S.token;
                hold++;
                return x.post<Sent>('chat/messages', { aid: x.aid(), widget_id: live.id, chat_token: t, user_token: x.token() ?? null, client_id: cid, text, page, human, v: 5 }).then((r) => {
                    hold--;
                    const d2 = r.data;
                    if (r.status === 401 && t) {
                        if (d2.check) {
                            // Lo que comprobó venció: su mensaje vuelve a la caja.
                            node.remove();
                            ta.value = text;
                            grow();
                            return check(d2.check);
                        }
                        // Token vencido, de otro sitio o de una conversación borrada: empieza un chat nuevo con este mensaje (o
                        // sigue con el código nuevo, si mientras tanto comprobó quién es).
                        if (t === S.token) lost();
                        list.append(node);
                        return go();
                    }
                    if (r.status === 200 || r.status === 201) {
                        const m = d2.message ?? {};
                        // Si una consulta ya lo pintó, sobra este. Y un código escrito en el mensaje vuelve tapado.
                        if (m.id && seen[m.id] && node.hasAttribute('data-t')) node.remove();
                        if (m.text && m.text !== text) node.querySelector('.tx')?.replaceChildren(...rich(m.text));
                        if (m.id) seen[m.id] = 1;
                        node.removeAttribute('data-t');
                        if (!t) {
                            S.cursor = d2.cursor || null;
                            loaded = true;
                        }
                        if (t === S.token) S.token = d2.chat_token || t;
                        save();
                        paint();
                        check(d2.check);
                        return schedule(1000);
                    }
                    // Sin red o con un límite: el mismo mensaje se reintenta con el mismo client_id (no se duplica).
                    node.classList.add('f');
                    const ok = (r.status === 429 && d2.verify) || undefined;
                    const retry = h('button', { type: 'button', class: 'r' }, ok ? 'Toca para confirmar que eres una persona' : r.status === 429 ? 'Espera un momento y toca para reintentar' : 'No se envió. Toca para reintentar');
                    retry.addEventListener('click', () => {
                        retry.remove();
                        alt?.remove();
                        send(text, cid, node, ok);
                    });
                    node.after(retry);
                    // Todavía sin conversación: que no se quede sin salida.
                    alt?.remove();
                    if (!S.token && (alt = waA('bt wg'))) retry.after(alt);
                });
            };
            line = line.then(go, go);
        };
        const say = (text: string): void => {
            unlock();
            talked = true;
            for (const e of extras) e.remove();
            extras = [];
            send(text, uuid());
            paint();
        };

        // En el celular: el panel ocupa la pantalla visible (también con el teclado abierto) y la página no se desplaza detrás.
        let overflow: string | null = null;
        const vv = window.visualViewport;
        const fit = (): void => {
            const st = panel.style;
            if (open && vv && small()) {
                st.height = vv.height + 'px';
                st.top = vv.offsetTop + 'px';
            } else st.height = st.top = '';
        };
        vv?.addEventListener('resize', fit);
        vv?.addEventListener('scroll', fit);
        const lock = (on: boolean): void => {
            const st = document.documentElement.style;
            if (on && small()) {
                overflow = overflow ?? st.overflow;
                st.overflow = 'hidden';
            } else if (!on && overflow != null) {
                st.overflow = overflow;
                overflow = null;
            }
        };

        const toggle = (on: boolean, auto?: boolean): void => {
            open = on;
            panel.hidden = !on;
            panel.setAttribute('aria-modal', String(on && small()));
            wrap.classList.toggle('on', on);
            bubble.setAttribute('aria-expanded', String(on));
            teaser?.remove();
            teaser = null;
            menu(false);
            lock(on);
            fit();
            if (!on) {
                paint();
                return bubble.focus();
            }
            unlock();
            S.unread = 0;
            save();
            paint();
            if (!opened && !auto) {
                opened = true;
                try {
                    W.igr?.push(['track', 'cta.clicked', { kind: 'custom', target: 'web_chat_open', label: title.slice(0, 300) }]);
                } catch {
                    /* sin tracker */
                }
            }
            down();
            // Abierto solo (0.59.0): sin llevarse el foco de la página.
            if (!auto) ta.focus();
            poll();
        };

        /** «Déjanos tu WhatsApp o correo»: una tarjeta en la conversación con los datos y las casillas de cada canal, sin marcar. */
        function contact(auto?: boolean): void {
            if (known || !S.token) return;
            if (kf) return void kf.querySelector('input')?.focus();
            S.k = 1;
            const lg = legal(cfg.consent);
            const inp = (name: string, label2: string, type: string): HTMLInputElement => h('input', { name, type, 'aria-label': label2, placeholder: label2, autocomplete: type === 'text' ? 'given-name' : type, maxlength: 200 });
            const nm = inp('name', 'Tu nombre', 'text');
            const ph = inp('phone', 'Tu WhatsApp', 'tel');
            const em = inp('email', 'Tu correo', 'email');
            const box = (ch: string): HTMLInputElement | null => (lg[ch] ? h('input', { type: 'checkbox', name: 'c_' + ch }) : null);
            const cw = box('whatsapp');
            const ce = box('email');
            const ck = (b: HTMLInputElement | null, ch: string): Node | null => (b ? h('label', { class: 'ck' }, b, h('span', null, lg[ch]?.label)) : null);
            const err = h('p', { class: 'e', role: 'alert' });
            const ok = h('button', { type: 'submit', class: 'bt' }, 'Enviar');
            const no = h('button', { type: 'button', class: 'ln' }, 'Ahora no');
            const fm = (kf = h(
                'form',
                { class: 'kc k', 'aria-label': 'Déjanos tu WhatsApp o correo' },
                h('b', null, c.contact_title || '¿Seguimos por WhatsApp o correo?'),
                h('p', null, c.contact_body || 'Déjanos tu dato y te respondemos aunque cierres esta página.'),
                nm,
                ph,
                ck(cw, 'whatsapp'),
                em,
                ck(ce, 'email'),
                err,
                ok,
                no,
            ));
            no.addEventListener('click', () => {
                fm.remove();
                kf = null;
                ta.focus();
            });
            fm.addEventListener('submit', (ev) => {
                ev.preventDefault();
                const phone = ph.value.trim();
                const email = em.value.trim();
                if (phone.replace(/\D/g, '').length < 7 && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) return void (err.textContent = 'Escribe tu WhatsApp o tu correo.');
                ok.disabled = true;
                const name = nm.value.trim();
                void x.post<{ ok?: boolean; message?: string }>('chat/contact', { chat_token: S.token, aid: x.aid(), name: name || null, email: email || null, phone: phone || null, consents: { email: !!ce?.checked, whatsapp: !!cw?.checked } }).then((r) => {
                    ok.disabled = false;
                    if (r.status !== 200) return void (err.textContent = (r.status === 422 && r.data.message) || 'No pudimos guardarlo. Inténtalo de nuevo.');
                    known = true;
                    fm.replaceChildren(h('b', { role: 'status' }, '¡Gracias' + (name ? ', ' + name.split(' ')[0] : '') + '!'), h('p', null, 'Si te vas, seguimos la conversación por ahí.'));
                    paint();
                });
            });
            list.append(fm);
            save();
            down();
            if (!auto) nm.focus();
        }

        /** «¿Cómo te atendimos?» cuando el negocio cierra la conversación: cinco caras, una por cierre. */
        const rating = (r: Poll): void => {
            const closed = r.status === 'closed';
            if (!closed) {
                ratedNow = false;
                rf?.remove();
                rf = null;
            }
            if (!closed || rf || ratedNow || r.rated || c.rating === false) return;
            const rt = c.rating_title || '¿Cómo te atendimos?';
            const row = h('div', { class: 'rt', role: 'group', 'aria-label': rt });
            const card = (rf = h('div', { class: 'kc' }, h('b', null, rt), h('p', null, c.rating_body || 'La conversación terminó. Si necesitas algo más, escríbenos.'), row));
            FACES.forEach((e, n) => {
                const b = h('button', { type: 'button', 'aria-label': FACE_NAMES[n], title: FACE_NAMES[n] }, e);
                b.addEventListener('click', () => {
                    void x.post<{ ok?: boolean }>('chat/rating', { chat_token: S.token, score: n + 1 }).then((res) => {
                        if (res.status === 200) {
                            ratedNow = true;
                            card.replaceChildren(h('b', { role: 'status' }, '¡Gracias por contarnos!'));
                        } else if (res.status === 409) {
                            card.remove();
                            rf = null;
                        }
                    });
                });
                row.append(b);
            });
            list.append(card);
        };

        bubble.addEventListener('click', () => toggle(!open));
        close.addEventListener('click', () => toggle(false));
        more.addEventListener('click', () => {
            menu(mu.hidden);
            if (!mu.hidden) (mu.querySelector('a,button:not([hidden])') as HTMLElement | null)?.focus();
        });
        panel.addEventListener('click', (e) => {
            if (!mu.hidden && !mu.contains(e.target as Node) && !more.contains(e.target as Node)) menu(false);
        });
        leave.addEventListener('click', () => {
            menu(false);
            contact();
        });
        sound?.addEventListener('click', () => {
            S.mute = !S.mute || undefined;
            menu(false);
            save();
            paint();
        });
        root.addEventListener('keydown', (ev) => {
            const e = ev as KeyboardEvent;
            if (e.key === 'Tab' && open && small()) {
                // A pantalla completa la página no se ve: el cursor da la vuelta dentro del chat (0.84.0).
                const els = Array.from(panel.querySelectorAll<HTMLElement>('a,button:not([disabled]),textarea')).filter((el) => !el.closest('[hidden]'));
                const ends = [els[0], els[els.length - 1]];
                if (e.shiftKey) ends.reverse();
                if (root.activeElement === ends[1]) {
                    e.preventDefault();
                    ends[0]?.focus();
                }
            }
            if (e.key !== 'Escape') return;
            if (!mu.hidden) {
                menu(false);
                more.focus();
            } else if (open) toggle(false);
        });
        const grow = (): void => {
            ta.style.height = '';
            const s = ta.scrollHeight;
            if (s) ta.style.height = Math.min(120, s) + 'px';
            sendB.disabled = !ta.value.trim();
        };
        const submit = (e: Event): void => {
            e.preventDefault();
            const text = ta.value.trim().slice(0, 1000);
            if (!text) return;
            ta.value = '';
            grow();
            say(text);
        };
        ta.addEventListener('input', grow);
        // Enter envía; Shift+Enter, una línea nueva (y nada mientras se compone una palabra con el teclado del celular).
        ta.addEventListener('keydown', (e) => e.key === 'Enter' && !e.shiftKey && !e.isComposing && submit(e));
        form.addEventListener('submit', submit);
        document.addEventListener('visibilitychange', () => {
            if (visible()) return void (pull() || poll());
            clearTimeout(timer);
            hang();
        });
        window.addEventListener('storage', (e) => e.key === key && pull());

        // Apertura cuando el comprador duda: una vez por sesión, en los tipos de página elegidos y nunca en el checkout.
        const pr = c.proactive ?? {};
        const types = pr.page_types && pr.page_types.length ? pr.page_types : ['product', 'cart'];
        const ss = (k: string, set?: boolean): boolean => {
            try {
                if (set) sessionStorage.setItem(k, '1');
                return !!sessionStorage.getItem(k);
            } catch {
                return false; // sin sesión: se decide en esta página
            }
        };
        const once = ss(SEEN);

        setAgent({ name: agentName, kind: 'ai' });
        greet();
        paint();
        poll();
        // Llega con `#igr-chat` (0.91.0): tocó «Abrir el chat» en la página de ayuda. Se abre una vez: volver atrás no le tapa la pantalla.
        const asked = location.hash === '#igr-chat';
        // 0.59.0: el botón aparece al cargar, a los N segundos o al bajar el N % (ya, si hay una conversación), llama la
        // atención si se pidió y, en el computador, el chat se abre solo una vez por sesión.
        bubble.hidden = true;
        if (__WEB__) {
            // La web pasó a otra página sin recargar: el chat sigue como estaba, con lo escrito. Donde no sale (o en el pago) se esconde y deja de consultar.
            place(live.id, host, (on) => {
                web.aside = !on;
                host.style.display = on ? '' : 'none';
                wrap.classList.toggle('on', on && open);
                teaser?.remove();
                teaser = null;
                lock(on && open);
                if (on) {
                    fit();
                    placed(live.id)?.wait?.(!bubble.hidden);
                    poll();
                } else {
                    clearTimeout(timer);
                    hang();
                }
                paint();
                return true;
            });
        }
        return appear(
            live,
            x,
            () => {
                const here = __WEB__ && pageSignal();
                bubble.hidden = false;
                x.stack(0, bubble);
                if (__WEB__ ? location.hash === '#igr-chat' : asked) {
                    history.replaceState(__WEB__ ? history.state : null, '', location.pathname + location.search);
                    return toggle(true);
                }
                nudge(bubble, d.animation);
                if (pr.enabled && pr.text && (__WEB__ || !once) && x.pageType !== 'checkout' && types.indexOf(x.pageType) >= 0) {
                    setTimeout(
                        () => {
                            // Sin permiso no se puede recordar que ya se le invitó, y saldría en cada página: no se le invita.
                            if (__WEB__ && ((here as AbortSignal).aborted || !x.aid() || ss(SEEN))) return;
                            if (open || S.token) return;
                            ss(SEEN, true);
                            tease(agentName, String(pr.text), photo);
                        },
                        Math.max(0, Number(pr.delay ?? 30)) * 1000,
                    );
                }
                if (d.auto_open?.mode && !ss('igr_chat_o'))
                    when(d.auto_open, () => {
                        if (open || small() || ss('igr_chat_o') || (__WEB__ && !x.aid())) return;
                        ss('igr_chat_o', true);
                        toggle(true, true);
                    });
            },
            asked || !!S.token,
        );
    },
});
