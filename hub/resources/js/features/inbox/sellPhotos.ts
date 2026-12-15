/*
 * Productos con foto desde el chat (0.27.0, revisión de módulos C3), sin React: elegir hasta 3 y qué se manda. El hub
 * decide si salen como foto (el canal manda imágenes) o como texto; aquí solo se arma el envío. Pruebas en
 * `sellPhotos.test.ts`.
 */
import type { ConversationAccount, SendBody } from './types';

/** Lo mismo que `ProductPhotos::MAX` en el hub. */
export const MAX_PHOTOS = 3;

/** Lo mismo que `ProductPhotos::CAROUSEL_MAX` (0.52.0): en WhatsApp oficial van hasta 10 en un carrusel. */
export const CAROUSEL_MAX = 10;

/** Cuántos se pueden mandar juntos en este chat: 10 con carrusel (WhatsApp oficial), si no 3. */
export function pickMax(account: Pick<ConversationAccount, 'carousel'> | null | undefined): number {
    return account?.carousel ? CAROUSEL_MAX : MAX_PHOTOS;
}

/** Elegir o quitar un producto; con el tope elegido (3, o 10 con carrusel) no se agrega otro. */
export function togglePick(picked: string[], id: string, max = MAX_PHOTOS): string[] {
    if (picked.includes(id)) return picked.filter((x) => x !== id);
    return picked.length >= max ? picked : [...picked, id];
}

/** Si el canal del chat manda fotos (WhatsApp oficial e Imagina Whats). */
export function sendsPhotos(account: Pick<ConversationAccount, 'media_types'> | null | undefined): boolean {
    return (account?.media_types ?? []).includes('image');
}

/**
 * El envío de los productos elegidos: con fotos, `products` (cada uno con su foto); sin fotos, uno solo sale como la
 * ficha de siempre (`product`) y varios en un texto (`products`).
 */
export function productsBody(ids: string[], photos: boolean, max = MAX_PHOTOS): Omit<SendBody, 'client_id'> | null {
    const list = [...new Set(ids)].slice(0, max);
    if (list.length === 0) return null;
    if (!photos && list.length === 1) return { type: 'product', product_id: list[0] };
    return { type: 'products', product_ids: list };
}
