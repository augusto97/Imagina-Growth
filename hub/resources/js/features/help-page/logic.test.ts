import { describe, expect, it } from 'vitest';
import { asQuestion, changeOf, choiceOf, findItems, groupByTopic, markFindings, movedTopic, OTHER, readFirst, readyToShow, topicOrder, votesSummary } from './logic';
import type { HelpFinding, HelpItem, HelpTopic } from './types';

const TOPICS: HelpTopic[] = [
    { key: 'envios', name: 'Envíos' },
    { key: 'cambios', name: 'Cambios y devoluciones' },
    { key: 'pagos', name: 'Pagos' },
];

function item(patch: Partial<HelpItem>): HelpItem {
    return { id: 'kns_1', kind: 'faq', title: '¿Hacen envíos?', lead: 'Sí, a todo el país.', topic: 'envios', state: 'on', findings: [], url: null, updated_at: null, votes: { yes: 0, no: 0, wanted: [] }, ...patch };
}

const finding = (text: string, patch: Partial<HelpFinding> = {}): HelpFinding => ({ kind: 'cost', why: 'Habla de tus costos.', text, mark: `cost:${text}`, ...patch });

describe('lo que se muestra, por tema', () => {
    it('va en el orden de los temas, con lo que no tiene tema al final', () => {
        const groups = groupByTopic(TOPICS, [
            item({ id: 'a', topic: 'pagos' }),
            item({ id: 'b', topic: null }),
            item({ id: 'c', topic: 'envios' }),
            item({ id: 'd', topic: 'pagos', state: 'held' }),
            item({ id: 'e', topic: 'envios', state: 'off' }),
        ]);
        expect(groups.map((g) => [g.key, g.items.map((i) => i.id)])).toEqual([
            ['envios', ['c']],
            ['cambios', []],
            ['pagos', ['a', 'd']],
            [OTHER, ['b']],
        ]);
    });

    it('«Otras preguntas» no sale si está vacía, y un tema que ya no existe cae ahí', () => {
        expect(groupByTopic(TOPICS, [item({ topic: 'envios' })]).map((g) => g.key)).toEqual(['envios', 'cambios', 'pagos']);
        expect(groupByTopic(TOPICS, [item({ topic: 'garantias' })]).at(-1)).toMatchObject({ key: OTHER, name: null });
    });

    it('un tema se mueve un lugar y no se sale de la lista', () => {
        expect(topicOrder(movedTopic(TOPICS, 'pagos', -1))).toEqual(['envios', 'pagos', 'cambios']);
        expect(topicOrder(movedTopic(TOPICS, 'envios', -1))).toEqual(['envios', 'cambios', 'pagos']);
        expect(topicOrder(movedTopic(TOPICS, 'pagos', 1))).toEqual(['envios', 'cambios', 'pagos']);
        expect(topicOrder(movedTopic(TOPICS, 'nada', 1))).toEqual(['envios', 'cambios', 'pagos']);
    });
});

describe('elegir qué mostrar', () => {
    const items = [
        item({ id: 'lista', state: 'off', title: '¿Cuánto tarda un envío a Pasto?' }),
        item({ id: 'interna', state: 'off', title: 'Precio al por mayor', lead: 'Podemos bajar hasta 12 %.', findings: [finding('podemos bajar hasta 12 %')] }),
        item({ id: 'espera', state: 'held', title: 'Garantías', findings: [finding('a')] }),
        item({ id: 'puesta', state: 'on' }),
    ];

    it('aparta lo que hay que leer, con lo que dejó de verse primero', () => {
        expect(readyToShow(items).map((i) => i.id)).toEqual(['lista']);
        expect(readFirst(items).map((i) => i.id)).toEqual(['espera', 'interna']);
    });

    it('busca sin tildes, sin mayúsculas y sin plurales, en el título y en lo que dice', () => {
        expect(findItems(items, 'ENVIOS pasto').map((i) => i.id)).toEqual(['lista']);
        expect(findItems(items, 'mayores').map((i) => i.id)).toEqual(['interna']);
        expect(findItems(items, 'bajar').map((i) => i.id)).toEqual(['interna']);
        expect(findItems(items, '  ')).toHaveLength(4);
        expect(findItems(items, 'cita')).toEqual([]);
    });
});

