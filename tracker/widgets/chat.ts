/*
 * Chat de la web con el mismo agente (igr-w-chat.js, docs/diseno/chat-web.md §2, §4 y §5): burbuja y panel en Shadow
 * DOM (pantalla completa en el celular), mensajes por consulta al ritmo de `poll_ms` (nada con la pestaña oculta ni con
 * el chat cerrado y sin conversación), `{token, cursor, unread}` en `localStorage` (sin él, mientras la página esté
 * abierta), reintento con el mismo `client_id`, `401` → chat nuevo, «Seguir por WhatsApp» con la referencia de
 * atribución y «Déjanos tu WhatsApp o correo» con las casillas de consentimiento sin marcar. El texto se pinta con nodos
 * del DOM (nunca como HTML): `*negrita*`, `_cursiva_` y enlaces http(s), como en WhatsApp. Con la voz encendida en el
 * agente (0.24.0), cada respuesta suya trae «🔊 Escuchar»: no suena sola, lo decide el visitante, y un solo `Audio`.
 */
import { h, overlayHost, register, safeUrl, uid } from './lib/dom';
import type { ChatCfg, ConsentText } from './lib/types';
import { waLink } from './lib/wa';

interface Msg {
    id: string;
    from: string;
    name?: string;
    text: string;
    /** Voz (0.24.0): la respuesta del agente se puede escuchar («🔊 Escuchar»). */
    audio?: boolean;
}
interface Poll {
    messages?: Msg[];
    cursor?: string;
    typing?: boolean;
    agent?: { name?: string; kind?: string } | null;
    poll_ms?: number;
}
interface Sent {
    chat_token?: string;
    message?: { id?: string };
    cursor?: string;
}

const W = window as unknown as {
    igrConfig?: { siteId?: string };
    igrPage?: { objectId?: unknown; objectType?: string; product?: { id?: unknown } };
    igr?: { push: (...c: unknown[]) => number };
};
const SEEN = 'igr_chat_p';

const CSS =
    // Base propia (más corta que la de lib/dom.ts): aísla del tema, hereda la fuente, foco visible y menos movimiento.
    ':host{all:initial;font-family:inherit;font-size:15px;line-height:1.5;color:#111827}*{box-sizing:border-box}button,input,textarea{font:inherit}' +
    'button{cursor:pointer;border-radius:8px;padding:8px 14px;border:1px solid #9ca3af;background:#fff;color:#111827}input{width:100%;padding:8px 10px;border:1px solid #6b7280;border-radius:8px}' +
    ':focus-visible{outline:3px solid #2563eb;outline-offset:2px}[hidden]{display:none!important}h2,p{margin:0}' +
    '.b{position:fixed;bottom:20px;right:20px;z-index:2147482999;width:58px;height:58px;padding:0;border:0;border-radius:50%;background:var(--c);color:var(--f);box-shadow:0 6px 20px rgba(0,0,0,.25);display:flex;align-items:center;justify-content:center}' +
    '.b svg{width:28px;height:28px;fill:currentColor}.n{position:absolute;top:-4px;right:-4px;min-width:22px;height:22px;padding:0 6px;border-radius:11px;background:#b91c1c;color:#fff;font-size:12px;font-weight:700;line-height:22px}' +
    '.t{position:fixed;bottom:88px;right:20px;z-index:2147482999;display:flex;max-width:260px;background:#fff;border-radius:12px;box-shadow:0 6px 20px rgba(0,0,0,.2)}.t button{border:0;text-align:left}' +
    '.p{position:fixed;bottom:88px;right:20px;z-index:2147483000;display:flex;flex-direction:column;width:370px;max-width:calc(100vw - 40px);height:560px;max-height:calc(100vh - 110px);background:#fff;border-radius:14px;overflow:hidden;box-shadow:0 12px 40px rgba(0,0,0,.3)}' +
    '.l .b,.l .t,.l .p{right:auto;left:20px}.hd{display:flex;align-items:center;gap:6px;padding:12px 8px 12px 16px;background:var(--c);color:var(--f)}.hd div{flex:1;min-width:0}.hd h2{font-size:16px}.hd p{font-size:13px}' +
    '.hd a{color:inherit;border:1px solid;border-radius:8px;padding:3px 9px;font-size:13px;text-decoration:none}.x{background:none;border:0;color:inherit;font-size:24px;line-height:1;padding:2px 8px}' +
    '.ls{flex:1;overflow-y:auto;display:flex;flex-direction:column;gap:8px;padding:14px;background:#f3f4f6}.m{align-self:flex-start;max-width:85%;padding:8px 12px;border-radius:14px;background:#fff;white-space:pre-wrap;overflow-wrap:anywhere}' +
    '.m a{color:#1d4ed8}.v{align-self:flex-end;background:var(--c);color:var(--f)}.v a{color:inherit}.f{opacity:.7}.nm,.sy,.ty,.ft{font-size:13px;color:#374151}.nm{margin:4px 0 -4px}.sy{text-align:center}' +
    '.r,.lk{align-self:flex-end;background:none;border:0;padding:0;color:#b91c1c;font-size:13px;text-decoration:underline}.lk{color:inherit}.ty{margin:0 16px 6px}' +
    '.w{display:flex;gap:8px;padding:10px;border-top:1px solid #e5e7eb}textarea{flex:1;min-height:42px;max-height:120px;resize:none;padding:9px 11px;border:1px solid #6b7280;border-radius:8px}' +
    '.w button{background:var(--c);color:var(--f);border-color:var(--c)}.ft{display:flex;justify-content:space-between;gap:8px;padding:0 12px 10px}.ft a{color:inherit}' +
    '.k{max-height:55%;overflow:auto;padding:12px 14px;border-top:1px solid #e5e7eb}.k input{margin:8px 0 0}.ck{display:flex;gap:8px;font-size:12px;margin:6px 0}.ck input{width:auto;margin:2px 0 0}.e{color:#b91c1c}' +
    '@media (max-width:600px){.p{inset:0;width:auto;height:auto;max-width:none;max-height:none;border-radius:0}}' +
    '@media (prefers-reduced-motion:no-preference){.ty{animation:igrb 1.2s infinite}@keyframes igrb{50%{opacity:.4}}}';

