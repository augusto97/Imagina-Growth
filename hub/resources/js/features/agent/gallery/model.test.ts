import { describe, expect, it } from 'vitest';
import { ApiError } from '@/lib/api';
import type { AgentAction } from '../actions';
import {
    addAsked,
    appDraftOf,
    appPayload,
    appPrint,
    appProblems,
    askedList,
    changeAsked,
    changeFree,
    changeSource,
    cleanPaste,
    dropAsked,
    filterCards,
    fixStep,
    footOf,
    freeColumn,
    galleryCards,
    inputProblem,
    knownOfApp,
    knownOfTable,
    moveColumn,
    namedBy,
    newSheetDraft,
    otherHost,
    pickOption,
    proposeFilled,
    proposeSaid,
    renameFree,
    replaceColumn,
    sampleOf,
    saidRow,
    settle,
    settleApp,
    sheetChanged,
    sheetDraftOf,
    sheetPayload,
    sheetPrint,
    sheetProblems,
    split,
    startColumns,
    stepOfPath,
    toggleSay,
    toggleSearch,
    troubleOf,
} from './model';
import type { AppInput, FilledColumn, GalleryApp, SheetTable, TableColumn } from './types';

/* La lógica de la lista de acciones y sus pantallas (0.90.0, docs/diseno/conexiones-abiertas.md §2.3, §2.4 y §3). */

/** Lo que tiene que estar para que la prueba tenga sentido. */
function must<T>(value: T | undefined): T {
    if (value === undefined) throw new Error('No está.');
    return value;
}

const column = (index: number, title: string, lookup: TableColumn['lookup'] = null, append: Partial<TableColumn['append']> = {}, more: Partial<TableColumn> = {}): TableColumn => ({
    index,
    letter: 'ABCDEFGHIJKL'[index] ?? 'Z',
    title,
    n: 1,
    of: 1,
    filled: 3,
    lookup,
    append: { source: 'field', type: 'string', required: true, ...append },
    ...more,
});

const table = (columns: TableColumn[], rows: string[][] = [], more: Partial<SheetTable> = {}): SheetTable => ({
    empty: columns.length === 0,
    header_row: 0,
    titled: true,
    title_rows: [],
    columns,
    rows: rows.map((cells, i) => ({ row: i + 2, cells })),
    total: rows.length,
    carried: 0,
    cut: false,
    wide: false,
    read_at: '2026-12-24T10:00:00+00:00',
    ...more,
});

const prices = table(
    [column(0, 'Producto', 'name'), column(1, 'Ref.', 'code'), column(2, 'Precio', 'say'), column(3, ''), column(4, 'Costo', 'private'), column(5, 'Pasillo')],
    [
        ['', 'C-50', '$ 32.000', '', '27.350', '4'],
        ['Cemento gris', 'C-25', '41000', '', '35.900', ''],
    ],
);

const input = (patch: Partial<AppInput>): AppInput => ({
    key: 'direccion',
    type: 'address',
    secret: true,
    optional: false,
    generate: false,
    label: 'La dirección',
    help: null,
    placeholder: null,
    default: null,
    max: 2000,
    host: null,
    search: null,
    after: null,
    with: null,
    pattern: null,
    wrong: null,
    manual: null,
    ...patch,
});

const app = (patch: Partial<GalleryApp> = {}): GalleryApp => ({
    key: 'slack',
    app: 'Slack',
    name: 'Avisar en Slack',
    does: 'Le avisa a tu equipo en un canal cuando un cliente pide algo que no puede esperar.',
    group: 'team',
    icon: 'megaphone',
    search: ['notificacion', 'canal'],
    kind: 'write',
    needs: null,
    other: null,
    steps: [],
    after: [],
    inputs: [input({ pattern: '^https://hooks\\.slack\\.com/services/T\\w+/B\\w+/\\w+$', wrong: 'Esa no es la dirección del canal.' })],
    when: 'Cuando algo no pueda esperar.',
    fields: [{ key: 'motivo', label: 'Qué necesita', type: 'string', required: true, description: 'En una frase.', from_customer: false, example: 'Que lo llamen', fixed: false }],
    texts: [{ key: 'mensaje', label: 'El mensaje', default: '{{contacto.nombre}}: {{motivo}}', max: 1000, lines: 4, optional: false }],
    columns: null,
    confirm: 'Voy a avisarle al equipo:',
    done: 'Listo, ya le avisé al equipo.',
    test: 'Llega de verdad.',
    success: 'Slack lo recibió.',
    example: null,
    ...patch,
});

const saved = (patch: Partial<AgentAction>): AgentAction =>
    ({ id: 'aga_1', key: 'x', type: 'http', system: 'Slack', detail: {}, name: 'Avisar', kind: 'write', permission: 'customer', mode: 'customer', status: 'active', when: 'Cuando sí.', fields: [], confirm_template: null, done_template: null, ...patch }) as unknown as AgentAction;

