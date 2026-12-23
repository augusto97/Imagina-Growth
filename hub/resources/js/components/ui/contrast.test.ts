import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import { ICON_TONE_CLASSES, ICON_TONES } from './icon-tile';

/*
 * El contraste que no miden los tokens (`lib/designTokens.test.ts`): los tonos de las fichas, que salen de la paleta de Tailwind y también
 * llevan letras, y el texto secundario, que ya está en su mínimo: con transparencia deja de leerse (0.84.0).
 */

type Rgb = [number, number, number];

const palette = readFileSync(resolve(process.cwd(), 'node_modules/tailwindcss/theme.css'), 'utf8');
const app = readFileSync(resolve(process.cwd(), 'resources/css/app.css'), 'utf8');

/** oklch → sRGB lineal. */
function rgb(l: number, c: number, h: number): Rgb {
    const a = c * Math.cos((h * Math.PI) / 180);
    const b = c * Math.sin((h * Math.PI) / 180);
    const l3 = (l + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const m3 = (l - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const s3 = (l - 0.0894841775 * a - 1.291485548 * b) ** 3;
    const clamp = (v: number) => Math.min(1, Math.max(0, v));
    return [
        clamp(4.0767416621 * l3 - 3.3077115913 * m3 + 0.2309699292 * s3),
        clamp(-1.2684380046 * l3 + 2.6097574011 * m3 - 0.3413193965 * s3),
        clamp(-0.0041960863 * l3 - 0.7034186147 * m3 + 1.707614701 * s3),
    ];
}

/** Un color de la paleta de Tailwind, por su nombre («rose-700»). */
function named(name: string): Rgb {
    const m = new RegExp(`--color-${name}: oklch\\(([\\d.]+)% ([\\d.]+) ([\\d.]+)\\)`).exec(palette);
    if (!m) throw new Error(`falta ${name} en la paleta de Tailwind`);
    return rgb(Number(m[1]) / 100, Number(m[2]), Number(m[3]));
}

function darkCard(): Rgb {
    const m = /--card: oklch\(([\d.]+) ([\d.]+) ([\d.]+)\)/.exec(app.slice(app.indexOf('\n.dark')));
    if (!m) throw new Error('falta --card del modo oscuro en app.css');
    return rgb(Number(m[1]), Number(m[2]), Number(m[3]));
}

const encode = (v: number) => (v <= 0.0031308 ? 12.92 * v : 1.055 * v ** (1 / 2.4) - 0.055);
const decode = (v: number) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4);
const over = (top: Rgb, alpha: number, under: Rgb): Rgb => top.map((v, i) => decode(encode(v) * alpha + encode(under[i] ?? 0) * (1 - alpha))) as Rgb;
const light = ([r, g, b]: Rgb) => 0.2126 * r + 0.7152 * g + 0.0722 * b;
const ratio = (x: Rgb, y: Rgb) => (Math.max(light(x), light(y)) + 0.05) / (Math.min(light(x), light(y)) + 0.05);

function pick(classes: string, pattern: RegExp): string {
    const m = pattern.exec(classes);
    if (!m?.[1]) throw new Error(`la ficha no lleva ${pattern.source}`);
    return m[1];
}

describe('contraste de las fichas de color', () => {
    // `slate` y `brand` usan los tokens de la app, que mide `lib/designTokens.test.ts`.
    it.each(ICON_TONES.filter((tone) => tone !== 'slate' && tone !== 'brand'))('las letras se leen sobre la ficha %s, en claro y en oscuro (4,5:1)', (tone) => {
        const classes = ICON_TONE_CLASSES[tone];
        const ink = named(pick(classes, / igr:text-([a-z]+-\d+)/));
        for (const end of ['from', 'to']) expect(ratio(ink, named(pick(classes, new RegExp(` igr:${end}-([a-z]+-\\d+)`))))).toBeGreaterThanOrEqual(4.5);

        const night = named(pick(classes, /igr:dark:text-([a-z]+-\d+)/));
        for (const end of ['from', 'to']) {
            const [name = '', alpha = '100'] = pick(classes, new RegExp(`igr:dark:${end}-([a-z]+-\\d+/\\d+)`)).split('/');
            expect(ratio(night, over(named(name), Number(alpha) / 100, darkCard()))).toBeGreaterThanOrEqual(4.5);
        }
    });
});

describe('el texto secundario va entero', () => {
    const FILES = import.meta.glob<string>(['../../features/**/*.tsx', '../**/*.tsx', '!../../**/*.test.tsx'], { query: '?raw', import: 'default', eager: true });
    /** Íconos que dicen lo suyo con un texto para el lector, y el componente que solo pinta la raya de «no hay». */
    const NOT_TEXT = ['features/contacts/list/ConsentIcons.tsx', 'features/contacts/list/ContactRows.tsx', 'features/integrations/base/SyncEditor.tsx'];

    /** La etiqueta donde está la clase, de su «<» a su «>» (las flechas «=>» no la cierran), y lo que sigue. */
    function tagAround(source: string, at: number): { tag: string; after: string } {
        const from = Math.max(source.slice(0, at).search(/<[A-Za-z][^<]*$/), 0);
        const end = at + (/[^=]>/.exec(source.slice(at))?.index ?? 0) + 2;
        return { tag: source.slice(from, end), after: source.slice(end, end + 40) };
    }
    /** Un adorno, o una celda sin dato: su raya va tenue para que resalte lo que sí hay, y sin verla la celda dice lo mismo. */
    const decorative = ({ tag, after }: { tag: string; after: string }) => tag.includes('aria-hidden') || /^\s*—\s*<\//.test(after);

    it('con transparencia solo hay adornos: quien lee mal no ve un 50 % de un gris que ya está en su mínimo', () => {
        const faded: string[] = [];
        for (const [file, source] of Object.entries(FILES)) {
            const name = file.replace('../../', '').replace('../', 'components/');
            if (NOT_TEXT.includes(name)) continue;
            for (const m of source.matchAll(/igr:text-muted-foreground\/\d+/g)) {
                if (!decorative(tagAround(source, m.index))) faded.push(`${name}:${source.slice(0, m.index).split('\n').length}`);
            }
        }
        expect(faded).toEqual([]);
    });
});
