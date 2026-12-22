import { describe, expect, it } from 'vitest';
import { cartPayload, changeLine, directItems, lineKey, productQty, type SellCart } from './sellCart';
import type { InboxProduct, InboxProductOption } from './types';

const simple: InboxProduct = { id: '41', name: 'Brocha', sku: null, price: '20000', currency: 'COP', in_stock: true, image: null, url: null };
const elementor: InboxProduct = { ...simple, id: '88', name: 'Elementor Pro', price: '21500', variable: true };
const one: InboxProductOption = { id: '90', label: 'Licencia: 1 sitio', price: '21500', in_stock: true };
const three: InboxProductOption = { id: '91', label: 'Licencia: 3 sitios', price: '45000', in_stock: true };

describe('el carrito de «Vender desde el chat»', () => {
    it('un producto con opciones solo entra con su opción y va con variation_id', () => {
        let cart: SellCart = {};
        cart = changeLine(cart, elementor, null, 1);
        expect(cart).toEqual({});
        cart = changeLine(cart, elementor, one, 1);
        cart = changeLine(cart, elementor, three, 2);
        cart = changeLine(cart, simple, null, 1);
        expect(productQty(cart, '88')).toBe(3);
        expect(cartPayload(cart)).toEqual([
            { product_id: '88', variation_id: '90', qty: 1 },
            { product_id: '88', variation_id: '91', qty: 2 },
            { product_id: '41', qty: 1 },
        ]);
    });

    it('quitar hasta cero saca la línea y el tope es 99', () => {
        let cart = changeLine({}, simple, null, 120);
        expect(cart[lineKey('41')]?.qty).toBe(99);
        cart = changeLine(cart, simple, null, -99);
        expect(cart).toEqual({});
        expect(lineKey('88', '90')).toBe('88:90');
    });

    it('pregunta por el cobro directo con el producto y su opción, sin importar cantidades ni orden (0.75.0)', () => {
        const a = changeLine(changeLine({}, elementor, one, 3), simple, null, 1);
        const b = changeLine(changeLine({}, simple, null, 5), elementor, one, 1);
        expect(directItems(a)).toBe('41,88:90');
        expect(directItems(b)).toBe(directItems(a));
        expect(directItems({})).toBe('');
    });
});
