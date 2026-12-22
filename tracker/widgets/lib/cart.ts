/*
 * El carrito de WooCommerce desde las tarjetas (0.34.0, W8): «Agregar al carrito» y «Llévalos juntos». Usa la Store API
 * con su `Nonce` (la misma que «Aplicar a mi carrito»); si no responde, la tarjeta lleva a `?add-to-cart=` del
 * producto, que WooCommerce atiende en cualquier página. Solo productos simples con stock (`quick_add` del hub).
 */
import { h, safeUrl } from './dom';
import type { Product } from './types';

type W = { igrConfig?: { platform?: string }; igrPage?: { type?: string }; jQuery?: (e: unknown) => { trigger: (n: string) => void } };
const WI = window as unknown as W;

/** ¿Es una tienda WooCommerce? */
export const woo = (): boolean => WI.igrConfig?.platform === 'woocommerce';

/**
 * Agrega una unidad de cada producto. En el carrito, recarga la página para que se vea; en otra, avisa al minicarrito.
 * `left` recibe el carrito de ahora y dice cuáles faltan por agregar (los reintentos de «Llévalos juntos», 0.81.0).
 */
export async function addToCart(ids: string[], left?: (cart: Response) => Promise<string[]>): Promise<boolean> {
    const link = document.querySelector('link[rel="https://api.w.org/"]');
    const root = link ? link.getAttribute('href') : '';
    if (!root) return false;
    try {
        const cart = await fetch(root + 'wc/store/v1/cart', { credentials: 'same-origin' });
        const nonce = cart.headers.get('Nonce') || '';
        for (const id of left ? await left(cart) : ids) {
            const r = await fetch(root + 'wc/store/v1/cart/add-item', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Nonce: nonce },
                body: JSON.stringify({ id: Number(id), quantity: 1 }),
            });
            if (!r.ok) return false;
        }
    } catch {
        return false;
    }
    if (WI.igrPage?.type === 'cart') location.reload();
    try {
        document.body.dispatchEvent(new Event('wc-blocks_added_to_cart'));
        WI.jQuery?.(document.body).trigger('wc_fragment_refresh');
    } catch {
        /* sin minicarrito */
    }
    return true;
}

/**
 * «Agregar al carrito» para una tarjeta (null si el producto tiene opciones o la tienda no es WooCommerce); `label`, el
 * texto del botón (los sugeridos al agregar al carrito, 0.55.0, traen el suyo).
 */
export function addButton(p: Product, before: () => void, label = 'Agregar al carrito'): HTMLElement | null {
    if (!p.quick_add || !woo()) return null;
    const b = h('button', { type: 'button', class: 'ad' }, label);
    b.addEventListener('click', () => {
        before();
        b.disabled = true;
        void addToCart([p.id]).then((ok) => {
            if (ok) b.textContent = '¡Agregado!';
            // Solo a una página `http(s)` (la URL viene del hub; 0.67.0, G6).
            else if (safeUrl(p.url)) location.href = p.url + (p.url.indexOf('?') >= 0 ? '&' : '?') + 'add-to-cart=' + encodeURIComponent(p.id);
        });
    });
    return b;
}

export const CART_CSS =
    '.pc{display:flex;flex-direction:column}.pc .ad{margin-top:auto;width:100%;padding:7px 10px;font-size:14px}.pc .pp{margin-bottom:8px}' +
    '.bd{border:1px solid #e5e7eb;border-radius:10px;padding:12px 14px;margin:0 0 16px}.bi{display:flex;align-items:center;gap:10px;padding:6px 0}' +
    '.bi img,.bi .pi{width:44px;height:44px;flex:none;object-fit:cover;border-radius:6px}.bi .bm{flex:1}.bi b{white-space:nowrap}.bt{margin:8px 0}';