describe('la lista', () => {
    const cards = galleryCards([app(), app({ key: 'notion', app: 'Notion', name: 'Anotar en Notion', does: 'Agrega una fila a tu base.', group: 'tables', search: ['pagina'] })], (key) => ({ name: key, does: `hace ${key}`, words: key === 'sheet_append' ? 'excel pedidos' : '' }));

    it('primero las hojas, después las apps, y al final «Otra app» y «Tu propio sistema»', () => {
        expect(cards.map((c) => c.key)).toEqual(['sheet_lookup', 'sheet_append', 'slack', 'notion', 'mcp', 'own']);
        expect(cards.map((c) => c.group)).toEqual(['tables', 'tables', 'team', 'tables', 'more', 'more']);
    });

    it('se encuentra con las palabras de la persona, sin tildes y en cualquier orden', () => {
        const found = (query: string, group: 'all' | 'tables' | 'team' = 'all') => filterCards(cards, query, group).map((c) => c.key);
        expect(found('equipo AVISÁ')).toEqual(['slack']);
        expect(found('notificación')).toEqual(['slack']);
        expect(found('excel')).toEqual(['sheet_append']);
        expect(found('', 'tables')).toEqual(['sheet_lookup', 'sheet_append', 'notion']);
        expect(found('slack', 'tables')).toEqual([]);
        expect(found('nada de eso')).toEqual([]);
    });
});

describe('qué puede decir de una hoja', () => {
    const known = knownOfTable(prices);

    it('una columna sin título no se puede elegir, y cada una enseña lo que tiene en la primera fila llena', () => {
        expect(known.map((c) => [c.title, c.example])).toEqual([
            ['Producto', 'Cemento gris'],
            ['Ref.', 'C-50'],
            ['Precio', '$ 32.000'],
            ['Costo', '27.350'],
            ['Pasillo', '4'],
        ]);
    });

    it('propone buscar por el nombre y la referencia, y decir solo lo que se sabe que es para el público', () => {
        expect(proposeSaid(known, 3)).toEqual([
            { title: 'Producto', n: 1, of: 1, search: true },
            { title: 'Ref.', n: 1, of: 1, search: true },
            { title: 'Precio', n: 1, of: 1, search: false },
        ]);
        // En una app que busca por una sola, el nombre.
        expect(proposeSaid(known, 1).filter((c) => c.search).map((c) => c.title)).toEqual(['Producto']);
        // Sin nada que se reconozca no se marca nada: lo decide la persona.
        expect(proposeSaid(knownOfTable(table([column(0, 'Alfa'), column(1, 'Beta')])), 3)).toEqual([]);
    });

    it('marcar y desmarcar deja las columnas en el orden de la hoja, y por la que busca siempre se dice', () => {
        const [, , , costo, pasillo] = known;
        let said = proposeSaid(known, 3);
        said = toggleSay(said, must(pasillo), known);
        said = toggleSay(said, must(costo), known);
        expect(said.map((c) => c.title)).toEqual(['Producto', 'Ref.', 'Precio', 'Costo', 'Pasillo']);
        said = toggleSay(said, must(costo), known);
        expect(said.map((c) => c.title)).not.toContain('Costo');
        said = toggleSearch(said, must(costo), known, 4);
        expect(said.filter((c) => c.search).map((c) => c.title)).toEqual(['Producto', 'Ref.', 'Costo']);
        // Dejar de buscar por ella no la calla.
        said = toggleSearch(said, must(costo), known, 4);
        expect(said.find((c) => c.title === 'Costo')).toMatchObject({ search: false });
        // Con una sola, elegir otra la cambia.
        expect(toggleSearch(proposeSaid(known, 1), must(known[1]), known, 1).filter((c) => c.search).map((c) => c.title)).toEqual(['Ref.']);
    });

    it('al volver a leer la hoja se conserva lo elegido, y lo que ya no está se puede cambiar por otra', () => {
        const said = proposeSaid(known, 3);
        const now = knownOfTable(table([column(0, 'PRODUCTO', 'name'), column(1, 'Ref', 'code'), column(2, 'Precio con IVA', 'say')]));
        const { kept, gone } = split(said, now);
        expect(kept.map((c) => c.title)).toEqual(['Producto', 'Ref.']);
        expect(gone.map((c) => c.title)).toEqual(['Precio']);
        expect(replaceColumn(said, must(gone[0]), must(now[2])).map((c) => c.title)).toEqual(['Producto', 'Ref.', 'Precio con IVA']);
        // Ahora hay dos «Precio»: no se sabe cuál era, y no se adivina.
        const twice = knownOfTable(table([column(0, 'Producto', 'name'), column(1, 'Ref.', 'code'), column(2, 'Precio', 'say', {}, { of: 2 }), column(3, 'Precio', 'say', {}, { n: 2, of: 2 })]));
        expect(split(said, twice).gone.map((c) => c.title)).toEqual(['Precio']);
    });
});