describe('lo que parece interno, marcado en el texto', () => {
    it('lo encuentra aunque el texto tenga otros espacios, saltos de renglón o mayúsculas', () => {
        expect(markFindings('El precio es 90.\nNuestro   costo\nes 40. Escribe a Laura@Tienda.co.', [finding('Nuestro costo es 40'), finding('laura@tienda.co')])).toEqual([
            { text: 'El precio es 90.\n', marked: false },
            { text: 'Nuestro   costo\nes 40', marked: true },
            { text: '. Escribe a ', marked: false },
            { text: 'Laura@Tienda.co', marked: true },
            { text: '.', marked: false },
        ]);
    });

    it('junta lo que se cruza y no se pierde ni una letra', () => {
        const text = 'Nuestro proveedor: Juan 300 123 4567 (llámalo)';
        const pieces = markFindings(text, [finding('proveedor: Juan 300 123'), finding('300 123 4567')]);
        expect(pieces.filter((p) => p.marked).map((p) => p.text)).toEqual(['proveedor: Juan 300 123 4567']);
        expect(pieces.map((p) => p.text).join('')).toBe(text);
    });

    it('sin nada que marcar, o con signos que en una búsqueda significan otra cosa, sale entero', () => {
        expect(markFindings('Hola', [finding('')])).toEqual([{ text: 'Hola', marked: false }]);
        expect(markFindings('Cuesta (más o menos) $40.', [finding('(más o menos) $40')]).map((p) => p.marked)).toEqual([false, true, false]);
        expect(markFindings('Llama al 300-123-4567.', [finding('300-123-4567')]).map((p) => p.marked)).toEqual([false, true, false]);
        expect(markFindings('', [finding('a')])).toEqual([]);
        // El hub corta una frase muy larga con «…».
        expect(markFindings('Nos cuesta 8.500 con todo incluido.', [finding('Nos cuesta 8.500 con…')]).map((p) => p.text)).toEqual(['Nos cuesta 8.500 con', ' todo incluido.']);
    });
});

it('lo que buscaron se propone como una pregunta', () => {
    expect(asQuestion('cambio de talla')).toBe('¿Cambio de talla?');
    expect(asQuestion(' ¿hacen envíos? ')).toBe('¿Hacen envíos?');
    expect(asQuestion('hacen envíos a pasto?')).toBe('¿Hacen envíos a pasto?');
    expect(asQuestion('¿ábren el domingo')).toBe('¿Ábren el domingo?');
});

describe('si sirvió', () => {
    it('dice a cuántas personas, y avisa cuando a la mayoría no', () => {
        expect(votesSummary({ yes: 0, no: 0, wanted: [] })).toBeNull();
        expect(votesSummary({ yes: 8, no: 2, wanted: [] })).toEqual({ yes: 8, total: 10, poor: false });
        expect(votesSummary({ yes: 1, no: 3, wanted: [] })).toEqual({ yes: 1, total: 4, poor: true });
    });
});

describe('mostrarla al guardar una respuesta', () => {
    it('una nueva empieza apagada; una que se ve, prendida y con su tema', () => {
        expect(choiceOf(null)).toEqual({ show: false, topic: '', read: false });
        expect(choiceOf(null, true)).toEqual({ show: true, topic: '', read: false });
        expect(choiceOf({ state: 'on', topic: 'pagos', url: 'x' })).toEqual({ show: true, topic: 'pagos', read: false });
        expect(choiceOf({ state: 'held', topic: null, url: null })).toEqual({ show: true, topic: OTHER, read: false });
        // La que nunca se ha mostrado propone el tema, sin elegirlo por la persona.
        expect(choiceOf({ state: 'off', topic: 'envios', url: null })).toEqual({ show: false, topic: '', read: false });
    });

    it('no manda nada de la página si no se muestra ni se mostraba', () => {
        expect(changeOf({ show: false, topic: '', read: false }, null, [])).toBeUndefined();
        expect(changeOf({ show: false, topic: 'pagos', read: false }, { state: 'on', topic: 'pagos', url: 'x' }, [])).toEqual({ show: false });
        expect(changeOf({ show: true, topic: '', read: false }, null, [])).toEqual({ show: true });
        expect(changeOf({ show: true, topic: 'pagos', read: true }, null, [finding('a')])).toEqual({ show: true, topic: 'pagos', reviewed: ['cost:a'] });
    });
});
