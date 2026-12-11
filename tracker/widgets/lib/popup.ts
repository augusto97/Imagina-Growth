/*
 * Lo que convierte en el popup, el teaser y la ruleta (0.30.0, revisión de módulos W3 y W4): «Recíbelo por WhatsApp»,
 * «No, gracias» y «Aplicar a mi carrito». Lo cargan igr-w-capture.js e igr-w-wheel.js; el quiz no.
 */
import { h } from './dom';
import { sent, type Extras, type Frame } from './forms';
import type { Ctx, Live } from './types';

export const POPUP_CSS =
    '.no{display:block;margin:6px auto 0;padding:8px 12px;background:none;border:0;color:inherit;text-decoration:underline;font-size:14px}' +
    '.or{text-align:center;margin:10px 0 6px;font-size:13px}' +
    // Verde de WhatsApp con texto oscuro (9,7:1).
    '.wa{display:flex;align-items:center;justify-content:center;border-radius:8px;padding:12px 16px;background:#25d366;color:#0b141a;font-weight:700;text-decoration:none;text-align:center}' +
    '.ap{margin:0 0 8px}.ap button{width:100%}';

/** Alfabeto de los códigos de WhatsApp del hub (`WaCodes`): sin letras ni números que se confunden. */
const ABC = 'ACDEFGHJKMNPQRTUVWXY34679';

/** Código del toque: `W` + 7, el que va en «(ref: …)» del mensaje y el que el hub espera (`WidgetClaimCode`). */
export function claimCode(): string {
    const b = new Uint8Array(7);
    crypto.getRandomValues(b);
    let s = 'W';
    for (const n of b) s += ABC[n % 25];
    return s;
}

function cookie(n: string): string {
    const m = document.cookie.match(new RegExp('(?:^|; )' + n + '=([^;]*)'));
    return m ? decodeURIComponent(m[1] as string) : '';
}

/** Avisa al hub del toque antes de abrir WhatsApp (sin esperar: `keepalive` aunque el celular cambie a la app). */
function register(x: Ctx, live: Live, code: string): void {
    try {
        void fetch(x.base + 'widgets/' + encodeURIComponent(live.id) + '/whatsapp', {
            method: 'POST',
            keepalive: true,
            credentials: 'omit',
            headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
            body: JSON.stringify({ code, anonymous_id: x.aid(), variant: live.variant, page_url: x.pageUrl(), referral_code: x.ref() || undefined }),
        }).catch(() => undefined);
    } catch {
        /* sin red */
    }
}

/**
 * «Recíbelo por WhatsApp» (W3): abre WhatsApp con el mensaje y el código; cuando la persona escribe, el hub le entrega
 * el cupón (o gira la ruleta) en el chat. Cuenta como envío para la frecuencia.
 */
function claim(f: Frame, live: Live, x: Ctx, show: (...n: Node[]) => void): Node[] {
    const c = live.content.claim;
    const num = c ? String(c.number || '').replace(/\D/g, '') : '';
    if (!c || num.length < 8) return [];
    const code = claimCode();
    // El botón y el mensaje los manda el hub (`PublicWidgetConfig`), con sus valores de fábrica.
    const label = c.label || 'WhatsApp';
    const text = (c.text ? c.text + ' ' : '') + '(ref: ' + code + ')';
    const href = 'https://wa.me/' + num + '?text=' + encodeURIComponent(text);
    const link = (t: string): HTMLAnchorElement => h('a', { class: 'wa', href, target: '_blank', rel: 'noopener' }, t);
    const a = link(label);
    a.addEventListener('click', () => {
        register(x, live, code);
        try {
            (window as unknown as { igr: { push: (...c: unknown[]) => number } }).igr.push(['track', 'cta.clicked', { kind: 'whatsapp', target: href.slice(0, 2048), label: label.slice(0, 300), wa_ref: code }]);
        } catch {
            /* sin tracker */
        }
        sent(f, live, x);
        show(h('div', { class: 'ok', role: 'status', tabindex: '-1' }, h('p', null, 'Abrimos WhatsApp: envía el mensaje que preparamos y te llega tu ' + (live.kind === 'spin_wheel' ? 'premio' : 'cupón') + ' al instante.'), link('Abrir WhatsApp')));
    });
    return [h('p', { class: 'or' }, 'o'), a];
}