describe('qué se anota y en qué columna', () => {
    const orders = knownOfTable(
        table(
            [
                column(0, 'Fecha', null, { source: 'date' }),
                column(1, 'Cliente', null, { source: 'name' }),
                column(2, 'Producto'),
                column(3, 'Cantidad', null, { type: 'integer' }),
                column(4, 'Estado', null, { source: null }),
                column(5, 'Observaciones', null, { required: false }),
            ],
            [['12/12/2026', 'Ana', 'Caja x 12', '3', 'Listo', '']],
        ),
    );

    it('propone lo que pone la app y lo que pregunta el agente; lo que llena el negocio queda por fuera', () => {
        const filled = proposeFilled(orders);
        expect(filled.map((c) => [c.title, c.source])).toEqual([
            ['Fecha', 'date'],
            ['Cliente', 'name'],
            ['Producto', 'field'],
            ['Cantidad', 'field'],
            ['Observaciones', 'field'],
        ]);
        expect(askedList(filled).map((f) => [f.key, f.label, f.type, f.required, f.example])).toEqual([
            ['producto', 'Producto', 'string', true, 'Caja x 12'],
            ['cantidad', 'Cantidad', 'integer', true, '3'],
            ['observaciones', 'Observaciones', 'string', false, ''],
        ]);
    });

    it('el agente pregunta ocho datos como mucho y el código va en una sola columna', () => {
        const many = knownOfTable(table([column(0, 'Id', null, { source: 'code' }), column(1, 'Radicado', null, { source: 'code' }), ...Array.from({ length: 10 }, (_, i) => column(i + 2, `Dato ${i + 1}`))]));
        const filled = proposeFilled(many);
        expect(filled.filter((c) => c.source === 'field')).toHaveLength(8);
        expect(filled.filter((c) => c.source === 'code').map((c) => c.title)).toEqual(['Id']);
    });

    it('el nombre corto no choca ni usa uno reservado, y cambiarle el nombre al dato no lo cambia', () => {
        const some = knownOfTable(table([column(0, 'Contacto'), column(1, 'Teléfono de casa'), column(2, 'teléfono  de casa', null, {}, { n: 2, of: 2 })]));
        const filled = proposeFilled(some);
        expect(askedList(filled).map((f) => f.key)).toEqual(['dato', 'telefono_de_casa', 'telefono_de_casa_2']);
        const renamed = filled.map((c, i) => (i === 1 && c.field ? { ...c, field: { ...c.field, label: 'Otro número' } } : c));
        const draft = { ...newSheetDraft('sheet_append', { name: 'A', when: 'B', done: '' }), sheet: { file_id: 'hoja', file_name: 'H', tab_id: 0, tab_name: 'T' }, filled };
        expect(sheetPrint({ ...draft, filled: renamed, name: 'Otro', when: 'Otro' })).toBe(sheetPrint(draft));
    });

    it('cambiar qué va en una columna, dejarla sin nada y volver', () => {
        const estado = must(orders[4]);
        const filled = proposeFilled(orders);
        const asked = changeSource(filled, estado, 'field', orders);
        expect(asked.map((c) => c.title)).toEqual(['Fecha', 'Cliente', 'Producto', 'Cantidad', 'Estado', 'Observaciones']);
        expect(asked.find((c) => c.title === 'Estado')?.field).toMatchObject({ key: 'estado', label: 'Estado', type: 'string' });
        expect(changeSource(asked, estado, null, orders).map((c) => c.title)).toEqual(filled.map((c) => c.title));
        expect(changeSource(asked, must(orders[2]), 'chat', orders).find((c) => c.title === 'Producto')).toMatchObject({ source: 'chat', field: null });
    });

    it('la columna que ya no está pasa a ser otra con el mismo dato, si en la nueva cabe', () => {
        const filled = proposeFilled(orders);
        const quantity = must(filled.find((c) => c.title === 'Cantidad'));
        const asked = changeAsked(filled, quantity.id, { label: 'Cuántas unidades', description: 'Enteras' });
        const now = knownOfTable(table([column(0, 'Fecha', null, { source: 'date' }), column(1, 'Unidades', null, { type: 'integer' }), column(2, 'Producto')]));
        const moved = moveColumn(asked, must(asked.find((c) => c.title === 'Cantidad')), must(now[1]), now);
        expect(moved.map((c) => c.title)).toEqual(['Fecha', 'Unidades', 'Producto', 'Cliente', 'Observaciones']);
        // El mismo dato, con su nombre corto y lo que la persona escribió.
        expect(moved.find((c) => c.title === 'Unidades')?.field).toMatchObject({ key: 'cantidad', label: 'Cuántas unidades', description: 'Enteras' });
    });

    it('en una pestaña vacía se empieza con algo hecho y cada columna se puede cambiar', () => {
        const start = startColumns('orders', (word) => ({ date: 'Fecha', customer: 'Cliente', phone: 'Teléfono', product: 'Producto', quantity: 'Cantidad', address: 'Dirección', chat: 'Chat' })[word] ?? word);
        expect(start.map((c) => [c.title, c.source, c.field?.key ?? null, c.field?.type ?? null, c.field?.required ?? null])).toEqual([
            ['Fecha', 'date', null, null, null],
            ['Cliente', 'name', null, null, null],
            ['Teléfono', 'phone', null, null, null],
            ['Producto', 'field', 'producto', 'string', true],
            ['Cantidad', 'field', 'cantidad', 'integer', true],
            ['Dirección', 'field', 'direccion', 'string', false],
            ['Chat', 'chat', null, null, null],
        ]);
        expect(new Set(start.map((c) => c.id)).size).toBe(start.length);
        const product = must(start[3]);
        // El dato sigue al título mientras nadie le ponga su propio nombre.
        const renamed = renameFree(start, product.id, 'Servicio');
        expect(renamed[3]).toMatchObject({ title: 'Servicio', field: { key: 'servicio', label: 'Servicio' } });
        const own = renameFree(changeAsked(renamed, product.id, { label: 'Qué servicio quiere' }), product.id, 'Trabajo');
        expect(own[3]).toMatchObject({ title: 'Trabajo', field: { key: 'servicio', label: 'Qué servicio quiere' } });
        expect(changeFree(start, product.id, 'email')[3]).toMatchObject({ source: 'email', field: null });
        // Un solo código: el de antes se quita.
        const code = changeFree(start, must(start[0]).id, 'code');
        expect(changeFree(code, must(start[6]).id, 'code').filter((c) => c.source === 'code').map((c) => c.title)).toEqual(['Chat']);
    });

    it('al leer otra hoja se conserva lo que también está en ella; al leer la misma, además lo que falta', () => {
        const draft = { ...newSheetDraft('sheet_append', { name: 'A', when: 'B', done: '' }), sheet: { file_id: 'hoja', file_name: 'H', tab_id: 0, tab_name: 'T' } };
        const first = settle(draft, table([column(0, 'Fecha', null, { source: 'date' }), column(1, 'Producto')], [], { header_row: 3 }), true);
        expect([first.header, first.filled.map((c) => c.title)]).toEqual([3, ['Fecha', 'Producto']]);
        const other = table([column(0, 'Fecha', null, { source: 'date' }), column(1, 'Talla')]);
        expect(settle(first, other, true).filled.map((c) => c.title)).toEqual(['Fecha']);
        expect(settle(first, other, false).filled.map((c) => c.title)).toEqual(['Fecha', 'Producto']);
        // No queda ninguna: se propone de nuevo.
        expect(settle(first, table([column(0, 'Talla')]), false).filled.map((c) => c.title)).toEqual(['Talla']);
        // En una pestaña vacía, lo que se escribió para ella sigue ahí al volver a leerla.
        const empty = { ...first, filled: [freeColumn([], 'Servicio')] };
        expect(settle(empty, table([]), false).filled.map((c) => c.title)).toEqual(['Servicio']);
        expect(settle(first, table([]), true).filled).toEqual([]);
        const lookup = { ...draft, type: 'sheet_lookup' as const };
        expect(settle(lookup, prices, true).said.map((c) => c.title)).toEqual(['Producto', 'Ref.', 'Precio']);
    });

    it('un valor de ejemplo para cada tipo, para no dejar la prueba en blanco', () => {
        const field = (type: 'string' | 'integer' | 'date' | 'boolean' | 'enum', more = {}) => ({ key: 'x', label: 'Talla', type, required: true, description: '', options: '', from_customer: false, example: '', ...more });
        expect(sampleOf(field('integer'))).toBe('2');
        expect(sampleOf(field('date'), new Date('2026-12-24T12:00:00'))).toBe('2026-12-25');
        expect(sampleOf(field('boolean'))).toBe('true');
        expect(sampleOf(field('enum', { options: 'S, M, L' }))).toBe('S');
        expect(sampleOf(field('string', { example: 'Azul' }))).toBe('Azul');
        expect(sampleOf(field('string'))).toBe('');
        // Un dato opcional sin ejemplo se queda vacío: así también se prueba.
        expect(sampleOf(field('integer', { required: false }))).toBe('');
    });
});

