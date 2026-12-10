import { describe, expect, it } from 'vitest';
import { MAX_PHOTOS, productsBody, sendsPhotos, togglePick } from './sellPhotos';

describe('productos con foto desde el chat (0.27.0)', () => {
    it('se eligen hasta 3 en el orden en que se tocan y se pueden quitar', () => {
        let picked: string[] = [];
        for (const id of ['41', '88', '12', '7']) picked = togglePick(picked, id);
        expect(MAX_PHOTOS).toBe(3);
        expect(picked).toEqual(['41', '88', '12']);
        picked = togglePick(picked, '88');
        expect(picked).toEqual(['41', '12']);
        expect(togglePick(picked, '7')).toEqual(['41', '12', '7']);
    });

    it('solo los canales que mandan imágenes salen con foto', () => {
        expect(sendsPhotos({ media_types: ['image', 'video', 'document'] })).toBe(true);
        expect(sendsPhotos({ media_types: [] })).toBe(false);
        expect(sendsPhotos({ media_types: ['document'] })).toBe(false);
        expect(sendsPhotos(null)).toBe(false);
        expect(sendsPhotos(undefined)).toBe(false);
    });

    it('con fotos va `products`; sin fotos, uno solo es la ficha de siempre y varios un texto', () => {
        expect(productsBody(['41'], true)).toEqual({ type: 'products', product_ids: ['41'] });
        expect(productsBody(['41', '88'], true)).toEqual({ type: 'products', product_ids: ['41', '88'] });
        expect(productsBody(['41'], false)).toEqual({ type: 'product', product_id: '41' });
        expect(productsBody(['41', '88'], false)).toEqual({ type: 'products', product_ids: ['41', '88'] });
        // Sin repetidos y nunca más de 3.
        expect(productsBody(['41', '41', '88', '12', '7'], true)).toEqual({ type: 'products', product_ids: ['41', '88', '12'] });
        expect(productsBody([], true)).toBeNull();
    });
});
