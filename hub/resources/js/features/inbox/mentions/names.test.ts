import { describe, expect, it } from 'vitest';
import { markNames, type Mate, matchMates, nameQuery, namesIn, pickedIn, withAt, withName, withoutNames } from './names';

/* Nombrar con «@» en una nota (0.88.0): el nombre es texto, y se reconoce igual que en el hub (`tests/Feature/Inbox/ChatMentionsTest`). */

const MATES: Mate[] = [
    { id: 'usr_laura', name: 'Laura Gómez', kind: 'user' },
    { id: 'usr_pedro', name: 'Pedro', kind: 'user' },
    { id: 'usr_ana1', name: 'Ana Ruiz', kind: 'user' },
    { id: 'usr_ana2', name: 'Ana Ruiz', kind: 'user' },
    { id: 'itm_ventas', name: 'Ventas', kind: 'team' },
    { id: 'itm_mayor', name: 'Ventas al por mayor', kind: 'team' },
];

describe('los nombres de un texto', () => {
    const said = (text: string) => namesIn(text, MATES).map((f) => [f.label, f.ids]);

    it('el nombre completo, sin importar tildes ni mayúsculas, y el más largo que calce', () => {
        expect(said('@Laura Gómez ¿le damos el 10 %?')).toEqual([['Laura Gómez', ['usr_laura']]]);
        expect(said('oye @laura gomez, mira')).toEqual([['laura gomez', ['usr_laura']]]);
        expect(said('@Ventas al por mayor')).toEqual([['Ventas al por mayor', ['itm_mayor']]]);
        expect(said('(@Pedro) y @VENTAS.')).toEqual([
            ['Pedro', ['usr_pedro']],
            ['VENTAS', ['itm_ventas']],
        ]);
    });

    it('la primera palabra, si alguien empieza así; con dos iguales dice que son dos', () => {
        expect(said('@Laura ¿puedes?')).toEqual([['Laura', ['usr_laura']]]);
        expect(said('@Ana Ruiz')).toEqual([['Ana Ruiz', ['usr_ana1', 'usr_ana2']]]);
        expect(said('@ana')).toEqual([['ana', ['usr_ana1', 'usr_ana2']]]);
    });

    it('un nombre de dos palabras se entiende sin el apellido, y dice cuál de dos que empiezan igual', () => {
        const juanes: Mate[] = [
            { id: 'usr_1', name: 'Juan Pablo Ríos', kind: 'user' },
            { id: 'usr_2', name: 'Juan Camilo de la Peña', kind: 'user' },
            { id: 'itm_1', name: 'Ventas y soporte', kind: 'team' },
        ];
        const one = (text: string) => namesIn(text, juanes).map((f) => [f.label, f.ids]);
        expect(one('@Juan Pablo ¿lo llamas?')).toEqual([['Juan Pablo', ['usr_1']]]);
        expect(one('@juan camilo de la otra sede')).toEqual([['juan camilo', ['usr_2']]]);
        expect(one('@Juan ¿lo llamas?')).toEqual([['Juan', ['usr_1', 'usr_2']]]);
        expect(one('@Ventas y @Juan Pablo')).toEqual([
            ['Ventas', ['itm_1']],
            ['Juan Pablo', ['usr_1']],
        ]);
    });

    it('un correo, el usuario de una red o alguien que no es del equipo no nombran a nadie', () => {
        for (const text of ['ventas@tienda.com', 'escribe a pedro@ventas', '@Anabel', '@laura_gomez', '@laura.gomez es su Instagram', '@ventas.sonrisa', '@pedro-lara', '@Carlos', '@', '@ Laura']) expect(said(text), text).toEqual([]);
        // Un punto al final de la frase sí termina el nombre.
        expect(said('Le pregunté a @Laura. Ya viene')).toEqual([['Laura', ['usr_laura']]]);
    });
});