describe('la acción de una hoja, como la recibe el hub', () => {
    const sheet = { file_id: 'hoja_1', file_name: 'Precios', tab_id: 0, tab_name: 'Lista' };
    const lookup = { ...newSheetDraft('sheet_lookup', { name: 'Buscar', when: 'Cuando pregunten.', done: '' }), sheet, header: 2, said: proposeSaid(knownOfTable(prices), 3) };

    it('manda la hoja, la fila de los títulos y solo las columnas elegidas', () => {
        expect(sheetPayload(lookup)).toEqual({
            type: 'sheet_lookup',
            name: 'Buscar',
            when: 'Cuando pregunten.',
            sheet,
            header_row: 2,
            columns: [
                { title: 'Producto', n: 1, of: 1, search: true },
                { title: 'Ref.', n: 1, of: 1, search: true },
                { title: 'Precio', n: 1, of: 1, search: false },
            ],
        });
        expect(JSON.stringify(sheetPayload(lookup))).not.toContain('Costo');
    });

    it('la que ya está guardada se abre como quedó y no se ve cambiada', () => {
        const action = saved({
            type: 'sheet_append',
            name: 'Anotar pedidos',
            done_template: 'Listo.',
            detail: {
                sheet: { ...sheet, url: 'https://docs.google.com/x' },
                columns: [
                    { title: 'Fecha', n: 1, of: 1, source: 'date', field: null },
                    { title: 'Talla', n: 1, of: 1, source: 'field', field: { key: 'talla', label: 'Talla', type: 'enum', required: true, description: null, options: ['S', 'M'], from_customer: false } },
                ],
                code: null,
                problem: null,
            },
        });
        const draft = sheetDraftOf(action);
        expect(draft).toMatchObject({ type: 'sheet_append', sheet, name: 'Anotar pedidos', done: 'Listo.', confirm: '' });
        expect(sheetPayload(draft)).toMatchObject({
            columns: [
                { title: 'Fecha', source: 'date' },
                { title: 'Talla', source: 'field', field: { key: 'talla', type: 'enum', options: ['S', 'M'], description: null } },
            ],
            confirm_template: null,
            done_template: 'Listo.',
        });
        expect(sheetPrint(sheetDraftOf(action))).toBe(sheetPrint(draft));
        // La fila de los títulos la encuentra la app: que se haya movido no es un cambio de la persona; elegir otra, sí.
        expect(sheetChanged({ ...draft, header: 4 }, draft)).toBe(false);
        expect(sheetChanged({ ...draft, row: 4, header: 4 }, draft)).toBe(true);
        expect(sheetChanged({ ...draft, when: 'Otra cosa.' }, draft)).toBe(true);
        const other = { ...draft, filled: draft.filled.map((c) => (c.field ? { ...c, field: { ...c.field, options: 'S, M, L' } } : c)) };
        expect(sheetPrint(other)).not.toBe(sheetPrint(draft));
    });

    it('la fila se nombra por el nombre y no por la referencia, aunque esa columna vaya primero', () => {
        const known = knownOfTable(table([column(0, 'Ref.', 'code'), column(1, 'Producto', 'name'), column(2, 'Precio', 'say'), column(3, 'Alfa')]));
        const said = (...titles: string[]) => titles.map((title) => ({ title, n: 1, of: 1, search: title !== 'Precio' }));
        expect(namedBy(said('Ref.', 'Producto', 'Precio'), known)).toBe(1);
        expect(namedBy(said('Precio', 'Ref.', 'Alfa'), known)).toBe(2);
        expect(namedBy(said('Precio', 'Ref.'), known)).toBe(1);
        expect(namedBy(said('Precio'), known)).toBe(0);
    });

    it('una fila se cuenta por su nombre y lo que está vacío no se dice', () => {
        const titles = ['Ref.', 'Producto', 'Precio', 'Nota'];
        expect(saidRow(titles, ['C-50', 'Cemento gris', '$ 32.000', ''], 1)).toEqual({
            name: 'Cemento gris',
            facts: [
                { title: 'Ref.', value: 'C-50' },
                { title: 'Precio', value: '$ 32.000' },
            ],
        });
        expect(saidRow(titles, ['C-50', '', '$ 32.000', ''], 1)).toEqual({ name: 'C-50', facts: [{ title: 'Precio', value: '$ 32.000' }] });
        expect(saidRow(titles, ['', '', '', ''], 1)).toEqual({ name: '', facts: [] });
    });

    it('dice qué falta en cada paso', () => {
        const fresh = newSheetDraft('sheet_lookup', { name: 'Buscar', when: 'x', done: '' });
        expect(sheetProblems(fresh, null)).toMatchObject({ sheet: { key: 'pickSheet' } });
        expect(sheetProblems(lookup, prices)).toEqual({});
        expect(sheetProblems({ ...lookup, said: lookup.said.map((c) => ({ ...c, search: false })) }, prices)).toEqual({ columns: { key: 'pickSearch' } });
        // Una pestaña vacía no sirve para buscar; para anotar, sí.
        expect(sheetProblems(lookup, table([]))).toMatchObject({ sheet: { key: 'emptySheet' } });
        expect(sheetProblems({ ...lookup, name: ' ', when: '' }, prices)).toEqual({ name: { key: 'required' }, when: { key: 'required' } });

        const append = { ...lookup, type: 'sheet_append' as const, filled: [] as FilledColumn[] };
        expect(sheetProblems(append, prices)).toEqual({ columns: { key: 'pickColumns' } });
        const free = freeColumn([], '');
        expect(sheetProblems({ ...append, filled: [free] }, table([]))).toMatchObject({ 'columns.0.title': { key: 'required' } });
        const twice = [freeColumn([], 'Producto'), freeColumn([], 'producto ')];
        expect(sheetProblems({ ...append, filled: twice }, table([]))).toMatchObject({ 'columns.1.title': { key: 'repeated' } });
        const list = freeColumn([], 'Talla');
        expect(sheetProblems({ ...append, filled: [{ ...list, field: list.field ? { ...list.field, type: 'enum' } : null }] }, table([]))).toEqual({ 'columns.0.field.options': { key: 'optionsRequired' } });
        // Una elegida que ya no está en la hoja no deja seguir.
        expect(sheetProblems({ ...lookup, said: [...lookup.said, { title: 'Oferta', n: 1, of: 1, search: false }] }, prices)).toEqual({ columns: { key: 'gone', values: { list: '«Oferta»' } } });
    });
});

