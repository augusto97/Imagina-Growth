/*
 * Mis recompensas y el programa en la tienda (igr-w-loyalty.js, M13 y M14; 0.30.0, W6):
 * - slot `loyalty`: con sesión, puntos, «Tus cupones» (0.84.0), nivel, saldo, canje, formas de ganar, invitar amigos y los
 *   últimos movimientos; sin sesión, el programa con «Crear mi cuenta» e «Iniciar sesión». Canjear pregunta antes y una
 *   recompensa con el cupón sin usar no se canjea otra vez.
 * - slot `program` (`[igr_program]`): la página del programa (`GET /program`) con los mismos botones.
 * - `rewards` de `widgets.json`: el botón flotante que abre un panel con lo mismo que el slot `loyalty`.
 * La sesión es `igrUser.token` (Mi cuenta y checkout) o, en una página en caché, el token que da el plugin por
 * admin-ajax (`igrConfig.account.ajax`, mismo origen, una vez por carga y solo cuando hace falta): el HTML no cambia.
 */
import { storeCss } from './lib/color';
import { applyButton } from './lib/coupon';
import { collapse, copyButton, h, loc, money, overlayHost, register, safeUrl, shadow, uid } from './lib/dom';
import type { Coupon, Ctx } from './lib/types';

/** Un cupón sin usar de la persona (hub 0.84.0); sin `code`, la tienda todavía lo está creando. */
interface Mine {
    id: string;
    code?: string | null;
    description?: string;
    expires_at?: string | null;
    reward_id?: string | null;
}

interface Me {
    coupons?: Mine[];
    points?: { balance?: number; pending?: number; currency_name?: string; currency_singular?: string; expiring?: { points?: number; at?: string } | null };
    tier?: { name?: string; next_name?: string | null; progress_pct?: number; /** «Te faltan $50.000 en compras para llegar a Plata.» (hub 0.81.0). */ missing?: string | null; benefits?: string[] } | null;
    wallet?: { balance?: string; currency?: string } | null;
    referral?: { code?: string; link?: string; share_text?: string; friend_reward?: string; referrer_reward?: string } | null;
    /** `needed` (hub 0.78.0): lo que hay que tener para canjearla si el mínimo del programa pide más de lo que cuesta. */
    rewards?: { id: string; name: string; points: number; needed?: number; kind?: string }[];
    history?: { date?: string; points?: number; label?: string; state?: string }[];
    ways_to_earn?: string[];
}

interface Program {
    active?: boolean;
    explainer?: { title?: string; intro?: string; sections?: { title?: string; items?: string[] }[] } | null;
}

/** `igrConfig.account` (plugin 0.1.10): Mi cuenta, «Mis recompensas», si se pueden crear cuentas y admin-ajax. */
interface Account {
    url?: string;
    rewards?: string;
    register?: boolean;
    ajax?: string;
}

const CSS =
    '.lc{display:grid;gap:16px}.cd{border:1px solid #e5e7eb;border-radius:12px;padding:16px}.big{font-size:32px;font-weight:700;line-height:1.1;margin:0}' +
    '.sm{font-size:13px;color:#4b5563}.pg{height:10px;border-radius:5px;background:#e5e7eb;overflow:hidden;margin:8px 0}.pg i{display:block;height:100%;background:var(--a)}' +
    '.rw,.hs{list-style:none;margin:0;padding:0}.rw li,.hs li{display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between;border-top:1px solid #e5e7eb;padding:10px 0}' +
    '.cp{display:flex;gap:8px;align-items:center;border:2px dashed var(--a);border-radius:8px;padding:6px 10px;width:100%}.cp strong{letter-spacing:1px}' +
    '.lk{display:flex;gap:8px}.lk input{flex:1}.wa{display:inline-block;margin-top:8px;padding:9px 16px;border-radius:8px;background:#128c3a;color:#fff;text-decoration:none;font-weight:600}' +
    'ul.bn{margin:6px 0 0;padding-left:18px}.ng{color:#b91c1c}del{color:#6b7280}.ac{display:flex;flex-wrap:wrap;gap:8px;align-items:center}' +
    '.bt{display:inline-block;padding:9px 16px;border-radius:8px;border:1px solid var(--a);background:var(--a);color:var(--at);text-decoration:none;font-weight:600}.bt.s{background:transparent;color:var(--a)}' +
    '.rw p,.tk{width:100%;margin:0}.tk{max-width:420px}.tk .cp strong{flex:1}.ap{margin-top:8px}.ap p{margin:0}' +
    // El botón flotante y su panel (a la izquierda por defecto: a la derecha suelen estar el chat y WhatsApp).
    '.lb{position:fixed;bottom:calc(16px + var(--igb,0px) + var(--igs,0px));z-index:2147482998;display:inline-flex;align-items:center;gap:8px;max-width:calc(100% - 32px);padding:12px 18px;border:0;border-radius:99px;font-weight:600;box-shadow:0 6px 20px rgba(0,0,0,.25)}' +
    '.lb svg{width:20px;height:20px}.L{left:16px}.R{right:16px}[hidden]{display:none!important}' +
    '.pn{position:fixed;bottom:calc(76px + var(--igb,0px) + var(--igs,0px));z-index:2147482999;width:min(400px,calc(100% - 32px));max-height:min(640px,calc(100% - 100px - var(--igb,0px) - var(--igs,0px)));overflow:auto;background:#fff;border-radius:16px;box-shadow:0 12px 40px rgba(0,0,0,.3);padding:0 16px 16px}' +
    '.ph{position:sticky;top:0;display:flex;justify-content:space-between;align-items:center;background:#fff;padding:12px 0;z-index:1}.x{padding:2px 12px;font-size:20px;line-height:1.2}' +
    '@media (max-width:480px){.pn{left:0;right:0;bottom:0;width:100%;max-height:85vh;border-radius:16px 16px 0 0}}';

