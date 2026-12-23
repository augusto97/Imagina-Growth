import { describe, expect, it } from 'vitest';

/*
 * Cada campo dice cómo se llama (0.84.0). En la marca de la agencia, un lector de pantalla solo oía «editar texto» en todos los campos: la
 * etiqueta estaba al lado, pero sin unir. Aquí se lee el código de cada pantalla, también lo que solo aparece en un diálogo o en otro paso.
 */

const FILES = import.meta.glob<string>(['../../**/*.tsx', '!../../**/*.test.tsx'], { query: '?raw', import: 'default', eager: true });

/** Su `Field` o su `Box` es una `<label>` que envuelve el campo. */
const WRAPPED_BY_ITS_OWN = ['features/leads/LeadList.tsx', 'features/quotes/PricesEditor.tsx'];
/** Un campo de muestra dentro de la vista previa de la marca: no se puede escribir ni recibe el foco. */
const SAMPLE = ['features/platform/BrandPreview.tsx'];

const CONTROL = /<(Input|Select|Textarea|MoneyInput|Checkbox|input|select|textarea)\b/g;
const LABEL = /<(Label|label)\b/g;

const screens = Object.entries(FILES).map(([file, source]) => ({
    file: file.replace('../../', '').replace(/^\.\.\//, 'components/').replace(/^\.\//, 'components/ui/'),
    // Los comentarios nombran etiquetas a medias; se cambian por espacios para no mover los renglones.
    code: source.replace(/\/\*[\s\S]*?\*\/|(?<=^\s*)\/\/.*$/gm, (c) => c.replace(/[^\n]/g, ' ')),
}));

/** La etiqueta completa que empieza en `at`, de su «<» a su «>»: lo que va entre llaves o comillas no la cierra. */
function tagAt(code: string, at: number): string {
    let depth = 0;
    let quote = '';
    for (let i = at; i < code.length; i++) {
        const c = code[i] ?? '';
        if (quote !== '') {
            if (c === quote) quote = '';
        } else if (depth === 0 && (c === '"' || c === "'")) quote = c;
        else if (c === '{') depth++;
        else if (c === '}') depth--;
        else if (c === '>' && depth === 0) return code.slice(at, i + 1);
    }
    return code.slice(at);
}

const lineOf = (code: string, at: number) => code.slice(0, at).split('\n').length;
const count = (text: string, pattern: RegExp) => [...text.matchAll(pattern)].length;

describe('cada campo tiene nombre', () => {
    it('ningún control se queda sin etiqueta: `Field`, `htmlFor` con su `id`, una <label> que lo envuelve o `aria-label`', () => {
        const nameless = screens
            .filter(({ file }) => ![...WRAPPED_BY_ITS_OWN, ...SAMPLE].includes(file))
            .flatMap(({ file, code }) =>
                [...code.matchAll(CONTROL)]
                    .filter((m) => {
                        const tag = tagAt(code, m.index);
                        if (/type="(hidden|file)"/.test(tag)) return false;
                        if (/\saria-label(ledby)?[=\s>]|\slabel=|\sid=|\{\.\.\./.test(tag)) return false;
                        const before = code.slice(0, m.index);
                        return count(before, LABEL) <= count(before, /<\/(Label|label)>/g);
                    })
                    .map((m) => `${file}:${lineOf(code, m.index)}`),
            );
        expect(nameless).toEqual([]);
    });

    it('ninguna `Label` se queda sin campo: lleva `htmlFor` o lo envuelve (el nombre de un grupo es un <p> o una <legend>)', () => {
        const loose = screens
            .filter(({ file }) => file !== 'components/ui/label.tsx')
            .flatMap(({ file, code }) =>
                [...code.matchAll(/<Label\b/g)]
                    .filter((m) => {
                        const tag = tagAt(code, m.index);
                        const inside = code.slice(m.index + tag.length, code.indexOf('</Label>', m.index));
                        return !tag.includes('htmlFor') && !tag.includes('{...') && inside.search(CONTROL) < 0;
                    })
                    .map((m) => `${file}:${lineOf(code, m.index)}`),
            );
        expect(loose).toEqual([]);
    });
});
