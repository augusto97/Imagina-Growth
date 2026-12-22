import type { InboxProduct, InboxProductOption } from './types';

/**
 * El carrito que arma el equipo en «Vender desde el chat» (0.24.2): una línea por producto y, en un producto con
 * opciones (variable), una por opción. Sin la opción, la tienda no puede agregar un producto variable y el enlace
 * llevaba al inicio de la tienda.
 */
export interface SellLine {
    p: InboxProduct;
    option: InboxProductOption | null;
    qty: number;
}

export type SellCart = Record<string, SellLine>;

/** La llave de una línea: el producto y su opción (nunca un número solo, así el carrito conserva el orden). */
export function lineKey(productId: string, optionId?: string | null): string {
    return `${productId}:${optionId ?? ''}`;
}

/** Suma o resta unidades de una línea (de 0 a 99; en 0 sale del carrito). Un producto variable sin opción no entra. */
export function changeLine(cart: SellCart, p: InboxProduct, option: InboxProductOption | null, delta: number): SellCart {
    if (p.variable && option === null) {
        return cart;
    }
    const key = lineKey(p.id, option?.id);
    const qty = Math.min(99, (cart[key]?.qty ?? 0) + delta);
    const rest = Object.fromEntries(Object.entries(cart).filter(([k]) => k !== key));
    return qty <= 0 ? rest : { ...rest, [key]: { p, option, qty } };
}

/** Las unidades de un producto, de todas sus opciones. */
export function productQty(cart: SellCart, productId: string): number {
    return Object.values(cart)
        .filter((l) => l.p.id === productId)
        .reduce((n, l) => n + l.qty, 0);
}

/** Lo que va al hub: `product_id` y, si tiene, `variation_id`. */
export function cartPayload(cart: SellCart): { product_id: string; variation_id?: string; qty: number }[] {
    return Object.values(cart).map((l) => (l.option ? { product_id: l.p.id, variation_id: l.option.id, qty: l.qty } : { product_id: l.p.id, qty: l.qty }));
}

/** Los productos del carrito, sin cantidades, para preguntar si se pueden cobrar con un enlace directo (0.75.0). */
export function directItems(cart: SellCart): string {
    return cartPayload(cart)
        .map((l) => (l.variation_id ? `${l.product_id}:${l.variation_id}` : l.product_id))
        .sort()
        .join(',');
}
