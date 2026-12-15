/*
 * «Usar saldo» y canje de puntos en el checkout (igr-wallet.js, M13, api-connector.md §5.5). Lo encola el plugin solo
 * en el checkout y solo para clientes con sesión. Con `igrUser.token` pide `/me` una vez:
 * - Saldo (`[data-igr-wallet]`): si hay, el botón; el clic llama al plugin (wc-ajax), que llama al hub (firmado, 3 s)
 *   y aplica el cupón de un solo uso al carrito.
 * - Puntos (0.56.0, plugin 0.1.19, `[data-igr-points]`): «Tienes 1.250 puntos» y las recompensas que alcanzan (sin las
 *   de saldo) con «Canjear». El clic canjea con `/me/redeem` (el hub crea el cupón en el sitio en esa misma llamada) y
 *   el plugin solo lo aplica con `?wc-ajax=igr_points_apply`: no hay otra llamada al hub desde WordPress.
 */
interface WWin {
    igrConfig?: { widgetsUrl?: string; currency?: string };
    igrUser?: { token?: string };
    jQuery?: (el: unknown) => { trigger: (ev: string) => void };
    wp?: { data?: { dispatch?: (store: string) => { invalidateResolutionForStore?: () => void } | undefined } };
}

interface Reward {
    id?: string;
    name?: string;
    label?: string;
    points?: number;
    kind?: string;
    affordable?: boolean;
    min_order?: string | null;
}

export interface Me {
    wallet?: { balance?: string; currency?: string };
    points?: { balance?: number; currency_name?: string; currency_singular?: string };
    rewards?: Reward[];
}

interface Redeemed {
    ok?: boolean;
    balance?: number;
    coupon?: { code?: string; expires_at?: string };
    error?: { code?: string; message?: string };
}

interface Res {
    ok?: boolean;
    message?: string;
}

const W = window as unknown as WWin;

function loc(): string {
    const l = document.documentElement.lang;
    return /^es([-_]|$)/i.test(l) ? l.replace('_', '-') : 'es-CO';
}

export function fmt(v: string | number, currency: string): string {
    const n = Number(v);
    try {
        return new Intl.NumberFormat(loc(), { style: 'currency', currency, minimumFractionDigits: n % 1 ? 2 : 0 }).format(n);
    } catch {
        return String(v);
    }
}

const num = (n: unknown): string => new Intl.NumberFormat(loc()).format(Number(n) || 0);

/** Fecha `2026-12-22` del canje en palabras («22 de diciembre»), o vacío. */
export function day(iso?: string): string {
    const m = /^(\d{4})-(\d\d)-(\d\d)/.exec(iso || '');
    return m ? new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])).toLocaleDateString('es-CO', { day: 'numeric', month: 'long' }) : '';
}

function show(...els: HTMLElement[]): void {
    for (const e of els) {
        e.hidden = false;
        e.style.display = '';
    }
}

function el<K extends keyof HTMLElementTagNameMap>(tag: K, text = ''): HTMLElementTagNameMap[K] {
    const e = document.createElement(tag);
    e.textContent = text;
    return e;
}

/** Refresca el checkout clásico o el de bloques para que se vea el cupón. */
function refresh(): void {
    try {
        const cart = W.wp?.data?.dispatch?.('wc/store/cart');
        if (cart && cart.invalidateResolutionForStore) cart.invalidateResolutionForStore();
    } catch {
        /* sin bloques */
    }
    try {
        W.jQuery?.(document.body).trigger('update_checkout');
    } catch {
        /* sin jQuery */
    }
}

/** POST al plugin (wc-ajax) con la cookie de la sesión. */
function plugin(url: string, body: Record<string, string>): Promise<Res> {
    return fetch(url, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams(body) }).then((r) => r.json().catch(() => ({})));
}

function wallet(slot: HTMLElement, me: Me): void {
    const box = slot.querySelector<HTMLElement>('[data-igr-wallet]');
    const ajax = slot.getAttribute('data-ajax');
    const nonce = slot.getAttribute('data-nonce');
    const w = me.wallet || {};
    const bal = Number(w.balance);
    if (!box || !ajax || !nonce || !(bal > 0)) return;
    const text = box.querySelector('[data-igr-wallet-text]');
    const btn = box.querySelector('button');
    const msg = box.querySelector('[data-igr-wallet-msg]');
    if (!text || !btn || !msg) return;
    text.textContent = 'Tienes ' + fmt(bal, w.currency || W.igrConfig?.currency || 'COP') + ' de saldo a favor.';
    show(slot, box);
    btn.addEventListener('click', () => {
        btn.disabled = true;
        msg.textContent = '';
        plugin(ajax, { security: nonce })
            .then((res) => {
                msg.textContent = res.message || (res.ok ? 'Aplicamos tu saldo.' : 'No pudimos usar tu saldo ahora.');
                if (res.ok) {
                    btn.hidden = true;
                    refresh();
                } else btn.disabled = false;
            })
            .catch(() => {
                msg.textContent = 'No pudimos usar tu saldo ahora.';
                btn.disabled = false;
            });
    });
}

