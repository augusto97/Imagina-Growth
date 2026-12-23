/*
 * Un cupón en el carrito de WooCommerce sin recargar la página: lo usan el popup, el teaser y la ruleta (0.30.0, W4) y «Tus
 * cupones» de «Mis recompensas» (0.84.0). En otra plataforma no hay botón: el código se copia.
 */
import { h } from './dom';

function cookie(n: string): string {
    const m = document.cookie.match(new RegExp('(?:^|; )' + n + '=([^;]*)'));
    return m ? decodeURIComponent(m[1] as string) : '';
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

/** El botón que deja el cupón en el carrito («Aplicar a mi carrito» y, en «Tus cupones», «Usar ahora»), solo en WooCommerce. */
export function applyButton(code: string, label: string): HTMLElement | null {
    const cfg = (window as unknown as { igrConfig?: { platform?: string } }).igrConfig;
    if (!cfg || cfg.platform !== 'woocommerce') return null;
    const b = h('button', { type: 'button', class: 's' }, label);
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
