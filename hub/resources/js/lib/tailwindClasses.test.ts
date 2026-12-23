// @vitest-environment node
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { __unstable__loadDesignSystem as loadDesignSystem } from 'tailwindcss';
import { beforeAll, describe, expect, it } from 'vitest';

/*
 * Una clase mal escrita no avisa: simplemente no pinta nada (0.84.0). Así un formulario quedaba en una columna (`sm:igr:grid-cols-2`, con el
 * prefijo después de la variante), un error salía sin color (`igr:text-danger`, que no existe) y un botón no se escondía. Aquí se le pregunta
 * a Tailwind, con el mismo `app.css` de la app, si cada clase `igr:` que hay en el código genera estilos.
 */

const ROOT = resolve(import.meta.dirname, '../../..');
const FILES = import.meta.glob<string>(['../**/*.{ts,tsx}', '!../**/*.test.{ts,tsx}'], { query: '?raw', import: 'default', eager: true });

/** Empiezan igual y no son clases: avisos entre partes de la app, lo que se guarda en el navegador y comandos. */
const NOT_CLASSES = new Set([
    'igr:admin:create',
    'igr:agenda:color',
    'igr:agenda:view',
    'igr:calls:mic',
    'igr:deploy-reload',
    'igr:doctor',
    'igr:head-changed',
    'igr:holidays',
    'igr:impersonation-ended',
    'igr:memo-owner',
    'igr:open',
    'igr:push-changed',
    'igr:seed-demo',
]);

/** Marcan a quién miran `group-…` y `peer-…`: no pintan nada por sí mismas. */
const MARKER = /^igr:(group|peer)(\/[\w-]+)?$/;

/** Las clases escritas en un archivo, sin comentarios (los comentarios nombran clases a medias). */
function classesIn(source: string): string[] {
    const code = source.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/.*$/gm, '$1');
    const strings = code.match(/'(?:[^'\\\n]|\\.)*'|"(?:[^"\\\n]|\\.)*"|`(?:[^`\\]|\\.)*`/g) ?? [];
    return strings.flatMap((s) => s.slice(1, -1).split(/\$\{[^}]*\}|\s+/)).filter((c) => /(^|:)igr:/.test(c) && !/[:-]$/.test(c));
}

const where = new Map<string, string>();
for (const [file, source] of Object.entries(FILES)) for (const name of classesIn(source)) if (!NOT_CLASSES.has(name) && !MARKER.test(name)) where.set(name, file.replace('../', ''));

describe('clases de Tailwind', () => {
    let broken: string[] = [];

    beforeAll(async () => {
        const require = createRequire(import.meta.url);
        const design = await loadDesignSystem(readFileSync(resolve(ROOT, 'resources/css/app.css'), 'utf8'), {
            base: resolve(ROOT, 'resources/css'),
            loadStylesheet: (id, base) => {
                const path = id === 'tailwindcss' ? require.resolve('tailwindcss/index.css') : id.startsWith('.') ? resolve(base, id) : require.resolve(id);
                return Promise.resolve({ path, base: dirname(path), content: readFileSync(path, 'utf8') });
            },
        });
        const names = [...where.keys()];
        const css = design.candidatesToCss(names);
        broken = names.filter((_, i) => css[i] === null).map((name) => `${name} (${where.get(name) ?? ''})`);
    }, 60_000);

    it('hay clases que revisar', () => {
        expect(where.size).toBeGreaterThan(2_000);
    });

    it('toda clase escrita genera estilos: ni nombres que no existen ni el prefijo después de la variante', () => {
        expect(broken.join('\n')).toBe('');
    });
});