/** «No, gracias» (W4): cierra como la X (cuenta el cierre para la frecuencia). Solo en el diálogo. */
function decline(f: Frame, live: Live): Node[] {
    const t = live.content.decline;
    if (!t || !f.box.classList.contains('dl')) return [];
    const b = h('button', { type: 'button', class: 'no' }, t);
    b.addEventListener('click', () => f.close());
    return [b];
}

/** Quita lo que traiga de HTML el mensaje de WooCommerce (sin ejecutar nada: `DOMParser` no carga ni corre). */
function plain(m: unknown): string {
    return typeof m === 'string' ? String(new DOMParser().parseFromString(m, 'text/html').body.textContent).trim().slice(0, 200) : '';
}

/**
 * Aplica el cupón al carrito con la Store API de WooCommerce si ya tiene productos. Si no hay carrito (o la Store API
 * no responde), queda la cookie `igr_cpn` y el plugin lo aplica al agregar el primer producto o al abrir el carrito.
 */
export async function applyNow(code: string): Promise<{ ok: boolean; later?: boolean; message?: string }> {
    const link = document.querySelector('link[rel="https://api.w.org/"]');
    const root = link ? link.getAttribute('href') : '';
    if (!root || !cookie('_igr_ct')) return { ok: true, later: true };
    try {
        const cart = await fetch(root + 'wc/store/v1/cart', { credentials: 'same-origin' });
        const nonce = cart.headers.get('Nonce') || '';
        const r = await fetch(root + 'wc/store/v1/cart/apply-coupon', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Nonce: nonce },
            body: JSON.stringify({ code }),
        });
        if (r.ok) return { ok: true };
        const d = (await r.json().catch(() => ({}))) as { message?: unknown };
        return { ok: false, message: plain(d.message) };
    } catch {
        return { ok: true, later: true };
    }
}

/** «Aplicar a mi carrito» (W4), solo en WooCommerce. */
function apply(code: string): Node | null {
    const cfg = (window as unknown as { igrConfig?: { platform?: string } }).igrConfig;
    if (!cfg || cfg.platform !== 'woocommerce') return null;
    const b = h('button', { type: 'button', class: 's' }, 'Aplicar a mi carrito');
    const out = h('p', { class: 'sm' });
    const secure = location.protocol === 'https:' ? ';secure' : '';
    b.addEventListener('click', () => {
        b.disabled = true;
        document.cookie = 'igr_cpn=' + encodeURIComponent(code) + ';path=/;max-age=604800;samesite=lax' + secure;
        void applyNow(code).then((r) => {
            if (r.ok && !r.later) {
                document.cookie = 'igr_cpn=;path=/;max-age=0' + secure;
                try {
                    document.body.dispatchEvent(new Event('wc-blocks_added_to_cart'));
                    (window as unknown as { jQuery: (e: unknown) => { trigger: (n: string) => void } }).jQuery(document.body).trigger('wc_fragment_refresh');
                } catch {
                    /* sin carrito en la página */
                }
            }
            out.textContent = r.ok ? (r.later ? 'Listo: el descuento se aplica solo en tu carrito.' : '¡Listo! El descuento ya está en tu carrito.') : r.message || 'No pudimos aplicarlo. Escribe el código en tu carrito.';
            b.disabled = r.ok;
        });
    });
    return h('div', { class: 'ap' }, b, out);
}

/** Lo del popup, el teaser y la ruleta para `capture()`. */
export const extras: Extras = {
    first: (f, live, x, show) => [...claim(f, live, x, show), ...decline(f, live)],
    coupon: apply,
};