/** Texto claro u oscuro sobre el color de la marca, el que tenga contraste AA. */
function fg(hex: string): string {
    const n = parseInt(hex.slice(1), 16);
    const l = [n >> 16, (n >> 8) & 255, n & 255].map((v) => ((v /= 255) <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4)));
    return 1.05 / (0.2126 * (l[0] ?? 0) + 0.7152 * (l[1] ?? 0) + 0.0722 * (l[2] ?? 0) + 0.05) >= 4.5 ? '#fff' : '#111827';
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

const ico = (d: string): SVGSVGElement => {
    const ns = 'http://www.w3.org/2000/svg';
    const s = document.createElementNS(ns, 'svg');
    const p = document.createElementNS(ns, 'path');
    s.setAttribute('viewBox', '0 0 24 24');
    s.setAttribute('aria-hidden', 'true');
    p.setAttribute('d', d);
    s.append(p);
    return s;
};

register({
    web_chat: (_h, live, x) => {
        if (!live || document.querySelector('[data-igr-w=chat]')) throw new Error('chat');
        const c = live.content;
        const cfg: ChatCfg = live.raw.chat ?? {};
        const hex = /^#[0-9a-f]{6}$/i;
        const color = [live.design.color, live.design.accent].filter((v): v is string => !!v && hex.test(v))[0] ?? '#4f46e5';
        const title = c.title || 'Chatea con nosotros';
        const key = 'igr_chat:' + (W.igrConfig?.siteId || x.base);
        let S = { token: null as string | null, cursor: null as string | null, unread: 0 };
        try {
            S = { ...S, ...(JSON.parse(localStorage.getItem(key) || '{}') as typeof S) };
        } catch {
            /* sin almacenamiento: vive mientras la página esté abierta */
        }
        const save = (): void => {
            try {
                localStorage.setItem(key, JSON.stringify(S));
            } catch {
                /* modo privado estricto */
            }
        };

        const host = overlayHost('chat');
        const root = host.attachShadow({ mode: 'open' });
        root.append(h('style', null, CSS));
        const wrap = h('div', { class: live.design.position === 'left' ? 'l' : null, style: '--c:' + color + ';--f:' + fg(color) });
        const pid = uid('c');
        const hid = uid('h');
        const badge = h('span', { class: 'n', 'aria-hidden': 'true', hidden: true });
        const bubble = h('button', { type: 'button', class: 'b', 'aria-expanded': 'false', 'aria-controls': pid }, ico('M4 3h16a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z'), badge);
        const who = h('h2', { id: hid }, cfg.agent_name || title);
        const state = h('p', null, c.subtitle || 'En línea');
        const close = h('button', { type: 'button', class: 'x', 'aria-label': 'Cerrar' }, '×');
        const num = String(cfg.whatsapp_number ?? '').replace(/\D/g, '');
        const wa = c.whatsapp && num.length >= 8 && num.length <= 15 ? h('a', { href: 'https://wa.me/' + num, target: '_blank', rel: 'noopener', 'aria-label': 'Seguir por WhatsApp' }, 'WhatsApp') : null;
        const list = h('div', { class: 'ls', role: 'log', 'aria-live': 'polite', 'aria-labelledby': hid });
        const typing = h('p', { class: 'ty', hidden: true }, 'escribiendo…');
        const ta = h('textarea', { rows: 1, maxlength: 1000, placeholder: c.placeholder || 'Escribe tu mensaje…', 'aria-label': c.placeholder || 'Escribe tu mensaje' });
        const form = h('form', { class: 'w' }, ta, h('button', { type: 'submit' }, 'Enviar'));
        const leave = h('button', { type: 'button', class: 'lk', hidden: !S.token }, 'Déjanos tu WhatsApp o correo');
        const privacy = safeUrl(cfg.privacy_url);
        const panel = h(
            'div',
            { class: 'p', id: pid, role: 'dialog', 'aria-labelledby': hid, hidden: true },
            h('div', { class: 'hd' }, h('div', null, who, state), wa, close),
            list,
            typing,
            form,
            h('div', { class: 'ft' }, leave, privacy ? h('a', { href: privacy, target: '_blank', rel: 'noopener' }, 'Política de privacidad') : null),
        );
        wrap.append(panel, bubble);
        root.append(wrap);

        let open = false;
        let opened = false;
        let loaded = false;
        let inflight = false;
        let noticed = false;
        let lastName = cfg.agent_name || '';
        let timer: ReturnType<typeof setTimeout> | undefined;
        let teaser: HTMLElement | null = null;
        let kf: HTMLElement | null = null;
        const seen: Record<string, 1> = {};
        const visible = (): boolean => !document.hidden;
        const down = (): void => void (list.scrollTop = list.scrollHeight);

        const paint = (): void => {
            badge.hidden = !S.unread;
            badge.textContent = S.unread > 9 ? '9+' : String(S.unread);
            bubble.setAttribute('aria-label', title + (S.unread ? ', ' + S.unread + (S.unread > 1 ? ' mensajes nuevos' : ' mensaje nuevo') : ''));
            leave.hidden = !S.token;
        };
        let au: HTMLAudioElement | undefined;
        const add = (m: Msg): void => {
            const v = m.from === 'visitor';
            if (!v && m.name && m.name !== lastName) list.append(h('p', { class: 'nm' }, (lastName = m.name)));
            const el = h('div', { class: v ? 'm v' : 'm' }, ...rich(m.text));
            if (m.audio) {
                const b = h('button', { type: 'button', class: 'lk' }, '🔊 Escuchar');
                b.addEventListener('click', () => {
                    au = au || new Audio();
                    au.src = x.base + 'chat/messages/' + m.id + '/audio?t=' + encodeURIComponent(S.token || '');
                    void au.play().catch(() => 0);
                });
                el.append(' ', b);
            }
            list.append(el);
        };
        const greet = (): void => {
            list.replaceChildren();
            if (c.greeting) add({ id: '', from: 'agent', text: c.greeting });
        };
        const reset = (): void => {
            S = { token: null, cursor: null, unread: 0 };
            loaded = noticed = false;
            clearTimeout(timer);
            greet();
            save();
            paint();
        };

        const schedule = (ms: number): void => {
            clearTimeout(timer);
            if (S.token && visible()) timer = setTimeout(poll, ms);
        };
        const apply = (d: Poll, first: boolean): void => {
            const ms = d.messages ?? [];
            const i = first && S.cursor ? ms.map((m) => m.id).indexOf(S.cursor) : -1;
            const fresh = first && S.cursor && i < 0 ? [] : ms.slice(i + 1);
            for (const m of ms) {
                if (seen[m.id] || !m.id) continue;
                seen[m.id] = 1;
                // Un mensaje propio que todavía espera la respuesta del envío: el mismo, no otro.
                const mine = m.from === 'visitor' ? Array.from(list.querySelectorAll('[data-t]')).filter((e) => e.getAttribute('data-t') === m.text)[0] : null;
                if (mine) mine.removeAttribute('data-t');
                else add(m);
                if (m.from !== 'visitor' && fresh.indexOf(m) >= 0 && !(open && visible())) S.unread++;
            }
            loaded = true;
            S.cursor = d.cursor || S.cursor;
            typing.hidden = !d.typing;
            const ag = d.agent;
            if (ag?.name) who.textContent = ag.name;
            state.textContent = ag ? 'En línea' : 'Te respondemos pronto';
            // Una persona tomó el chat o no hay nadie: que pueda dejar cómo seguir la conversación si se va.
            if ((!ag || ag.kind === 'person') && !noticed) {
                noticed = true;
                const b = h('button', { type: 'button', class: 'lk' }, 'Dejar mis datos');
                b.addEventListener('click', contact);
                list.append(h('p', { class: 'sy' }, 'Si te vas, déjanos tu WhatsApp o correo y seguimos la conversación. ', b));
            }
            if (ms.length) down();
            save();
            paint();
        };
        function poll(): void {
            if (!S.token || !visible() || inflight || !host.isConnected) return;
            inflight = true;
            const first = !loaded;
            void x.get<Poll>('chat/messages', { t: S.token, after: first ? null : S.cursor, seen: open ? 1 : null, page_url: x.pageUrl().slice(0, 2048), page_title: document.title.slice(0, 200) }).then((r) => {
                inflight = false;
                if (r.status === 401) return reset();
                if (r.status === 200) apply(r.data, first);
                schedule(r.status === 200 ? Math.min(60000, Math.max(1000, Number(r.data.poll_ms) || 8000)) : 15000);
            });
        }

        const send = (text: string, cid: string, el?: HTMLElement): void => {
            if (!el) {
                el = h('div', { class: 'm v', 'data-t': text }, ...rich(text));
                list.append(el);
                down();
            }
            el.className = 'm v';
            const pg = W.igrPage ?? {};
            const product = pg.product?.id ?? (pg.objectType === 'product' ? pg.objectId : null);
            const page = { url: x.pageUrl().slice(0, 2048), title: document.title.slice(0, 200), type: x.pageType, product_id: product != null ? String(product) : null };
            void x
                .post<Sent>('chat/messages', { aid: x.aid(), widget_id: live.id, chat_token: S.token, user_token: x.token() ?? null, client_id: cid, text, page })
                .then((r) => {
                    const d = r.data;
                    if (r.status === 401 && S.token) {
                        // Token vencido, de otro sitio o de una conversación borrada: empieza un chat nuevo con este mensaje.
                        reset();
                        list.append(el as HTMLElement);
                        return send(text, cid, el);
                    }
                    if (r.status === 200 || r.status === 201) {
                        if (d.message?.id) seen[d.message.id] = 1;
                        el?.removeAttribute('data-t');
                        if (!S.token) {
                            S.cursor = d.cursor || null;
                            loaded = true;
                        }
                        S.token = d.chat_token || S.token;
                        save();
                        paint();
                        return schedule(1000);
                    }
                    // Sin red o con un límite: el mismo mensaje se reintenta con el mismo client_id (no se duplica).
                    const node = el as HTMLElement;
                    node.className = 'm v f';
                    const retry = h('button', { type: 'button', class: 'r' }, r.status === 429 ? 'Espera un momento y toca para reintentar' : 'No se envió. Toca para reintentar');
                    retry.addEventListener('click', () => {
                        retry.remove();
                        send(text, cid, node);
                    });
                    node.after(retry);
                });
        };

        const toggle = (on: boolean): void => {
            open = on;
            panel.hidden = !on;
            bubble.setAttribute('aria-expanded', String(on));
            teaser?.remove();
            if (!on) return bubble.focus();
            S.unread = 0;
            save();
            paint();
            if (!opened) {
                opened = true;
                try {
                    W.igr?.push(['track', 'cta.clicked', { kind: 'custom', target: 'web_chat_open', label: title.slice(0, 300) }]);
                } catch {
                    /* sin tracker */
                }
            }
            down();
            ta.focus();
            poll();
        };

        /** «Déjanos tu WhatsApp o correo»: los datos y las casillas de cada canal, sin marcar. */
        function contact(): void {
            if (kf) return kf.querySelector('input')?.focus();
            const lg = legal(cfg.consent);
            const inp = (name: string, label: string, type: string): HTMLInputElement => h('input', { name, type, 'aria-label': label, placeholder: label, autocomplete: type === 'text' ? 'given-name' : type, maxlength: 200 });
            const nm = inp('name', 'Tu nombre', 'text');
            const ph = inp('phone', 'Tu WhatsApp', 'tel');
            const em = inp('email', 'Tu correo', 'email');
            const box = (ch: string): HTMLInputElement | null => (lg[ch] ? h('input', { type: 'checkbox', name: 'c_' + ch }) : null);
            const cw = box('whatsapp');
            const ce = box('email');
            const ck = (b: HTMLInputElement | null, ch: string): Node | null => (b ? h('label', { class: 'ck' }, b, h('span', null, lg[ch]?.label)) : null);
            const err = h('p', { class: 'e', role: 'alert' });
            const ok = h('button', { type: 'submit' }, 'Enviar');
            const no = h('button', { type: 'button' }, 'Cancelar');
            const f = (kf = h('form', { class: 'k', 'aria-label': 'Déjanos tu WhatsApp o correo' }, h('p', null, 'Déjanos tu WhatsApp o correo y seguimos la conversación aunque te vayas.'), nm, ph, ck(cw, 'whatsapp'), em, ck(ce, 'email'), err, h('div', null, ok, ' ', no)));
            no.addEventListener('click', () => {
                f.remove();
                kf = null;
                ta.focus();
            });
            f.addEventListener('submit', (ev) => {
                ev.preventDefault();
                const phone = ph.value.trim();
                const email = em.value.trim();
                if (phone.replace(/\D/g, '').length < 7 && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) return void (err.textContent = 'Escribe tu WhatsApp o tu correo.');
                ok.disabled = true;
                void x.post<{ ok?: boolean; message?: string }>('chat/contact', { chat_token: S.token, aid: x.aid(), name: nm.value.trim() || null, email: email || null, phone: phone || null, consents: { email: !!ce?.checked, whatsapp: !!cw?.checked } }).then((r) => {
                    ok.disabled = false;
                    if (r.status === 200) f.replaceChildren(h('p', { role: 'status' }, '¡Gracias! Si te vas, seguimos la conversación por ahí.'));
                    else err.textContent = (r.status === 422 && r.data.message) || 'No pudimos guardarlo. Inténtalo de nuevo.';
                });
            });
            form.before(f);
            nm.focus();
        }

        bubble.addEventListener('click', () => toggle(!open));
        close.addEventListener('click', () => toggle(false));
        leave.addEventListener('click', contact);
        wa?.addEventListener('click', () => {
            wa.setAttribute('href', waLink(x, num, 'Hola, vengo del chat de la web', 'Seguir por WhatsApp'));
            x.flush();
        });
        root.addEventListener('keydown', (ev) => {
            const e = ev as KeyboardEvent;
            if (e.key === 'Escape' && open) toggle(false);
        });
        const submit = (e: Event): void => {
            e.preventDefault();
            const text = ta.value.trim().slice(0, 1000);
            if (!text) return;
            ta.value = '';
            send(text, uuid());
        };
        // Enter envía; Shift+Enter, una línea nueva.
        ta.addEventListener('keydown', (e) => e.key === 'Enter' && !e.shiftKey && submit(e));
        form.addEventListener('submit', submit);
        document.addEventListener('visibilitychange', () => (visible() ? poll() : clearTimeout(timer)));

        // Apertura cuando el comprador duda: una vez por sesión, en los tipos de página elegidos y nunca en el checkout.
        const pr = c.proactive ?? {};
        const types = pr.page_types && pr.page_types.length ? pr.page_types : ['product', 'cart'];
        let once = false;
        try {
            once = !!sessionStorage.getItem(SEEN);
        } catch {
            /* sin sesión: se decide en esta página */
        }
        if (pr.enabled && pr.text && !once && x.pageType !== 'checkout' && types.indexOf(x.pageType) >= 0) {
            setTimeout(() => {
                if (open || S.token) return;
                try {
                    sessionStorage.setItem(SEEN, '1');
                } catch {
                    /* sin sesión */
                }
                const go = h('button', { type: 'button' }, pr.text);
                const x2 = h('button', { type: 'button', class: 'x', 'aria-label': 'Cerrar' }, '×');
                teaser = h('div', { class: 't', role: 'status' }, go, x2);
                go.addEventListener('click', () => toggle(true));
                x2.addEventListener('click', () => teaser?.remove());
                wrap.append(teaser);
            }, Math.max(0, Number(pr.delay ?? 30)) * 1000);
        }

        greet();
        paint();
        poll();
    },
});
