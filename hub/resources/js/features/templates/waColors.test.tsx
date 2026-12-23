import { readdirSync, readFileSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { cleanup, render } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import '@/lib/i18n';
import { SmsBubble, WaBubble } from './editor/MessageMock';
import * as colors from './waColors';

afterEach(cleanup);

const root = resolve(__dirname, '..');
/** Las carpetas que dibujan un chat de WhatsApp con sus colores. */
const FOLDERS = ['templates', 'gallery', 'campaigns', 'flows', 'channels', 'referrals', 'reviews'];

/**
 * En modo oscuro, una vista previa de WhatsApp usa los colores del modo oscuro de WhatsApp (0.84.0): un bloque beige con
 * burbujas blancas en una pantalla negra encandila, y así lo ve quien tiene el celular oscuro.
 */
describe('las vistas previas de WhatsApp en modo oscuro', () => {
    it('el fondo del chat sale de un solo archivo', () => {
        const found = FOLDERS.flatMap((folder) =>
            readdirSync(join(root, folder), { recursive: true, encoding: 'utf8' })
                .filter((f) => /\.tsx?$/.test(f) && !/waColors/.test(f))
                .filter((f) => /#(efeae2|e5ddd5)/i.test(readFileSync(join(root, folder, f), 'utf8')))
                .map((f) => `${folder}/${f}`),
        );
        expect(found).toEqual([]);
    });

    it.each(Object.entries(colors))('%s cambia cada color con el modo oscuro', (_name, classes) => {
        const list = classes.split(/\s+/);
        const light = list.filter((c) => !c.startsWith('igr:dark:') && /^igr:(bg|text|border|from)-/.test(c) && !/length:/.test(c));
        expect(light.length).toBeGreaterThan(0);
        for (const c of light) {
            const kind = /gradient/.test(c) ? 'bg-\\[radial' : (/^igr:(bg|text|border|from)-/.exec(c)?.[1] ?? '');
            expect(list.some((d) => new RegExp(`^igr:dark:${kind}`).test(d))).toBe(true);
        }
    });

    it('la burbuja y el mensaje de texto ya no son blancos', () => {
        const { container } = render(
            <>
                <WaBubble body="Hola, tu pedido salió." footer="Responde SALIR" buttons={[{ text: 'Ver', url: true }]} />
                <SmsBubble text="Hola" />
            </>,
        );
        const white = [...container.querySelectorAll('[class*="bg-white"], [class*="bg-slate-200"]')];
        expect(white.length).toBeGreaterThan(1);
        for (const el of white) expect(el.className).toMatch(/igr:dark:bg-/);
    });
});