const GIFT =
    '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 12v9H4v-9M2 7h20v5H2zM12 21V7M12 7H7.5a2.5 2.5 0 1 1 0-5C11 2 12 7 12 7zM12 7h4.5a2.5 2.5 0 1 0 0-5C13 2 12 7 12 7z"/></svg>';

const STATE: Record<string, string> = { pending: 'por confirmar', reversed: 'anulados', expired: 'vencidos' };

function date(iso?: string): string {
    const d = iso ? new Date(iso + (iso.length === 10 ? 'T12:00:00' : '')) : null;
    return d && !isNaN(d.getTime()) ? d.toLocaleDateString(loc(), { day: 'numeric', month: 'long', year: 'numeric' }) : '';
}

const num = (n: number): string => n.toLocaleString(loc());
const acct = (): Account => (window as unknown as { igrConfig?: { account?: Account } }).igrConfig?.account || {};
const say = (box: HTMLElement, t: string): void => box.replaceChildren(h('p', { role: 'status' }, t));
const list = (items: string[]): HTMLElement => h('ul', { class: 'bn' }, ...items.map((i) => h('li', null, i)));

let tk: Promise<string | null> | undefined;

/** El token de la persona: el de la página o el que da el plugin a quien tiene sesión (null sin sesión). */
function session(x: Ctx): Promise<string | null> {
    const t = x.token();
    const a = safeUrl(acct().ajax);
    if (t || !a) return Promise.resolve(t || null);
    return (tk =
        tk ||
        fetch(a + (a.indexOf('?') < 0 ? '?' : '&') + 'action=igr_token', { credentials: 'same-origin', cache: 'no-store' })
            .then((r) => (r.ok ? r.json() : null))
            .then(
                (d: { token?: unknown } | null) => (d && typeof d.token === 'string' && /^[\w-]+\.[0-9a-f]{64}$/.test(d.token) ? d.token : null),
                () => null,
            ));
}

/** El código para copiar y, en WooCommerce, «Usar ahora»: queda puesto en el carrito, o apenas agregue algo. */
function ticket(code: string): HTMLElement {
    const use = applyButton(code, 'Usar ahora');
    use?.lastElementChild?.setAttribute('role', 'status');
    return h('div', { class: 'tk' }, h('div', { class: 'cp' }, h('strong', null, code), copyButton(code)), use);
}

/** Los botones de la cuenta: «Ver mis recompensas» con sesión; «Crear mi cuenta» e «Iniciar sesión» sin ella. */
function cta(logged: boolean): HTMLElement | null {
    const a = acct();
    const url = safeUrl(a.url);
    if (logged) {
        const to = safeUrl(a.rewards) || url;
        return to ? h('p', { class: 'ac' }, h('a', { class: 'bt', href: to }, 'Ver mis recompensas')) : null;
    }
    if (!url) return h('p', null, 'Inicia sesión en tu cuenta de la tienda para ver tus recompensas.');
    return h('p', { class: 'ac' }, a.register ? h('a', { class: 'bt', href: url }, 'Crear mi cuenta') : null, h('a', { class: a.register ? 'bt s' : 'bt', href: url }, 'Iniciar sesión'));
}