describe('una app de la lista', () => {
    it('la dirección mal pegada se dice con las palabras de esa app; lo que se cuela al copiar no estorba', () => {
        const [address] = app().inputs;
        expect(cleanPaste('  "https://hooks.slack.com/services/T1/B1/abc" \n')).toBe('https://hooks.slack.com/services/T1/B1/abc');
        expect(inputProblem(must(address), 'https://hooks.slack.com/services/T1/B1/abc', false)).toBeNull();
        expect(inputProblem(must(address), 'hooks.slack.com/services/T1/B1/abc', false)).toBeNull();
        expect(inputProblem(must(address), 'https://hooks.slack.com/services/T1', false)).toEqual({ text: 'Esa no es la dirección del canal.' });
        expect(inputProblem(must(address), '', false)).toEqual({ key: 'missing' });
        // La guardada no se vuelve a pedir.
        expect(inputProblem(must(address), '', true)).toBeNull();
        const plain = input({ host: 'zapier.com' });
        expect(inputProblem(plain, 'http://hooks.zapier.com/x', false)).toEqual({ key: 'https' });
        expect(inputProblem(plain, 'hola', false)).toEqual({ key: 'address' });
        // Otro lugar se avisa, pero no se impide: puede tener su propio dominio.
        expect(inputProblem(plain, 'https://hooks.otra.co/x', false)).toBeNull();
        expect(otherHost(plain, 'https://hooks.otra.co/x')).toBe('hooks.otra.co');
        expect(otherHost(plain, 'https://hooks.zapier.com/x')).toBeNull();
        expect(otherHost(plain, 'https://zapier.com.malo.co/x')).toBe('zapier.com.malo.co');
        const key = input({ key: 'token', type: 'secret' });
        expect(inputProblem(key, 'abc def', false)).toEqual({ key: 'secretSpaces' });
    });

    it('empieza con lo que propone la lista y manda la clave únicamente si se escribió', () => {
        const draft = appDraftOf(app(), null);
        expect(draft).toMatchObject({ template: 'slack', name: 'Avisar en Slack', when: 'Cuando algo no pueda esperar.', texts: { mensaje: '{{contacto.nombre}}: {{motivo}}' }, done: 'Listo, ya le avisé al equipo.', confirm: '' });
        const payload = appPayload(app(), { ...draft, inputs: { direccion: ' https://hooks.slack.com/services/T1/B1/abc ' } });
        expect(payload).toEqual({
            template: 'slack',
            name: 'Avisar en Slack',
            when: 'Cuando algo no pueda esperar.',
            inputs: { direccion: 'https://hooks.slack.com/services/T1/B1/abc' },
            labels: {},
            forget: [],
            fields: [{ key: 'motivo', label: 'Qué necesita', type: 'string', required: true, description: 'En una frase.', options: [], from_customer: false }],
            texts: { mensaje: '{{contacto.nombre}}: {{motivo}}' },
            // Sin un texto propio, el cliente lee los datos uno por uno; el de «hecho» sí va: sin él diría un «Listo» a secas.
            confirm_template: null,
            done_template: 'Listo, ya le avisé al equipo.',
        });
        expect(appPayload(app(), draft).inputs).toEqual({ direccion: '' });
    });

    it('la guardada se abre sin su clave, y cambiar el nombre no obliga a probarla otra vez', () => {
        const action = saved({
            name: 'Avisar a ventas',
            done_template: 'Ya les dije.',
            fields: [{ key: 'motivo', label: 'Motivo', type: 'string', required: true, description: null, options: [], from_customer: false }],
            detail: { app: 'Slack', template: 'slack', icon: 'megaphone', setup: { inputs: {}, texts: { mensaje: 'Hola {{motivo}}' }, columns: [] }, saved: { direccion: 'x9z1' }, problem: null },
        });
        const draft = appDraftOf(app(), action);
        expect(draft).toMatchObject({ inputs: { direccion: '' }, texts: { mensaje: 'Hola {{motivo}}' }, name: 'Avisar a ventas', done: 'Ya les dije.' });
        expect(draft.fields.map((f) => [f.key, f.label, f.example])).toEqual([['motivo', 'Motivo', 'Que lo llamen']]);
        expect(appProblems(app(), draft, { saved: { direccion: 'x9z1' } })).toEqual({});
        expect(appPrint(app(), { ...draft, name: 'Otro', when: 'Otro', done: '' })).toBe(appPrint(app(), draft));
        expect(appPrint(app(), { ...draft, texts: { mensaje: 'Otro {{motivo}}' } })).not.toBe(appPrint(app(), draft));
        // Quitar la guardada y no poner otra: falta.
        expect(appProblems(app(), { ...draft, forget: ['direccion'] }, { saved: { direccion: 'x9z1' } })).toEqual({ 'inputs.direccion': { key: 'missing' } });
    });

    it('dos claves que van juntas se piden juntas, y lo que se elige de una lista también', () => {
        const trello = app({
            inputs: [input({ key: 'clave', type: 'secret' }), input({ key: 'token', type: 'secret' }), input({ key: 'tablero', type: 'choice', secret: false }), input({ key: 'lista', type: 'choice', secret: false, after: 'tablero' })],
        });
        const draft = { ...appDraftOf(trello, null), inputs: { clave: 'nueva', token: '', tablero: '', lista: '' } };
        expect(appProblems(trello, draft, { saved: { clave: null, token: null } })).toEqual({ 'inputs.token': { key: 'missing' }, 'inputs.tablero': { key: 'pickOne' }, 'inputs.lista': { key: 'pickOne' } });
    });

    it('un texto no puede quedar vacío ni nombrar un dato que no existe', () => {
        const draft = { ...appDraftOf(app(), null), inputs: { direccion: 'https://hooks.slack.com/services/T1/B1/abc' } };
        expect(appProblems(app(), { ...draft, texts: { mensaje: ' ' } }, {})).toEqual({ 'texts.mensaje': { key: 'required' } });
        expect(appProblems(app(), { ...draft, texts: { mensaje: '{{motivo}} {{pedido}} {{fecha.hoy}}' } }, {})).toEqual({ 'texts.mensaje': { key: 'unknownPlaceholder', values: { list: '{{pedido}}' } } });
        expect(appProblems(app(), { ...draft, texts: { mensaje: 'a'.repeat(1001) } }, {})).toEqual({ 'texts.mensaje': { key: 'tooLong', values: { max: 1000 } } });
    });

    it('en una columna solo se puede poner lo que su tipo admite', () => {
        const types = {
            title: { sources: ['name', 'field'] as const, field: null, asks: ['string', 'enum', 'date'] as const },
            number: { sources: ['field'] as const, field: 'number' as const, asks: ['number', 'integer'] as const },
        };
        const known = knownOfApp({ mode: 'fill', reads: true, start: [], types: types as never }, {
            columns: [
                { title: 'Name', type: 'title', usable: true, guess: { source: 'name', type: 'string', required: false } },
                { title: 'Cantidad', type: 'number', usable: true, guess: { source: 'field', type: 'integer', required: true } },
                { title: 'Archivos', type: 'files', usable: false, guess: null },
            ],
            rows: [['Ana', '4', '']],
            empty: null,
        });
        expect(known.map((c) => [c.title, c.sources, c.asks])).toEqual([
            ['Name', ['name', 'field'], ['string', 'enum', 'date']],
            ['Cantidad', ['field'], ['number', 'integer']],
            ['Archivos', [], []],
        ]);
        const filled = proposeFilled(known);
        expect(filled.map((c) => [c.title, c.type, c.source, c.field?.type ?? null])).toEqual([
            ['Name', 'title', 'name', null],
            ['Cantidad', 'number', 'field', 'integer'],
        ]);
        const notion = app({ key: 'notion', inputs: [], fields: [], texts: [], columns: { mode: 'fill', reads: true, start: [], types: types as never } });
        const payload = appPayload(notion, { ...appDraftOf(notion, null), filled });
        expect(payload).not.toHaveProperty('texts');
        expect(payload.columns).toMatchObject([
            { title: 'Name', type: 'title', source: 'name' },
            { title: 'Cantidad', type: 'number', source: 'field', field: { key: 'cantidad', type: 'integer' } },
        ]);
    });

    it('un dato nuevo entra al mensaje con su nombre; al quitarlo, sale también de ahí', () => {
        const slack = app();
        const draft = appDraftOf(slack, null);
        const more = addAsked(slack, draft, ' Teléfono de quien llama ');
        expect(more.fields.map((f) => [f.key, f.label])).toEqual([
            ['motivo', 'Qué necesita'],
            ['telefono_de_quien_llama', 'Teléfono de quien llama'],
        ]);
        expect(more.texts.mensaje).toBe('{{contacto.nombre}}: {{motivo}}\nTeléfono de quien llama: {{telefono_de_quien_llama}}');
        expect(appProblems(slack, more).fields).toBeUndefined();
        expect(dropAsked(more, 'telefono_de_quien_llama')).toEqual(draft);
        // En medio de una frase se quita el dato y la frase queda.
        expect(dropAsked({ ...draft, texts: { mensaje: 'Quiere {{ motivo }} hoy' } }, 'motivo')).toMatchObject({ fields: [], texts: { mensaje: 'Quiere hoy' } });
        // Dos veces el mismo nombre: cada uno con su nombre corto.
        expect(addAsked(slack, draft, 'Motivo').fields.map((f) => f.key)).toEqual(['motivo', 'motivo_2']);
    });

    it('elegir otra cosa de una lista deja sin elegir lo que dependía de ella', () => {
        const trello = app({ inputs: [input({ key: 'token', type: 'secret' }), input({ key: 'tablero', type: 'choice', secret: false }), input({ key: 'lista', type: 'choice', secret: false, after: 'tablero' })] });
        const draft = { ...appDraftOf(trello, null), inputs: { token: 'x', tablero: 'b1', lista: 'l1' }, labels: { tablero: 'Ventas', lista: 'Por hacer' } };
        const picked = pickOption(trello, draft, 'tablero', { value: 'b2', label: 'Obras', hint: null, with: null });
        expect(picked).toMatchObject({ inputs: { token: 'x', tablero: 'b2', lista: '' }, labels: { tablero: 'Obras' } });
        expect(picked.labels).not.toHaveProperty('lista');
        expect(pickOption(trello, draft, 'tablero', { value: 'b1', label: 'Ventas', hint: null, with: null })).toEqual(draft);
        // La etapa trae su embudo.
        const hubspot = app({ inputs: [input({ key: 'etapa', type: 'choice', secret: false }), input({ key: 'embudo', type: 'text', secret: false, optional: true, with: 'etapa' })] });
        expect(pickOption(hubspot, appDraftOf(hubspot, null), 'etapa', { value: '7', label: 'Nuevo', hint: null, with: { embudo: '0' } }).inputs).toEqual({ etapa: '7', embudo: '0' });
        // Sin elegir nada, lo que iba con ella tampoco.
        expect(pickOption(hubspot, { ...appDraftOf(hubspot, null), inputs: { etapa: '7', embudo: '0' } }, 'etapa', null).inputs).toEqual({ etapa: '', embudo: '' });
    });

    it('las columnas que se acaban de traer se asientan sobre lo elegido, letra por letra', () => {
        const table = {
            columns: [
                { title: 'Producto', type: null, usable: true, guess: 'name' as const },
                { title: 'Precio', type: null, usable: true, guess: 'say' as const },
                { title: 'Costo', type: null, usable: true, guess: 'private' as const },
            ],
            rows: [['Cemento', '32000', '27000']],
            empty: null,
        };
        const airtable = app({ key: 'airtable_buscar', fields: [], texts: [], columns: { mode: 'say', reads: true, start: [], types: {} } });
        const fresh = settleApp(airtable, appDraftOf(airtable, null), table, false);
        expect(fresh.said.map((c) => [c.title, c.search])).toEqual([
            ['Producto', true],
            ['Precio', false],
        ]);
        const old = { ...fresh, said: [...fresh.said, { title: 'precio', n: 1, of: 1, search: false }] };
        // La misma tabla: lo que no se ve se conserva para decirlo. Otra tabla: queda lo que también está en ella.
        expect(settleApp(airtable, old, table, false).said).toHaveLength(3);
        expect(settleApp(airtable, old, table, true).said.map((c) => c.title)).toEqual(['Producto', 'Precio']);
        expect(settleApp(airtable, old, { ...table, columns: [] }, true)).toEqual(old);
    });

    it('la que manda datos empieza con los de siempre', () => {
        const zapier = app({
            key: 'zapier',
            fields: [],
            texts: [],
            columns: {
                mode: 'send',
                reads: false,
                types: {},
                start: [
                    { title: 'nombre', source: 'name', field: null },
                    { title: 'solicitud', source: 'field', field: { label: 'Qué necesita', description: 'En una frase.', example: 'Quiere 20 unidades' } },
                ],
            },
        });
        const draft = appDraftOf(zapier, null);
        expect(draft.filled.map((c) => [c.title, c.source, c.field?.label ?? null, c.field?.example ?? null])).toEqual([
            ['nombre', 'name', null, null],
            ['solicitud', 'field', 'Qué necesita', 'Quiere 20 unidades'],
        ]);
    });
});

