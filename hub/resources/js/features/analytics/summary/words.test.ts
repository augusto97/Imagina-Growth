import { describe, expect, it } from 'vitest';

/*
 * Una palabra por concepto (0.84.0, auditoría 84 M3): «Generado» es el total que trajo la plataforma, «por tus chats» es
 * quién lo logró y el canal es por dónde llegó. Antes la misma pantalla decía «Dinero generado», «Ventas desde
 * conversaciones», «Desde tus chats» y «Chats con el agente de IA», y no se veía cuál incluía a cuál.
 */

const files = import.meta.glob<Record<string, unknown>>(['../../../locales/*.json', '../../../locales/*/*.json'], { eager: true, import: 'default' });

function* texts(node: unknown, path: string): Generator<[string, string]> {
    if (typeof node === 'string') {
        yield [path, node];
        return;
    }
    if (node !== null && typeof node === 'object') {
        for (const [key, value] of Object.entries(node)) yield* texts(value, `${path}.${key}`);
    }
}

describe('las palabras del dinero generado', () => {
    it('ningún texto del panel vuelve a mezclar los nombres', () => {
        expect(Object.keys(files).length).toBeGreaterThan(30);
        const bad: string[] = [];
        for (const [file, json] of Object.entries(files)) {
            for (const [path, text] of texts(json, file.replace('../../../locales/', ''))) {
                if (/(ventas?|vendido|cierres?|vendiste) desde (conversaciones|(tus|los) chats)|^desde (tus|los) chats|dinero generado|tu dinero del mes/i.test(text)) {
                    bad.push(`${path}: ${text}`);
                }
            }
        }
        expect(bad).toEqual([]);
    });
});
