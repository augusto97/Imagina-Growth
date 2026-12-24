import { describe, expect, it } from 'vitest';
import { libraryQuery, matchLibraryFiles, withLibraryLink, withoutLibraryQuery } from './libraryFiles';
import type { LibraryFile } from './types';

const file = (label: string, when: string | null = null): LibraryFile => ({ id: `kns_${label}`, label, name: `${label}.pdf`, kind: 'document', size: 1000, when });
const files = [file('Carta de postres'), file('Lista de precios 2027', 'cuando pidan cuánto vale algo'), file('Clínica: preparación para tu cita')];
const names = (query: string) => matchLibraryFiles(files, query).map((f) => f.label);

describe('«@» en el editor', () => {
    it('abre al comienzo o después de un espacio, con lo que se va escribiendo', () => {
        expect(libraryQuery('@')).toEqual({ at: 0, query: '' });
        expect(libraryQuery('Aquí va @lista')).toEqual({ at: 8, query: 'lista' });
        expect(libraryQuery('Hola\n@lista de pre')).toEqual({ at: 5, query: 'lista de pre' });
    });

    it('un correo, un «@» suelto o un párrafo no la abren', () => {
        for (const text of ['', 'hola', 'ana@tienda.com', 'Escríbeme a ana@tienda.com', 'Nos vemos @ las 5', '@lista\n', '@lista de precios\nGracias', `@${'a'.repeat(61)}`]) {
            expect(libraryQuery(text), text).toBeNull();
        }
    });

    it('filtra por el comienzo de las palabras, sin importar tildes ni mayúsculas', () => {
        expect(names('')).toEqual(files.map((f) => f.label));
        expect(names('LIS')).toEqual(['Lista de precios 2027']);
        expect(names('lista de pre')).toEqual(['Lista de precios 2027']);
        expect(names('clinica')).toEqual(['Clínica: preparación para tu cita']);
        expect(names('recios')).toEqual([]);
    });

    it('también encuentra por «Cuándo», desde tres letras y después de los que coinciden por el nombre', () => {
        expect(names('vale')).toEqual(['Lista de precios 2027']);
        expect(names('va')).toEqual([]);
    });

    it('un «@usuario» dentro de una frase se queda sin coincidencias al seguir escribiendo', () => {
        expect(names('juan')).toEqual([]);
        expect(names('clinica en instagram')).toEqual([]);
        expect(names('.')).toEqual([]);
    });

    it('al elegir se quita solo lo que se buscaba, y el enlace se suma sin pegarse', () => {
        expect(withoutLibraryQuery('Aquí va @lista de pre')).toBe('Aquí va ');
        expect(withoutLibraryQuery('Sin nada que buscar')).toBe('Sin nada que buscar');
        expect(withLibraryLink('', 'Lista: https://x')).toBe('Lista: https://x');
        expect(withLibraryLink('Aquí va ', 'Lista: https://x')).toBe('Aquí va Lista: https://x');
        expect(withLibraryLink('Claro, Ana.', 'Lista: https://x')).toBe('Claro, Ana.\nLista: https://x');
    });
});