describe('a dónde lleva cada arreglo', () => {
    it('el botón abre el paso donde se arregla', () => {
        expect([fixStep('sheet'), fixStep('columns'), fixStep('retry'), fixStep('key'), fixStep('address'), fixStep('share'), fixStep('choose'), fixStep('text')]).toEqual([0, 1, 2, 0, 0, 0, 1, 1]);
        expect(fixStep('connect')).toBeNull();
        expect(fixStep(null)).toBeNull();
    });

    it('un error del hub se ve en su paso', () => {
        const slack = app();
        expect(['sheet', 'columns.2.field.label', 'name', 'done_template', 'values.motivo', 'tested', 'query'].map((p) => stepOfPath(p, null))).toEqual([0, 1, 2, 2, 2, 2, 2]);
        expect(['inputs.direccion', 'texts.mensaje', 'fields.0.label'].map((p) => stepOfPath(p, slack))).toEqual([0, 1, 1]);
        expect(stepOfPath('inputs.lista', app({ inputs: [input({ key: 'lista', type: 'choice' })] }))).toBe(1);
    });

    it('lo que pasó viene en palabras del hub', () => {
        const problem = { reason: 'tab', text: 'Ya no está la pestaña.', fix: 'sheet' as const };
        expect(troubleOf(new ApiError(422, 'sheets_tab', 'x', {}, { problem }))).toEqual(problem);
        expect(troubleOf(new ApiError(422, 'validation', 'x', { name: 'Falta' }, {}))).toBeNull();
        expect(troubleOf(new Error('x'))).toBeNull();
    });
});

