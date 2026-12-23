import { expect, it } from 'vitest';

/*
 * En el producto se llaman «recomendaciones» (menú, Inicio, informes); «hallazgo» es el nombre técnico (0.84.0). La misma
 * cosa con dos nombres hacía buscar en el menú algo que no existe.
 */

const files = import.meta.glob<Record<string, unknown>>(['../../locales/*.json', '../../locales/*/*.json'], { eager: true, import: 'default' });

function* texts(node: unknown, path: string): Generator<[string, string]> {
    if (typeof node === 'string') {
        yield [path, node];
        return;
    }
    if (node !== null && typeof node === 'object') {
        for (const [key, value] of Object.entries(node)) yield* texts(value, `${path}.${key}`);
    }
}

it('ningún texto del panel dice «hallazgo»', () => {
    // Las palabras del buscador (Ctrl K) no se ven: quien escribe «hallazgos» sigue llegando.
    const bad = Object.entries(files).flatMap(([file, json]) =>
        [...texts(json, file.replace('../../locales/', ''))].filter(([path, text]) => /hallazgo/i.test(text) && !path.includes('.nav.keywords.')).map(([path, text]) => `${path}: ${text}`),
    );
    expect(bad).toEqual([]);
});
