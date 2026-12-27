import { describe, expect, it } from 'vitest';
import { addLink, type Edit, linkUrl, toggleList, toggleMark } from './format';
import { addPeople, mailPlan, mailText, readPeople } from './mailDraft';
import { ownMailPieces, plainMail } from './mailText';

/* El formato y las copias de un correo (0.96.0). «|» marca lo elegido o dónde está el cursor. */

const at = (marked: string): Edit => {
    const [a = '', b = '', c] = marked.split('|');
    return c === undefined ? { text: a + b, start: a.length, end: a.length } : { text: a + b + c, start: a.length, end: a.length + b.length };
};
const show = ({ text, start, end }: Edit) => (start === end ? `${text.slice(0, start)}|${text.slice(start)}` : `${text.slice(0, start)}|${text.slice(start, end)}|${text.slice(end)}`);

describe('negrita, cursiva, lista y enlace', () => {
    it('pone la marca y la quita', () => {
        expect(show(toggleMark(at('Hola |Luisa|, bien'), '*'))).toBe('Hola |*Luisa*|, bien');
        expect(show(toggleMark(at('Hola |*Luisa*|, bien'), '*'))).toBe('Hola |Luisa|, bien');
        expect(show(toggleMark(at('Hola *|Luisa|*, bien'), '*'))).toBe('Hola |Luisa|, bien');
        expect(show(toggleMark(at('Hola |'), '_'))).toBe('Hola _|_');
    });

    it('en varios renglones marca cada uno, sin tocar el guion ni los espacios', () => {
        expect(show(toggleMark(at('|- uno \n\n2. dos|'), '*'))).toBe('|- *uno* \n\n2. *dos*|');
        expect(show(toggleMark(at('|- *uno* \n\n2. *dos*|'), '*'))).toBe('|- uno \n\n2. dos|');
    });

    it('hace la lista con los renglones elegidos y la deshace', () => {
        expect(show(toggleList(at('Llevas:\nu|no\ndo|s\nchao')))).toBe('Llevas:\n|- uno\n- dos|\nchao');
        expect(show(toggleList(at('Llevas:\n|- uno\n- dos|')))).toBe('Llevas:\n|uno\ndos|');
        expect(show(toggleList(at('Llevas:\n|')))).toBe('Llevas:\n- |');
    });

    it('un enlace lleva sus palabras, y solo a una página', () => {
        expect(show(addLink(at('Mira |el catálogo| hoy'), 'el [catálogo]', 'https://tienda.co'))).toBe('Mira [el  catálogo](https://tienda.co)| hoy');
        expect(show(addLink(at('Mira |'), '', 'https://tienda.co'))).toBe('Mira https://tienda.co|');
        expect(linkUrl('tienda.co/a (b)')).toBeNull();
        expect(linkUrl(' tienda.co/a_(b) ')).toBe('https://tienda.co/a_%28b%29');
        for (const bad of ['', 'catálogo', 'javascript:alert(1)', 'https://', 'data:text/html,x']) expect(linkUrl(bad)).toBeNull();
    });

    it('en el chat el enlace se lee con sus palabras y lo demás con su formato', () => {
        const text = 'Mira *esto*: [el catálogo](https://tienda.co/a) o [malo](javascript:alert(1))';
        expect(ownMailPieces(text)).toEqual([
            { kind: 'text', text: 'Mira ' }, { kind: 'bold', text: 'esto' }, { kind: 'text', text: ': ' }, { kind: 'link', text: 'el catálogo', url: 'https://tienda.co/a' }, { kind: 'text', text: ' o [malo](javascript:alert(1))' },
        ]);
        expect(plainMail('Mira [el catálogo](https://tienda.co/a)')).toBe('Mira el catálogo');
    });
});

describe('«Copia a»', () => {
    it('lee direcciones solas o con su nombre, con comillas, comas y tildes', () => {
        expect(readPeople('ana@tienda.co; "Ruiz, José \\"Pepe\\"" <jose@tienda.co>, Gómez, Ángela <angela@tienda.co>\nbeto@tienda.co')).toEqual({
            people: [{ email: 'ana@tienda.co' }, { email: 'jose@tienda.co', name: 'Ruiz, José "Pepe"' }, { email: 'angela@tienda.co', name: 'Gómez, Ángela' }, { email: 'beto@tienda.co' }],
            bad: null,
        });
    });

    it('dice lo que no parece un correo y guarda lo demás', () => {
        expect(readPeople('ana@tienda.co, pepe@')).toEqual({ people: [{ email: 'ana@tienda.co' }], bad: 'pepe@' });
        expect(readPeople('')).toEqual({ people: [], bad: null });
    });

    it('cada quien una sola vez y hasta diez', () => {
        const many = Array.from({ length: 12 }, (_, n) => ({ email: `p${String(n)}@tienda.co` }));
        expect(addPeople([{ email: 'P0@tienda.co' }], many)).toHaveLength(10);
        expect(addPeople([{ email: 'P0@tienda.co' }], many)[1]).toEqual({ email: 'p1@tienda.co' });
    });
});

it('un correo sale en uno solo: la ubicación va al final y lo que no cabe se dice', () => {
    expect(mailText('Te espero', { name: 'Sede norte', address: 'Calle 100 # 10-20', lat: 4.6, lng: -74.1 })).toBe('Te espero\n\nSede norte\nCalle 100 # 10-20\nhttps://www.google.com/maps/search/?api=1&query=4.6,-74.1');
    expect(mailPlan('x'.repeat(20), { max_text: 20 })).toMatchObject({ messages: 1, over: 0, split: false });
    expect(mailPlan('x'.repeat(23), { max_text: 20 })).toMatchObject({ messages: 1, over: 3, split: true });
});