describe('los botones de abajo', () => {
    const live = { status: 'active' as const, failing: false };
    const failing = { status: 'active' as const, failing: true };
    const draft = { status: 'draft' as const, failing: false };
    const foot = (current: Parameters<typeof footOf>[0]['current'], step: 0 | 1 | 2, more: { changed?: boolean; ready?: boolean } = {}) => footOf({ current, step, changed: more.changed ?? current === null, ready: more.ready ?? false });

    it('una nueva se arma paso a paso y se activa cuando la prueba salió bien; sin probar se puede guardar', () => {
        expect(foot(null, 0)).toEqual({ primary: 'next', reason: null, secondary: null });
        expect(foot(null, 1)).toEqual({ primary: 'next', reason: null, secondary: null });
        expect(foot(null, 2)).toEqual({ primary: 'activate', reason: 'untested', secondary: 'draft' });
        expect(foot(null, 2, { ready: true })).toEqual({ primary: 'activate', reason: null, secondary: 'draft' });
    });

    it('una encendida se guarda; si cambió lo que hace, primero se prueba para que no se apague', () => {
        expect(foot(live, 0)).toEqual({ primary: 'save', reason: 'same', secondary: 'next' });
        expect(foot(live, 1, { changed: true, ready: true })).toEqual({ primary: 'save', reason: null, secondary: 'next' });
        expect(foot(live, 1, { changed: true })).toEqual({ primary: 'test', reason: null, secondary: 'draft' });
        expect(foot(live, 2, { changed: true })).toEqual({ primary: 'save', reason: 'untested', secondary: 'draft' });
    });

    it('una apagada se activa desde donde esté si ya se probó así', () => {
        expect(foot(draft, 0, { ready: true })).toEqual({ primary: 'activate', reason: null, secondary: 'next' });
        expect(foot(draft, 0)).toEqual({ primary: 'test', reason: null, secondary: null });
        expect(foot(draft, 2)).toEqual({ primary: 'activate', reason: 'untested', secondary: null });
        expect(foot(draft, 1, { changed: true, ready: true })).toEqual({ primary: 'activate', reason: null, secondary: 'draft' });
        expect(foot(draft, 0, { changed: true })).toEqual({ primary: 'test', reason: null, secondary: 'draft' });
    });

    it('una que estaba fallando vuelve cuando la prueba de ahora sale bien', () => {
        expect(foot(failing, 1)).toEqual({ primary: 'test', reason: null, secondary: null });
        expect(foot(failing, 2)).toEqual({ primary: 'resume', reason: 'failing', secondary: null });
        expect(foot(failing, 2, { ready: true })).toEqual({ primary: 'resume', reason: null, secondary: null });
        expect(foot(failing, 1, { changed: true, ready: true })).toEqual({ primary: 'resume', reason: null, secondary: null });
        expect(foot(failing, 2, { changed: true })).toEqual({ primary: 'resume', reason: 'failing', secondary: 'draft' });
    });
});