describe('buscar a quién', () => {
    it('desde la «@» hasta el cursor, también en la mitad de la nota', () => {
        expect(nameQuery('@', 1, MATES)).toEqual({ at: 0, query: '' });
        expect(nameQuery('mira @Lau', 9, MATES)).toEqual({ at: 5, query: 'Lau' });
        expect(nameQuery('mira @Lau y dime', 9, MATES)).toEqual({ at: 5, query: 'Lau' });
        expect(nameQuery('mira @Laura Gó', 14, MATES)).toEqual({ at: 5, query: 'Laura Gó' });
        for (const text of ['hola', 'ana@tienda', '@ hola', '@Lau\n', '@Laura Gómez ']) expect(nameQuery(text, text.length, MATES), text).toBeNull();
    });

    it('cada palabra empieza una del nombre, y primero los que empiezan así', () => {
        expect(matchMates(MATES, '')).toHaveLength(6);
        expect(matchMates(MATES, 'gom').map((m) => m.id)).toEqual(['usr_laura']);
        expect(matchMates([{ id: 'usr_x', name: 'María Ana', kind: 'user' }, ...MATES], 'ana').map((m) => m.id)).toEqual(['usr_ana1', 'usr_ana2', 'usr_x']);
        expect(matchMates(MATES, 'laura gómez ¿le')).toEqual([]);
        expect(matchMates(MATES, '¿?')).toEqual([]);
    });

    it('al elegir queda el nombre completo y el cursor después', () => {
        expect(withName('mira @Lau', 9, 5, 'Laura Gómez')).toEqual({ text: 'mira @Laura Gómez ', cursor: 18 });
        expect(withName('mira @Lau y dime', 9, 5, 'Laura Gómez')).toEqual({ text: 'mira @Laura Gómez y dime', cursor: 17 });
        // Con el cursor en la mitad de lo escrito, no queda un pedazo.
        expect(withName('@Laura', 3, 0, 'Laura Gómez')).toEqual({ text: '@Laura Gómez ', cursor: 13 });
        // Otra palabra pegada no se pierde.
        expect(withName('mira @esto', 6, 5, 'Laura Gómez')).toEqual({ text: 'mira @Laura Gómez esto', cursor: 18 });
        expect(withName('@Laesto', 3, 0, 'Laura Gómez')).toEqual({ text: '@Laura Gómez esto', cursor: 13 });
        expect(withAt('mira', 4, 4)).toEqual({ text: 'mira @', cursor: 6 });
        expect(withAt('', 0, 0)).toEqual({ text: '@', cursor: 1 });
        expect(withAt('mira esto', 5, 5)).toEqual({ text: 'mira @ esto', cursor: 6 });
        expect(withAt('mira esto, ya', 5, 9)).toEqual({ text: 'mira @, ya', cursor: 6 });
    });
});

describe('quitar los nombres de lo que va para el cliente', () => {
    it.each([
        ['@Laura Gómez, ¿le damos el 10 %?', '¿le damos el 10 %?'],
        ['@Laura: ya pagó', 'ya pagó'],
        ['Oye @Laura ¿le damos el 10 %?', 'Oye ¿le damos el 10 %?'],
        ['Oye @Laura, ¿le damos?', 'Oye, ¿le damos?'],
        ['¿Le damos el 10 %? @Laura Gómez', '¿Le damos el 10 %?'],
        ['Que lo confirme @Ventas.', 'Que lo confirme.'],
        ['@Laura y @Pedro ya está listo', 'ya está listo'],
        ['@Laura, @Pedro @Ventas\nHola, ya salió tu pedido', 'Hola, ya salió tu pedido'],
        ['Hola\n@Pedro\nTe esperamos', 'Hola\nTe esperamos'],
        ['@Laura Gómez', ''],
        ['Escríbenos a ventas@tienda.com', 'Escríbenos a ventas@tienda.com'],
        ['  sin nombres  ', '  sin nombres  '],
    ])('%s', (text, expected) => {
        expect(withoutNames(text, MATES)).toBe(expected);
    });
});

describe('los nombres de una nota, para resaltarlos', () => {
    const said = (text: string, ...labels: string[]) => markNames(text, labels.map((label) => ({ label, me: label === 'Ana Ruiz' }))).map((p) => (p.mention ? `[${p.text}${p.mention.me ? '!' : ''}]` : p.text));

    it('como los guardó el hub: el más largo que calce, tal cual quedó escrito', () => {
        expect(said('@Ana Ruiz, mira con @Ventas.', 'Ana Ruiz', 'Ventas')).toEqual(['[@Ana Ruiz!]', ', mira con ', '[@Ventas]', '.']);
        expect(said('Oye @Ana y @Ana Ruiz', 'Ana', 'Ana Ruiz')).toEqual(['Oye ', '[@Ana]', ' y ', '[@Ana Ruiz!]']);
    });

    it('no resalta el usuario de una red, un correo ni una nota sin nombres', () => {
        expect(said('@anabel y ventas@Ventas.co', 'Ana', 'Ventas')).toEqual(['@anabel y ventas@Ventas.co']);
        expect(said('@Anabel', 'Ana')).toEqual(['@Anabel']);
        expect(markNames('@Ana mira', undefined)).toEqual([{ text: '@Ana mira' }]);
        expect(markNames('', [{ label: 'Ana', me: false }])).toEqual([]);
    });
});

it('lo que se eligió en la lista viaja mientras siga en la nota', () => {
    expect(pickedIn('@Ana Ruiz y @Laura', ['usr_ana2', 'usr_laura', 'usr_ana2', 'usr_pedro'], MATES)).toEqual(['usr_ana2', 'usr_laura']);
    expect(pickedIn('ya no', ['usr_ana2'], MATES)).toEqual([]);
});
