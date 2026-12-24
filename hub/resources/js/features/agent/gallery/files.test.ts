import { readdirSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/action-gallery.json';
import { GROUPS } from './groups';
import { GALLERY_ICONS } from './icons';

/** Las acciones listas (`resources/actions/*.json`): agregar una es agregar un archivo, y aquí se comprueba que el panel sabe mostrarla. */
interface Entry {
    group: string;
    icon: string;
    inputs: { key: string; type: string; pattern?: string; sample?: string }[];
}

const FOLDER = resolve(__dirname, '../../../../actions');
const files = readdirSync(FOLDER).filter((f) => f.endsWith('.json'));
const entries = files.map((f) => [f, JSON.parse(readFileSync(resolve(FOLDER, f), 'utf8')) as Entry] as const);

describe('los archivos de la lista de acciones', () => {
    it('hay archivos que mirar', () => {
        expect(files.length).toBeGreaterThanOrEqual(12);
    });

    it.each(entries)('%s: el panel conoce su grupo y su ícono', (_file, entry) => {
        expect(GROUPS as readonly string[]).toContain(entry.group);
        expect(Object.keys(GALLERY_ICONS)).toContain(entry.icon);
    });

    it.each(entries)('%s: lo que se revisa al pegar también se puede revisar en el navegador', (_file, entry) => {
        for (const input of entry.inputs) {
            expect(['address', 'secret', 'text', 'choice']).toContain(input.type);
            if (input.pattern !== undefined) expect(new RegExp(input.pattern).test(input.sample ?? 'X-Api-Key')).toBe(true);
        }
    });

    it('cada grupo tiene su nombre', () => {
        const groups = texts.actionGallery.groups as Record<string, string>;
        for (const g of [...GROUPS, 'all', 'more']) expect(groups[g], g).toBeTruthy();
    });
});
