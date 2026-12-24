import { afterEach, describe, expect, it, vi } from 'vitest';
import { liftToClear } from './keepClear';

/* jsdom no mide: cada pieza dice dónde está y `elementsFromPoint` la busca (0.84.0, U8). */

const places = new Map<Element, DOMRect>();

function put(parent: Element, tag: string, [left, top, width, height]: [number, number, number, number], style = ''): HTMLElement {
    const node = document.createElement(tag);
    node.setAttribute('style', style);
    parent.append(node);
    const rect = new DOMRect(left, top, width, height);
    places.set(node, rect);
    node.getBoundingClientRect = () => rect;
    return node;
}

const depth = (node: Element): number => (node.parentElement === null ? 0 : 1 + depth(node.parentElement));

function screen(): { page: HTMLElement; box: HTMLElement } {
    const page = put(document.body, 'main', [0, 0, 1440, 900]);
    // El aviso, abajo a la derecha: de 830 a 880.
    const box = put(document.body, 'div', [1060, 830, 360, 50]);
    document.elementsFromPoint = (x, y) =>
        [...places.entries()]
            .filter(([node, r]) => node.isConnected && x >= r.left && x <= r.right && y >= r.top && y <= r.bottom)
            .map(([node]) => node)
            .sort((a, b) => depth(b) - depth(a));
    vi.stubGlobal('innerHeight', 900);
    return { page, box };
}

afterEach(() => {
    places.clear();
    document.body.replaceChildren();
    delete (document as Partial<Document>).elementsFromPoint;
    vi.unstubAllGlobals();
});

describe('que un aviso no tape lo que se toca', () => {
    it('sin nada debajo se queda en su esquina', () => {
        const { page, box } = screen();
        put(page, 'p', [1000, 820, 400, 70]);
        expect(liftToClear(box)).toBe(0);
    });

    it('sube encima de la barra de «Guardar» que se queda abajo', () => {
        const { page, box } = screen();
        const bar = put(page, 'div', [240, 820, 1190, 70], 'position: sticky');
        put(bar, 'button', [1300, 836, 110, 36]);
        // Queda 8 px arriba de la barra: 820 - 8 = 812, y estaba en 880.
        expect(liftToClear(box)).toBe(68);
    });

    it('sube encima del pie de un cajón, que es fijo de arriba abajo', () => {
        const { box } = screen();
        const sheet = put(document.body, 'div', [416, 0, 1024, 900], 'position: fixed');
        const foot = put(sheet, 'div', [416, 836, 1024, 64]);
        foot.setAttribute('data-igr-footer', '');
        put(foot, 'button', [1294, 850, 126, 36]);
        expect(liftToClear(box)).toBe(880 - 836 + 8);
    });

    it('sube encima de «Enviar» y del cuadro de texto de un chat', () => {
        const { page, box } = screen();
        put(page, 'textarea', [400, 790, 1000, 44]);
        put(page, 'button', [1320, 840, 80, 32]);
        expect(liftToClear(box)).toBe(98);
    });

    it('una ventana alta tampoco tapa la barra del celular, aunque la cubra por poco', () => {
        const { page } = screen();
        // La barra de abajo, de 788 a 844, y una ventana de 440 px que le pisa los 40 de arriba.
        const nav = put(page, 'nav', [0, 788, 390, 56]);
        put(nav, 'button', [8, 792, 366, 48]);
        const tall = put(document.body, 'section', [16, 388, 358, 440]);
        expect(liftToClear(tall)).toBe(828 - 792 + 8);
    });

    it('lo que se puede desplazar no lo mueve', () => {
        const { page, box } = screen();
        const list = put(page, 'div', [240, 100, 1190, 790], 'overflow-y: auto');
        Object.defineProperties(list, { scrollHeight: { value: 3000 }, clientHeight: { value: 790 } });
        put(list, 'button', [1300, 836, 110, 36]);
        expect(liftToClear(box)).toBe(0);
    });

    it('si no hay dónde ponerlo sin tapar nada, se queda abajo', () => {
        const { page, box } = screen();
        for (let y = 0; y < 900; y += 40) put(page, 'button', [1060, y, 360, 38]);
        expect(liftToClear(box)).toBe(0);
    });
});