const BUSY = 'Estamos procesando otro canje. Inténtalo de nuevo en unos segundos.';
const FAIL = 'No pudimos crear tu cupón ahora. Inténtalo de nuevo.';
/** Mensajes propios por `error.code` de `/me/redeem`; otro código usa el mensaje del hub o FAIL. */
const ERR: Record<string, string> = {
    insufficient_points: 'No tienes puntos suficientes para esta recompensa.',
    busy: BUSY,
    rate_limited: BUSY,
    invalid_token: 'Recarga la página e inténtalo de nuevo.',
};

function points(slot: HTMLElement, me: Me, base: string, token: string): void {
    const box = slot.querySelector<HTMLElement>('[data-igr-points]');
    const ajax = slot.getAttribute('data-points-ajax');
    const nonce = slot.getAttribute('data-points-nonce');
    const pts = me.points || {};
    const bal = Number(pts.balance);
    const list = (me.rewards || []).filter((r) => r && r.affordable && r.kind !== 'wallet' && r.id);
    if (!box || !ajax || !nonce || !(bal > 0) || !list.length) return;
    const many = pts.currency_name || 'puntos';
    // «1 punto» y no «1 puntos» (0.59.0): el hub manda el singular; un hub anterior, solo el plural.
    const one = pts.currency_singular || (pts.currency_name ? many : 'punto');
    const unit = (n: number): string => (n === 1 ? one : many);
    const head = el('p', 'Tienes ' + num(bal) + ' ' + unit(bal) + '.');
    const ul = el('ul');
    ul.style.cssText = 'list-style:none;margin:8px 0;padding:0';
    const msg = el('p');
    msg.setAttribute('role', 'status');
    msg.setAttribute('aria-live', 'polite');
    const btns: HTMLButtonElement[] = [];
    const again = (t: string): void => {
        msg.textContent = t;
        for (const b of btns) b.disabled = false;
    };
    const redeem = (r: Reward): void => {
        for (const b of btns) b.disabled = true;
        msg.textContent = 'Canjeando…';
        fetch(base + 'me/redeem', { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'text/plain;charset=UTF-8' }, body: JSON.stringify({ token, reward_id: r.id }) })
            .then((res) => res.json().catch(() => ({})))
            .then((d: Redeemed) => {
                const c = d.coupon || {};
                const e = d.error || {};
                const code = c.code;
                if (!d.ok || !code) return again(ERR[e.code || ''] || e.message || FAIL);
                // Los puntos ya se canjearon: no se ofrece canjear otra vez en esta página.
                ul.remove();
                if (typeof d.balance === 'number') head.textContent = 'Tienes ' + num(d.balance) + ' ' + unit(d.balance) + '.';
                const until = day(c.expires_at);
                const note = until ? ' Si no terminas la compra, el cupón queda en tu cuenta hasta el ' + until + '.' : '';
                const manual = (why?: string): void => {
                    msg.textContent = (why ? why + ' ' : '') + 'Tu cupón es ' + code + ': escríbelo en el campo de cupón.' + note;
                };
                return plugin(ajax, { security: nonce, code }).then((a) => {
                    if (!a.ok) return manual(a.message);
                    msg.textContent = (a.message || 'Listo: aplicamos tu cupón.') + note;
                    refresh();
                }, () => manual());
            })
            .catch(() => again(FAIL));
    };
    // `min_order` llega como texto de dinero; si viene como monto («50000.00»), se formatea en la moneda de la tienda.
    const cur = (me.wallet || {}).currency || (W.igrConfig || {}).currency || 'COP';
    const min = (v: string): string => (/^\d+(\.\d+)?$/.test(v) ? fmt(v, cur) : v);
    for (const r of list) {
        const name = r.label || r.name || '';
        const li = el('li', name + ' · ' + num(r.points) + ' ' + unit(Number(r.points)) + (r.min_order ? ' · compra mínima de ' + min(r.min_order) : '') + ' ');
        li.style.margin = '4px 0';
        const b = el('button', 'Canjear');
        b.type = 'button';
        b.className = 'button';
        b.setAttribute('aria-label', 'Canjear ' + name);
        b.addEventListener('click', () => redeem(r));
        btns.push(b);
        li.append(b);
        ul.append(li);
    }
    box.append(head, ul, msg);
    show(slot, box);
}

export function init(slot: HTMLElement): void {
    const token = W.igrUser?.token;
    const base = (W.igrConfig?.widgetsUrl ?? '').replace(/widgets\.json(\?.*)?$/, '');
    if (!token || !base || !(slot.getAttribute('data-ajax') || slot.getAttribute('data-points-ajax'))) return;
    fetch(base + 'me?token=' + encodeURIComponent(token), { credentials: 'omit' })
        .then((r) => (r.ok ? r.json() : null))
        .then((me: Me | null) => {
            if (!me) return;
            wallet(slot, me);
            points(slot, me, base, token);
        })
        .catch(() => undefined);
}

try {
    document.querySelectorAll<HTMLElement>('[data-igr-slot="wallet"]').forEach(init);
} catch {
    /* nunca hacia la página */
}