/** El programa (`GET /program`) con los botones de la cuenta. Sin programa: el slot `program` se recoge. */
function explain(box: HTMLElement, x: Ctx, logged: boolean, host: HTMLElement | null): void {
    void x.get<Program>('program').then((r) => {
        const e = r.data.explainer;
        if (r.status !== 200 || !r.data.active || !e) return host ? collapse(host) : say(box, 'Inicia sesión para ver tus recompensas.');
        const id = uid('p');
        const parts = (e.sections || []).filter((s) => s && s.items && s.items.length);
        box.replaceChildren(
            h('div', null, h('h2', { id }, e.title || 'Programa de recompensas'), e.intro ? h('p', null, e.intro) : null, cta(logged)),
            ...parts.map((s) => h('section', { class: 'cd' }, h('h3', null, s.title || ''), list(s.items as string[]))),
        );
        box.setAttribute('aria-labelledby', id);
    });
}

/** «Mis recompensas» completo de la persona con sesión. */
function mine(box: HTMLElement, x: Ctx, token: string): void {
    const syncs: (() => void)[] = [];
    void x.get<Me>('me', { token }).then((r) => {
        if (r.status === 401) return say(box, 'Tu sesión venció. Recarga la página para ver tus recompensas.');
        if (r.status !== 200) return say(box, 'No pudimos cargar tus recompensas. Inténtalo más tarde.');
        const me = r.data;
        const pts = me.points || {};
        const name = pts.currency_name || 'puntos';
        // «1 punto» y no «1 puntos» (0.59.0): el hub manda el singular; un hub anterior, solo el plural.
        const one = pts.currency_singular || (pts.currency_name ? name : 'punto');
        const unit = (n: number): string => (Math.abs(n) === 1 ? one : name);
        let balance = Number(pts.balance) || 0;
        const id = uid('l');
        const bal = h('p', { class: 'big' }, num(balance));
        const out: Node[] = [
            h(
                'section',
                { class: 'cd', 'aria-labelledby': id },
                h('h2', { id }, 'Mis ' + name),
                bal,
                Number(pts.pending) > 0 ? h('p', { class: 'sm' }, num(Number(pts.pending)) + ' por confirmar (se suman cuando se entregue tu pedido).') : null,
                pts.expiring && Number(pts.expiring.points) > 0 ? h('p', { class: 'sm' }, num(Number(pts.expiring.points)) + ' vencen el ' + date(pts.expiring.at) + '.') : null,
            ),
        ];
        const coupons = (me.coupons || []).filter((c) => c && c.id);
        if (coupons.length) {
            const rows = coupons.map((c) =>
                h(
                    'li',
                    null,
                    h('span', null, c.description || 'Cupón', h('br'), h('span', { class: 'sm' }, !c.code ? 'Lo estamos creando. Vuelve en unos minutos.' : c.expires_at ? 'Vence el ' + date(c.expires_at) + '.' : '')),
                    c.code ? ticket(c.code) : null,
                ),
            );
            out.push(h('section', { class: 'cd' }, h('h3', null, 'Tus cupones'), h('ul', { class: 'hs' }, ...rows)));
        }
        const tier = me.tier;
        // Sin nivel todavía también se ve cuánto falta para el primero (0.81.0).
        if (tier && (tier.name || tier.next_name)) {
            const pct = Math.max(0, Math.min(100, Number(tier.progress_pct) || 0));
            out.push(
                h(
                    'section',
                    { class: 'cd' },
                    h('h3', null, tier.name ? 'Tu nivel: ' + tier.name : 'Tu primer nivel: ' + tier.next_name),
                    tier.next_name ? h('div', { class: 'pg', role: 'progressbar', 'aria-valuemin': 0, 'aria-valuemax': 100, 'aria-valuenow': pct, 'aria-label': 'Avance hacia ' + tier.next_name }, h('i', { style: 'width:' + pct + '%' })) : null,
                    tier.next_name ? h('p', { class: 'sm' }, tier.missing || pct + '% del camino a ' + tier.next_name + '.') : null,
                    tier.benefits && tier.benefits.length ? list(tier.benefits) : null,
                ),
            );
        }
        if (me.wallet && Number(me.wallet.balance) > 0) {
            out.push(h('section', { class: 'cd' }, h('h3', null, 'Saldo a favor'), h('p', { class: 'big' }, money(me.wallet.balance, me.wallet.currency || x.currency)), h('p', { class: 'sm' }, 'Úsalo en tu próxima compra con el botón «Usar saldo» del checkout.')));
        }
        const rewards = (me.rewards || []).filter((rw) => rw && rw.id && rw.name);
        if (rewards.length) {
            const items = rewards.map((rw) => {
                const li = h('li', null, h('span', null, h('strong', null, rw.name), h('br'), h('span', { class: 'sm' }, num(rw.points) + ' ' + unit(rw.points))));
                // Con su cupón sin usar, el hub devolvería el mismo: aquí se dice y no se ofrece (0.84.0).
                if (coupons.some((c) => c.reward_id === rw.id)) {
                    li.append(h('span', { class: 'sm' }, 'Ya tienes este cupón.'));
                    return li;
                }
                const btn = h('button', { type: 'button' });
                const no = h('button', { type: 'button', class: 's' }, 'No');
                const why = h('span', { class: 'sm', 'aria-live': 'polite' });
                // Los botones y «Te faltan…» juntos a la derecha (con tres hijos, el botón quedaba en el medio); si no caben,
                // los dos botones bajan juntos.
                const acts = h('span', { class: 'ac' }, why, h('span', { class: 'ac' }, btn));
                const note = h('p', { class: 'sm', role: 'status' });
                li.append(acts);
                // Cuándo se preguntó «¿Canjear 500 puntos?»: los puntos salen con el segundo toque, no con un doble toque.
                let asked = 0;
                const label = (t: string): void => {
                    btn.textContent = t;
                    btn.setAttribute('aria-label', t + ': ' + rw.name);
                };
                const sync = (): void => {
                    const short = (rw.needed ?? rw.points) - balance;
                    asked = 0;
                    no.remove();
                    label('Canjear');
                    btn.disabled = short > 0;
                    why.textContent = short > 0 ? 'Te faltan ' + num(short) + '.' : '';
                };
                const got = (code: string): void => {
                    note.textContent = 'Listo. Siempre lo encuentras en «Tus cupones».';
                    li.append(ticket(code));
                    li.querySelector<HTMLElement>('.cp button')?.focus();
                };
                // La tienda no alcanzó a crearlo: se pregunta unos segundos más.
                const wait = (id: string, n: number): void =>
                    void setTimeout(() => {
                        if (!li.isConnected) return;
                        void x.get<Me>('me', { token }).then((q) => {
                            const c = (q.data.coupons || []).find((y) => y.id === id);
                            if (c?.code) got(c.code);
                            else if (n) wait(id, n - 1);
                        });
                    }, 3e3);
                no.addEventListener('click', () => {
                    sync();
                    btn.focus();
                });
                btn.addEventListener('click', () => {
                    const now = Date.now();
                    if (!asked) {
                        asked = now;
                        btn.after(no);
                        label('Sí, canjear');
                        why.textContent = '¿Canjear ' + num(rw.points) + ' ' + unit(rw.points) + '?';
                        return;
                    }
                    if (now - asked < 400) return;
                    btn.disabled = true;
                    no.remove();
                    why.textContent = 'Canjeando…';
                    void x
                        .post<{ coupon?: Coupon; pending?: { coupon: string }; wallet?: { balance?: string; currency?: string }; balance?: number; message?: string; error?: { message?: string } }>('me/redeem', { token, reward_id: rw.id })
                        .then(({ status, data: d }) => {
                            const code = d.coupon?.code;
                            if (status === 200 && (code || d.wallet || d.pending)) {
                                balance = Number(d.balance ?? balance - rw.points);
                                bal.textContent = num(balance);
                                for (const f of syncs) f();
                                li.append(note);
                                // Saldo a favor: se puede canjear otra vez. Un cupón, no.
                                if (d.wallet) note.textContent = 'Listo. Tu saldo a favor ahora es ' + money(d.wallet.balance, d.wallet.currency || x.currency) + '.';
                                else {
                                    acts.remove();
                                    if (code) got(code);
                                    else {
                                        note.textContent = d.message || 'Estamos creando tu cupón.';
                                        wait(d.pending?.coupon as string, 4);
                                    }
                                }
                            } else {
                                sync();
                                why.textContent = d.message || d.error?.message || (status === 401 ? 'Tu sesión venció. Recarga la página.' : 'No pudimos canjear esta recompensa.');
                            }
                        });
                });
                syncs.push(sync);
                sync();
                return li;
            });
            out.push(h('section', { class: 'cd' }, h('h3', null, 'Canjea tus ' + name), h('ul', { class: 'rw' }, ...items)));
        }
        const ways = (me.ways_to_earn || []).filter((w) => typeof w === 'string' && w);
        if (ways.length) out.push(h('section', { class: 'cd' }, h('h3', null, 'Cómo ganar más ' + name), list(ways)));
        const ref = me.referral;
        if (ref && ref.link && /^https?:\/\//.test(ref.link)) {
            const lid = uid('k');
            // El texto del programa ya puede traer el enlace ({enlace}); si no, va al final.
            const text = ref.share_text && ref.share_text.indexOf(ref.link) >= 0 ? ref.share_text : ((ref.share_text || '') + ' ' + ref.link).trim();
            const share = h('a', { class: 'wa', href: 'https://wa.me/?text=' + encodeURIComponent(text), target: '_blank', rel: 'noopener' }, 'Compartir por WhatsApp');
            share.addEventListener('click', () => void x.post('me/share', { token, channel: 'whatsapp' }));
            const gift = [ref.friend_reward ? 'Tu amigo recibe ' + ref.friend_reward : '', ref.referrer_reward ? 'tú ganas ' + ref.referrer_reward : ''].filter(Boolean).join(' y ');
            out.push(
                h(
                    'section',
                    { class: 'cd' },
                    h('h3', null, 'Invita a tus amigos'),
                    gift ? h('p', null, gift + '.') : null,
                    h('label', { for: lid, class: 'sm' }, 'Tu enlace para compartir'),
                    h('div', { class: 'lk' }, h('input', { id: lid, type: 'text', readonly: true, value: ref.link }), copyButton(ref.link, 'Copiar enlace')),
                    share,
                ),
            );
        }
        // Los últimos movimientos: una compra pendiente y su confirmación son una sola línea.
        const hist = (me.history || []).filter((e) => e && e.label);
        if (hist.length) {
            const rows = hist.map((e) => {
                const p = Number(e.points) || 0;
                const st = STATE[e.state || ''];
                const n = (p > 0 ? '+' : '') + num(p);
                return h('li', null, h('span', null, e.label as string, h('br'), h('span', { class: 'sm' }, date(e.date) + (st ? ' · ' + st : ''))), e.state === 'reversed' ? h('del', null, n) : h('strong', { class: p < 0 ? 'ng' : null }, n));
            });
            out.push(h('section', { class: 'cd' }, h('h3', null, 'Tus movimientos'), h('ul', { class: 'hs' }, ...rows)));
        }
        box.replaceChildren(...out);
    });
}

/** Lo de la persona según su sesión: con ella, lo suyo (o el programa en `[igr_program]`); sin ella, el programa. */
function fill(box: HTMLElement, x: Ctx, program: boolean, host: HTMLElement | null): void {
    void session(x).then((token) => (token && !program ? mine(box, x, token) : explain(box, x, !!token, host)));
}

function slot(host: HTMLElement | null, x: Ctx, program: boolean): void {
    if (!host) return;
    const box = h('div', { class: 'lc' });
    shadow(host, CSS + storeCss(x.theme)).append(box);
    fill(box, x, program, program ? host : null);
}

/** El botón flotante de recompensas (`rewards` de widgets.json) y su panel, que se llena la primera vez que se abre. */
function launcher(x: Ctx, cfg: { position?: string; label?: string }): void {
    if (document.querySelector('[data-igr-w=rewards]')) return;
    const root = shadow(overlayHost('rewards'), CSS + storeCss(x.theme));
    const side = cfg.position === 'right' ? 'R' : 'L';
    const label = cfg.label || 'Mis recompensas';
    const pid = uid('r');
    const hid = uid('h');
    const icon = h('span', { 'aria-hidden': 'true' });
    icon.innerHTML = GIFT;
    const btn = h('button', { type: 'button', class: 'lb ' + side, 'aria-haspopup': 'dialog', 'aria-expanded': 'false', 'aria-controls': pid }, icon, label);
    const close = h('button', { type: 'button', class: 's x', 'aria-label': 'Cerrar' }, '×');
    const box = h('div', { class: 'lc' });
    const panel = h('div', { class: 'pn ' + side, id: pid, role: 'dialog', 'aria-labelledby': hid, hidden: true }, h('div', { class: 'ph' }, h('strong', { id: hid }, label), close), box);
    let loaded = false;
    const toggle = (open: boolean): void => {
        panel.hidden = !open;
        btn.setAttribute('aria-expanded', String(open));
        if (open && !loaded) {
            loaded = true;
            say(box, 'Cargando…');
            fill(box, x, false, null);
        }
        (open ? close : btn).focus();
    };
    btn.addEventListener('click', () => toggle(panel.hidden));
    close.addEventListener('click', () => toggle(false));
    panel.addEventListener('keydown', (e) => e.key === 'Escape' && toggle(false));
    root.append(btn, panel);
    x.stack(2, btn);
}

register({
    loyalty: (host, _w, x) => slot(host, x, false),
    program: (host, _w, x) => slot(host, x, true),
    rewards: (_h, _w, x, c) => launcher(x, c || {}),
});
