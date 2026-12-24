import { isApiError } from '@/lib/api';
import { ACTION_LIMITS, type AgentAction, CHAT_VARIABLES, FIELD_TYPES, type FieldType, parseOptions, placeholdersIn, slugKey, uniqueKey } from '../actions';
import {
    appDetail,
    type AppColumns,
    type AppDraft,
    type AppGroup,
    type AppInput,
    type AppOption,
    type AppTable,
    type AskedDraft,
    type AskedField,
    type FilledColumn,
    type Fix,
    type GalleryApp,
    type KnownColumn,
    type Problem,
    type Problems,
    type SaidColumn,
    type SheetDraft,
    type SheetTable,
    type SheetUse,
    sheetDetail,
    type Source,
    SOURCES,
    type Trouble,
    type WizardStep,
} from './types';

/*
 * Lo que piensan las pantallas de «Nueva acción» (0.90.0, docs/diseno/conexiones-abiertas.md §2.3, §2.4 y §3), sin pantalla: qué se propone, qué
 * falta y qué se manda. Lo mismo lo vuelve a revisar el hub (`SheetDraft`, `AppDraft`, `AppInputs`, `AskedField`); aquí se avisa antes, en su sitio.
 */

export const GALLERY_LIMITS = {
    /** Por cuántas columnas busca en una hoja. */
    search: 3,
    sheetColumns: 30,
    appColumns: 20,
    columnTitle: 80,
} as const;

/** Los nombres cortos que ya significan otra cosa en un texto con datos. */
const RESERVED = ['contacto', 'conversacion', 'respuesta', 'otro_igual'];

/** El código que la app pone en cada fila, como se nombra en el mensaje de «hecho». */
export const CODE_NAME = 'respuesta.Código';

/* ---- La lista ---- */

export type CardGroup = AppGroup | 'more';
/** Las que no son un archivo de la galería. */
export type OwnCard = SheetUse | 'mcp' | 'own';

export interface GalleryCard {
    key: string;
    group: CardGroup;
    name: string;
    does: string;
    /** Otras palabras con las que alguien la buscaría. */
    words: string;
    app: GalleryApp | null;
}

/**
 * Las hojas primero, las apps en su orden y, al final, las dos que sirven para lo que no está. `sheets`: la plataforma ya puede conectar cuentas
 * de Google; sin eso, las dos de hojas llevarían a una pantalla donde no hay nada que hacer.
 */
export function galleryCards(apps: readonly GalleryApp[], text: (key: OwnCard) => { name: string; does: string; words: string }, sheets = true): GalleryCard[] {
    const own = (key: OwnCard, group: CardGroup): GalleryCard => ({ key, group, app: null, ...text(key) });
    return [
        ...(sheets ? [own('sheet_lookup', 'tables'), own('sheet_append', 'tables')] : []),
        ...apps.map((a) => ({ key: a.key, group: a.group, name: a.name, does: a.does, words: [a.app, ...a.search].join(' '), app: a })),
        own('mcp', 'more'),
        own('own', 'more'),
    ];
}

/** Sin tildes ni mayúsculas, para comparar. */
const plain = (text: string): string => text.normalize('NFD').replace(/\p{Mn}/gu, '').toLowerCase();

/** Las que tienen todas las palabras que se escribieron. */
export function filterCards(cards: readonly GalleryCard[], query: string, group: 'all' | CardGroup): GalleryCard[] {
    const words = plain(query).split(/\s+/).filter(Boolean);
    return cards.filter((c) => {
        const about = plain(`${c.name} ${c.does} ${c.words}`);
        return (group === 'all' || c.group === group) && words.every((w) => about.includes(w));
    });
}

/* ---- Las columnas que ya existen ---- */

/** Un título como lo compara el hub: sin tildes, mayúsculas ni signos. */
const plainTitle = (title: string): string =>
    plain(title)
        .replace(/[^a-z0-9%$#+]+/g, ' ')
        .trim();

type Placed = Pick<KnownColumn, 'title' | 'n' | 'of'>;

const same = (a: Placed, b: Placed): boolean => a.n === b.n && a.of === b.of && plainTitle(a.title) === plainTitle(b.title);

const cellOf = (cells: SheetTable['rows'][number]['cells'], index: number): string => (cells as Record<number, string | undefined>)[index] ?? '';

/** Las columnas de la hoja que tienen título. */
export function knownOfTable(table: SheetTable): KnownColumn[] {
    return table.columns
        .filter((c) => c.title !== '')
        .map((c) => ({
            title: c.title,
            n: c.n,
            of: c.of,
            letter: c.letter,
            example: table.rows.map((r) => cellOf(r.cells, c.index)).find((v) => v !== '') ?? '',
            say: c.lookup,
            fill: c.append,
            type: null,
            sources: SOURCES,
            asks: FIELD_TYPES,
        }));
}

/** Las de la tabla de otra app. De las que no se pueden leer (archivos, por ejemplo) no se dice nada; las que no se pueden llenar salen, sin qué ponerles. */
export function knownOfApp(columns: AppColumns, table: AppTable): KnownColumn[] {
    const say = columns.mode === 'say';
    return table.columns.flatMap((c, i) => {
        if (say && !c.usable) return [];
        const rule = c.usable && !say ? (columns.types[c.type ?? ''] ?? columns.types['*']) : undefined;
        const guess = c.guess !== null && typeof c.guess === 'object' ? c.guess : null;
        return [
            {
                title: c.title,
                n: 1,
                of: 1,
                letter: null,
                example: table.rows.map((r) => r[i] ?? '').find((v) => v !== '') ?? '',
                say: typeof c.guess === 'string' ? c.guess : null,
                fill: guess ?? { source: null, type: rule?.field ?? 'string', required: true },
                type: c.type,
                sources: rule?.sources ?? [],
                asks: rule?.asks ?? [],
            },
        ];
    });
}

/** Lo elegido que sigue ahí y lo que ya no está. En una app el nombre tiene que ser igual letra por letra: así va en la llamada. */
export function split<T extends Placed>(chosen: readonly T[], known: readonly KnownColumn[], exact = false): { kept: T[]; gone: T[] } {
    const there = (c: T) => known.some((k) => (exact ? k.title === c.title : same(k, c)));
    return { kept: chosen.filter(there), gone: chosen.filter((c) => !there(c)) };
}

/** En el orden de la hoja; las que no están en ella, al final. */
function inOrder<T extends Placed>(list: readonly T[], known: readonly KnownColumn[]): T[] {
    const at = (c: T) => {
        const i = known.findIndex((k) => same(k, c));
        return i === -1 ? known.length : i;
    };
    return [...list].sort((a, b) => at(a) - at(b));
}

/* ---- Qué puede decir ---- */

const saidOf = (c: KnownColumn, search: boolean): SaidColumn => ({ title: c.title, n: c.n, of: c.of, search });

/** Busca por el nombre y la referencia, y dice lo que se sabe que es para el público: lo demás lo marca la persona. */
export function proposeSaid(known: readonly KnownColumn[], maxSearch: number): SaidColumn[] {
    const by = [known.find((c) => c.say === 'name'), known.find((c) => c.say === 'code')].filter((c) => c !== undefined).slice(0, maxSearch);
    return known.filter((c) => c.say !== null && c.say !== 'private').map((c) => saidOf(c, by.includes(c)));
}

/** La dice o ya no. Por la que busca siempre se dice: el cliente la nombró. */
export function toggleSay(said: readonly SaidColumn[], column: KnownColumn, known: readonly KnownColumn[]): SaidColumn[] {
    const now = said.find((c) => same(c, column));
    if (now) return now.search ? [...said] : said.filter((c) => c !== now);
    return inOrder([...said, saidOf(column, false)], known);
}

/** Busca por ella o ya no. Donde se busca por una sola, elegir otra la cambia. */
export function toggleSearch(said: readonly SaidColumn[], column: KnownColumn, known: readonly KnownColumn[], max: number): SaidColumn[] {
    const now = said.find((c) => same(c, column));
    if (now?.search) return said.map((c) => (c === now ? { ...c, search: false } : c));
    const others = max === 1 ? said.map((c) => ({ ...c, search: false })) : [...said];
    if (others.filter((c) => c.search).length >= max) return [...said];
    return inOrder([...others.filter((c) => !same(c, column)), saidOf(column, true)], known);
}

/** La que ya no está pasa a ser otra, con lo que se había decidido para ella. */
export function replaceColumn(said: readonly SaidColumn[], gone: SaidColumn, to: KnownColumn): SaidColumn[] {
    const there = said.some((c) => same(c, to));
    return said.flatMap((c) => {
        if (c === gone) return there ? [] : [{ ...saidOf(to, c.search) }];
        return [same(c, to) && gone.search ? { ...c, search: true } : c];
    });
}

/* ---- Qué se anota ---- */

/** Los datos que pregunta el agente, en su orden. */
export const askedList = (filled: readonly FilledColumn[]): AskedDraft[] => filled.flatMap((c) => (c.field ? [c.field] : []));

const nextId = (list: readonly FilledColumn[]): number => list.reduce((max, c) => Math.max(max, c.id), 0) + 1;

function keyOf(title: string, taken: readonly string[]): string {
    const key = slugKey(title);
    return uniqueKey(RESERVED.includes(key) ? '' : key, taken);
}

/** Un valor de la primera fila que sirve de ejemplo para ese tipo de dato. */
function exampleFor(type: FieldType, cell: string): string {
    const value = cell.trim().slice(0, 120);
    if (type === 'string') return value;
    if (type === 'integer' || type === 'number') return /^\d{1,9}$/.test(value) ? value : '';
    return '';
}

function askedFrom(list: readonly FilledColumn[], column: KnownColumn): AskedDraft {
    const type = column.asks.includes(column.fill.type) ? column.fill.type : (column.asks[0] ?? 'string');
    return {
        key: keyOf(
            column.title,
            askedList(list).map((f) => f.key),
        ),
        label: column.title.trim().slice(0, ACTION_LIMITS.fieldLabel),
        type,
        required: column.fill.source === null || column.fill.required,
        description: '',
        options: '',
        from_customer: false,
        example: exampleFor(type, column.example),
    };
}

function filledFrom(list: readonly FilledColumn[], column: KnownColumn, source: Source): FilledColumn {
    return { id: nextId(list), title: column.title, n: column.n, of: column.of, type: column.type, source, field: source === 'field' ? askedFrom(list, column) : null };
}

/** Lo que pone la app sola y lo que pregunta el agente. Lo que llena el negocio después (el estado, por ejemplo) queda por fuera. */
export function proposeFilled(known: readonly KnownColumn[]): FilledColumn[] {
    const out: FilledColumn[] = [];
    for (const c of known) {
        const source = c.fill.source;
        if (source === null || !c.sources.includes(source)) continue;
        if (source === 'code' && out.some((x) => x.source === 'code')) continue;
        if (source === 'field' && askedList(out).length >= ACTION_LIMITS.fields) continue;
        out.push(filledFrom(out, c, source));
    }
    return out;
}

/** Qué va en esa columna; `null`, nada: la llena el negocio. */
export function changeSource(filled: readonly FilledColumn[], column: KnownColumn, source: Source | null, known: readonly KnownColumn[]): FilledColumn[] {
    const now = filled.find((c) => same(c, column));
    if (now !== undefined && now.source === source) return [...filled];
    const rest = filled.filter((c) => c !== now && !(source === 'code' && c.source === 'code'));
    if (source === null) return rest;
    return inOrder([...rest, { ...filledFrom(rest, column, source), ...(now ? { id: now.id } : {}) }], known);
}

/** La que ya no está pasa a ser otra: con el mismo dato, si en la nueva cabe. */
export function moveColumn(filled: readonly FilledColumn[], gone: FilledColumn, to: KnownColumn, known: readonly KnownColumn[]): FilledColumn[] {
    const rest = filled.filter((c) => c !== gone && !same(c, to));
    const source = to.sources.includes(gone.source) ? gone.source : (to.sources[0] ?? null);
    if (source === null) return rest;
    const moved = filledFrom(rest, to, source);
    const field = moved.field && gone.field && to.asks.includes(gone.field.type) ? { ...gone.field } : moved.field;
    return inOrder([...rest, { ...moved, id: gone.id, field }], known);
}

/* ---- Columnas que se escriben: una pestaña vacía o los datos que van a otra app ---- */

export function freeColumn(list: readonly FilledColumn[], title: string): FilledColumn {
    return { id: nextId(list), title, n: 1, of: 1, type: null, source: 'field', field: askedFree(list, title) };
}

function askedFree(list: readonly FilledColumn[], title: string): AskedDraft {
    return {
        key: keyOf(
            title,
            askedList(list).map((f) => f.key),
        ),
        label: title.trim().slice(0, ACTION_LIMITS.fieldLabel),
        type: 'string',
        required: true,
        description: '',
        options: '',
        from_customer: false,
        example: '',
    };
}

/** Otro título: el dato lo sigue mientras nadie le haya puesto su propio nombre. */
export function renameFree(filled: readonly FilledColumn[], id: number, title: string): FilledColumn[] {
    return filled.map((c) => {
        if (c.id !== id) return c;
        if (c.field === null || c.field.label !== c.title.trim().slice(0, ACTION_LIMITS.fieldLabel)) return { ...c, title };
        const named = askedFree(
            filled.filter((x) => x.id !== id),
            title,
        );
        return { ...c, title, field: { ...c.field, key: named.key, label: named.label } };
    });
}

export function changeFree(filled: readonly FilledColumn[], id: number, source: Source): FilledColumn[] {
    const others = filled.filter((c) => c.id !== id);
    return filled
        .filter((c) => c.id === id || !(source === 'code' && c.source === 'code'))
        .map((c) => (c.id !== id || c.source === source ? c : { ...c, source, field: source === 'field' ? askedFree(others, c.title) : null }));
}

export const changeAsked = (filled: readonly FilledColumn[], id: number, patch: Partial<AskedDraft>): FilledColumn[] =>
    filled.map((c) => (c.id === id && c.field ? { ...c, field: { ...c.field, ...patch } } : c));

/** Con qué empezar en una pestaña vacía. */
export const STARTS = ['orders', 'bookings', 'complaints', 'leads'] as const;
export type Start = (typeof STARTS)[number];

interface StartColumn {
    /** `actionGallery.start.columns.<word>` */
    word: string;
    source: Source;
    type?: FieldType;
    optional?: boolean;
    from_customer?: boolean;
}

export const START_COLUMNS: Record<Start, readonly StartColumn[]> = {
    orders: [
        { word: 'date', source: 'date' },
        { word: 'customer', source: 'name' },
        { word: 'phone', source: 'phone' },
        { word: 'product', source: 'field' },
        { word: 'quantity', source: 'field', type: 'integer' },
        { word: 'address', source: 'field', optional: true },
        { word: 'chat', source: 'chat' },
    ],
    bookings: [
        { word: 'savedOn', source: 'date' },
        { word: 'customer', source: 'name' },
        { word: 'phone', source: 'phone' },
        { word: 'day', source: 'field', type: 'date' },
        { word: 'time', source: 'field' },
        { word: 'people', source: 'field', type: 'integer', optional: true },
        { word: 'chat', source: 'chat' },
    ],
    complaints: [
        { word: 'date', source: 'date' },
        { word: 'customer', source: 'name' },
        { word: 'phone', source: 'phone' },
        { word: 'whatHappened', source: 'field' },
        { word: 'order', source: 'field', optional: true, from_customer: true },
        { word: 'chat', source: 'chat' },
    ],
    leads: [
        { word: 'date', source: 'date' },
        { word: 'name', source: 'name' },
        { word: 'phone', source: 'phone' },
        { word: 'interest', source: 'field' },
        { word: 'city', source: 'field', optional: true },
        { word: 'chat', source: 'chat' },
    ],
};

export function startColumns(start: Start, text: (word: string) => string): FilledColumn[] {
    const out: FilledColumn[] = [];
    for (const c of START_COLUMNS[start]) {
        const column = freeColumn(out, text(c.word));
        const field = c.source === 'field' && column.field ? { ...column.field, type: c.type ?? 'string', required: c.optional !== true, from_customer: c.from_customer === true } : null;
        out.push({ ...column, source: c.source, field });
    }
    return out;
}

/* ---- Probar ---- */

const pad = (n: number): string => String(n).padStart(2, '0');

/** Con qué se prueba ese dato. Uno opcional sin ejemplo se queda vacío: así también tiene que servir. */
export function sampleOf(field: AskedDraft, now = new Date()): string {
    if (field.example.trim() !== '') return field.example;
    if (!field.required) return '';
    switch (field.type) {
        case 'integer':
        case 'number':
            return '2';
        case 'boolean':
            return 'true';
        case 'enum':
            return parseOptions(field.options)[0] ?? '';
        case 'date': {
            const next = new Date(now);
            next.setDate(next.getDate() + 1);
            return `${String(next.getFullYear())}-${pad(next.getMonth() + 1)}-${pad(next.getDate())}`;
        }
        default:
            return '';
    }
}

/**
 * Por cuál de las que busca se nombra una fila: la del nombre y, si no se reconoce, la primera que no sea una referencia («V-101» no le dice nada
 * a un cliente). Es la regla de `SheetGuess::naming`. Devuelve su lugar entre las que puede decir.
 */
export function namedBy(said: readonly SaidColumn[], known: readonly KnownColumn[]): number {
    const searched = said.flatMap((c, i) => (c.search ? [{ i, say: known.find((k) => same(k, c))?.say }] : []));
    return (searched.find((c) => c.say === 'name') ?? searched.find((c) => c.say !== 'code') ?? searched[0])?.i ?? 0;
}

/** Una fila como la cuenta el agente: por lo que se llama y, después, cada dato con su título. Lo que está vacío no se dice. */
export function saidRow(titles: readonly string[], cells: readonly string[], by: number): { name: string; facts: { title: string; value: string }[] } {
    const at = (cells[by] ?? '') === '' ? cells.findIndex((c) => c !== '') : by;
    return {
        name: cells[at] ?? '',
        facts: titles.flatMap((title, i) => (i === at || (cells[i] ?? '') === '' ? [] : [{ title, value: cells[i] ?? '' }])),
    };
}

/* ---- La acción de una hoja ---- */

export function newSheetDraft(type: SheetUse, text: { name: string; when: string; done: string }): SheetDraft {
    return { type, sheet: null, row: null, header: 0, said: [], filled: [], name: text.name, when: text.when, confirm: '', done: text.done };
}

const askedDraft = (f: AskedField, example = ''): AskedDraft => ({
    key: f.key,
    label: f.label,
    type: f.type,
    required: f.required,
    description: f.description ?? '',
    options: (f.options ?? []).join(', '),
    from_customer: f.from_customer,
    example,
});

export function sheetDraftOf(action: AgentAction): SheetDraft {
    const detail = sheetDetail(action);
    const { file_id, file_name, tab_id, tab_name } = detail.sheet ?? { file_id: '', file_name: '', tab_id: 0, tab_name: '' };
    const lookup = action.type === 'sheet_lookup';
    return {
        type: lookup ? 'sheet_lookup' : 'sheet_append',
        sheet: detail.sheet === null ? null : { file_id, file_name, tab_id, tab_name },
        row: null,
        header: detail.header_row ?? 0,
        said: lookup ? detail.columns.map((c) => ({ title: c.title, n: c.n, of: c.of, search: c.search === true })) : [],
        filled: lookup ? [] : detail.columns.map((c, i) => ({ id: i + 1, title: c.title, n: c.n, of: c.of, type: null, source: c.source ?? 'field', field: c.field ? askedDraft(c.field) : null })),
        name: action.name,
        when: action.when,
        confirm: action.confirm_template ?? '',
        done: action.done_template ?? '',
    };
}

/** Un dato como lo recibe el hub. */
const askedPayload = (f: AskedDraft): AskedField => ({
    key: f.key,
    label: f.label.trim(),
    type: f.type,
    required: f.required,
    description: f.description.trim() || null,
    options: f.type === 'enum' ? parseOptions(f.options) : [],
    from_customer: f.type !== 'boolean' && f.from_customer,
});

const written = (text: string): string | null => (text.trim() === '' ? null : text.trim());

/** Lo que se prueba y se guarda (`agent/sheet-actions`). */
export function sheetPayload(draft: SheetDraft): Record<string, unknown> {
    const base = { type: draft.type, name: draft.name.trim(), when: draft.when.trim(), sheet: draft.sheet, header_row: draft.header };
    if (draft.type === 'sheet_lookup') return { ...base, columns: draft.said.map(({ title, n, of, search }) => ({ title, n, of, search })) };
    return {
        ...base,
        columns: draft.filled.map((c) => ({ title: c.title.trim(), n: c.n, of: c.of, source: c.source, ...(c.field ? { field: askedPayload(c.field) } : {}) })),
        confirm_template: written(draft.confirm),
        done_template: written(draft.done),
    };
}

/** ¿Cambió algo la persona? La fila de los títulos la encontramos al leer la hoja: solo cuenta si la eligió ella. */
export function sheetChanged(draft: SheetDraft, before: SheetDraft): boolean {
    const given = (d: SheetDraft) => JSON.stringify({ ...sheetPayload(d), header_row: d.row });
    return given(draft) !== given(before);
}

/** Lo que obliga a probarla otra vez si cambia (la huella que lleva el hub): la hoja, las columnas y la forma de cada dato. */
export function sheetPrint(draft: SheetDraft): string {
    return JSON.stringify([
        draft.type,
        draft.sheet?.file_id,
        draft.sheet?.tab_id,
        draft.said.map((c) => [c.title, c.n, c.of, c.search]),
        draft.filled.map((c) => [c.title.trim(), c.n, c.of, c.source, ...shapeOf(c.field)]),
    ]);
}

const shapeOf = (f: AskedDraft | null): unknown[] => (f === null ? [] : [f.key, f.type, f.type === 'enum' ? parseOptions(f.options) : []]);

/**
 * La hoja que se acaba de leer, sobre lo que ya se había elegido. Al cambiar de hoja se conserva lo que también está en la nueva; al leer la misma,
 * además lo que ya no está, para decirlo y cambiarlo por otra. Si no queda nada de lo elegido, se propone de nuevo.
 */
export function settle(draft: SheetDraft, table: SheetTable, changed: boolean): SheetDraft {
    const known = knownOfTable(table);
    const next = { ...draft, header: table.header_row };
    // Una pestaña vacía: lo que se escribió para ella se queda, y lo de otra hoja no le sirve a nadie.
    if (table.empty) return changed ? { ...next, said: [], filled: [] } : next;
    if (draft.type === 'sheet_lookup') {
        const { kept } = split(draft.said, known);
        return { ...next, said: kept.length === 0 ? proposeSaid(known, GALLERY_LIMITS.search) : changed ? kept : draft.said };
    }
    const { kept } = split(draft.filled, known);
    return { ...next, filled: kept.length === 0 ? proposeFilled(known) : changed ? kept : draft.filled };
}

/* ---- Qué falta ---- */

const add = (out: Problems, path: string, problem: Problem | null) => {
    if (problem !== null && !(path in out)) out[path] = problem;
};

function lengthProblem(text: string, max: number, required = false): Problem | null {
    if (required && text.trim() === '') return { key: 'required' };
    return text.trim().length > max ? { key: 'tooLong', values: { max } } : null;
}

const listOf = (titles: readonly string[]): string => titles.map((x) => `«${x}»`).join(', ');

function unknownProblem(text: string, known: readonly string[]): Problem | null {
    const unknown = placeholdersIn(text).filter((name) => !known.includes(name));
    return unknown.length === 0 ? null : { key: 'unknownPlaceholder', values: { list: unknown.map((n) => `{{${n}}}`).join(', ') } };
}

/** El nombre, cuándo se usa y lo que lee el cliente: igual en todas. */
function wordProblems(out: Problems, draft: Pick<SheetDraft, 'name' | 'when' | 'confirm' | 'done'>, known: readonly string[], answers: readonly string[]): void {
    add(out, 'name', lengthProblem(draft.name, ACTION_LIMITS.name, true));
    add(out, 'when', lengthProblem(draft.when, ACTION_LIMITS.when, true));
    add(out, 'confirm_template', lengthProblem(draft.confirm, ACTION_LIMITS.confirm) ?? unknownProblem(draft.confirm, known));
    add(out, 'done_template', lengthProblem(draft.done, ACTION_LIMITS.done) ?? unknownProblem(draft.done, [...known, ...answers]));
}

function askedProblems(out: Problems, field: AskedDraft, at: string): void {
    add(out, `${at}.label`, lengthProblem(field.label, ACTION_LIMITS.fieldLabel));
    add(out, `${at}.description`, lengthProblem(field.description, ACTION_LIMITS.fieldDescription));
    if (field.type !== 'enum') return;
    const options = parseOptions(field.options);
    if (options.length === 0) add(out, `${at}.options`, { key: 'optionsRequired' });
    else if (options.length > ACTION_LIMITS.options) add(out, `${at}.options`, { key: 'tooManyOptions', values: { max: ACTION_LIMITS.options } });
    else if (options.some((o) => o.length > ACTION_LIMITS.optionLength)) add(out, `${at}.options`, { key: 'tooLong', values: { max: ACTION_LIMITS.optionLength } });
}

/** Lo que va en cada columna: al menos una con algo, sin nombres repetidos y no más preguntas de las que aguanta una persona. */
function filledProblems(out: Problems, filled: readonly FilledColumn[], max: number, exact: boolean): void {
    if (filled.every((c) => c.source === 'code')) add(out, 'columns', { key: 'pickColumns' });
    if (askedList(filled).length > ACTION_LIMITS.fields) add(out, 'columns', { key: 'tooManyAsked', values: { max: ACTION_LIMITS.fields } });
    if (filled.length > max) add(out, 'columns', { key: 'tooManyColumns', values: { max } });
    const seen = new Set<string>();
    filled.forEach((c, i) => {
        const at = `columns.${String(i)}`;
        const title = `${exact ? c.title.trim() : plainTitle(c.title)}#${String(c.n)}`;
        add(out, `${at}.title`, lengthProblem(c.title, GALLERY_LIMITS.columnTitle, true) ?? (seen.has(title) ? { key: 'repeated' } : null));
        if (exact && /[{}\\]/.test(c.title)) add(out, `${at}.title`, { key: 'badSign' });
        seen.add(title);
        if (c.field) askedProblems(out, c.field, `${at}.field`);
    });
}

/** Lo que impide seguir o guardar, por dónde se arregla. Sin la hoja leída (`null`) no se sabe si las columnas siguen ahí. */
export function sheetProblems(draft: SheetDraft, table: SheetTable | null, variables: readonly string[] = CHAT_VARIABLES): Problems {
    const out: Problems = {};
    const lookup = draft.type === 'sheet_lookup';
    if (draft.sheet === null) add(out, 'sheet', { key: 'pickSheet' });
    else if (lookup && table?.empty) add(out, 'sheet', { key: 'emptySheet' });
    const gone = table === null || table.empty ? [] : split<Placed>(lookup ? draft.said : draft.filled, knownOfTable(table)).gone;
    if (gone.length > 0) add(out, 'columns', { key: 'gone', values: { list: listOf(gone.map((c) => c.title)) } });
    if (lookup) {
        const by = draft.said.filter((c) => c.search).length;
        if (by === 0) add(out, 'columns', { key: 'pickSearch' });
        if (by > GALLERY_LIMITS.search) add(out, 'columns', { key: 'tooManySearch', values: { max: GALLERY_LIMITS.search } });
        if (draft.said.length > GALLERY_LIMITS.sheetColumns) add(out, 'columns', { key: 'tooManyColumns', values: { max: GALLERY_LIMITS.sheetColumns } });
    } else {
        filledProblems(out, draft.filled, GALLERY_LIMITS.sheetColumns, false);
    }
    const keys = askedList(draft.filled).map((f) => f.key);
    wordProblems(out, draft, [...keys, ...variables], [CODE_NAME]);
    return out;
}

/* ---- Una app de la lista ---- */

/** ¿Se guarda cifrado y no vuelve a salir? */
export const isSecret = (input: AppInput): boolean => input.type === 'secret' || input.secret;

/** Sin lo que se cuela al copiar: espacios, comillas o los `< >` de un ejemplo. */
export function cleanPaste(text: string): string {
    return text.replace(/^[\s"'“”«»<]+|[\s"'“”«»>]+$/gu, '');
}

/** La dirección como la lee el hub: pegada sin `https://`, se le pone. */
function addressOf(value: string): URL | null {
    try {
        const url = new URL(value.includes('://') ? value : `https://${value}`);
        return url.hostname.includes('.') && url.username === '' && url.password === '' && !/[\s{}[\]]/.test(value) ? url : null;
    } catch {
        return null;
    }
}

/** Qué tiene de malo lo que se pegó, con las palabras de esa app si las hay. `saved`: ya hay una guardada, y en blanco es esa. */
export function inputProblem(input: AppInput, given: string, saved: boolean): Problem | null {
    const value = cleanPaste(given);
    if (value === '') return input.optional || saved ? null : { key: input.type === 'choice' ? 'pickOne' : 'missing' };
    if (value.length > input.max) return { key: 'tooLong', values: { max: input.max } };
    const full = input.type === 'address' && !value.includes('://') ? `https://${value}` : value;
    if (input.pattern !== null && !new RegExp(input.pattern).test(full)) return input.wrong === null ? { key: 'address' } : { text: input.wrong };
    if (input.type === 'address') {
        if (/^http:\/\//i.test(value)) return { key: 'https' };
        return addressOf(value)?.protocol === 'https:' ? null : { key: 'address' };
    }
    if (input.type === 'secret') return /[\s"'<>]/.test(value) ? { key: 'secretSpaces' } : null;
    return input.type === 'choice' && !/^[A-Za-z0-9_-]{1,64}$/.test(value) ? { key: 'pickOne' } : null;
}

/** De qué otro lugar es la dirección, si no es de donde suele estar esa app. */
export function otherHost(input: AppInput, given: string): string | null {
    const host = input.host === null ? null : (addressOf(cleanPaste(given))?.hostname.toLowerCase() ?? null);
    return host === null || host === input.host || host.endsWith(`.${input.host ?? ''}`) ? null : host;
}

export function appDraftOf(app: GalleryApp, action: AgentAction | null): AppDraft {
    const setup = action === null ? null : appDetail(action).setup;
    const examples = new Map(app.fields.map((f) => [f.key, f.example]));
    const columns = setup?.columns ?? [];
    const filling = app.columns !== null && app.columns.mode !== 'say';
    const labels = Object.entries(setup?.inputs ?? {}).flatMap(([key, kept]) => (kept.label === null ? [] : [[key, kept.label] as const]));
    return {
        template: app.key,
        inputs: Object.fromEntries(app.inputs.map((i) => [i.key, isSecret(i) ? '' : setup === null ? (i.default ?? '') : (setup.inputs[i.key]?.value ?? '')])),
        labels: Object.fromEntries(labels),
        forget: [],
        fields: filling ? [] : (action?.fields ?? app.fields).map((f) => askedDraft({ ...f, options: f.options ?? [] }, examples.get(f.key) ?? '')),
        texts: Object.fromEntries(app.texts.map((x) => [x.key, setup === null ? x.default : (setup.texts[x.key] ?? '')])),
        said: filling ? [] : columns.map((c) => ({ title: c.title, n: 1, of: 1, search: c.search === true })),
        filled: !filling
            ? []
            : setup === null
              ? startOf(app)
              : columns.map((c, i) => ({ id: i + 1, title: c.title, n: 1, of: 1, type: c.type ?? null, source: c.source ?? 'field', field: c.field ? askedDraft(c.field) : null })),
        name: action?.name ?? app.name,
        when: action?.when ?? app.when,
        confirm: action?.confirm_template ?? '',
        done: action === null ? (app.done ?? '') : (action.done_template ?? ''),
    };
}

/** Los datos con los que empieza una que se los manda a otra app. */
function startOf(app: GalleryApp): FilledColumn[] {
    const out: FilledColumn[] = [];
    for (const c of app.columns?.mode === 'send' ? app.columns.start : []) {
        const column = freeColumn(out, c.title);
        const about = c.field;
        const field = c.source === 'field' && column.field ? { ...column.field, label: about?.label ?? column.field.label, description: about?.description ?? '', example: about?.example ?? '' } : null;
        out.push({ ...column, source: c.source, field });
    }
    return out;
}

/** Un dato más que pregunta el agente. Entra al mensaje más largo con su nombre, para que llegue y no haya que saber cómo se escribe. */
export function addAsked(app: GalleryApp, draft: AppDraft, label: string): AppDraft {
    const name = label.trim().slice(0, ACTION_LIMITS.fieldLabel);
    const field: AskedDraft = {
        key: keyOf(
            name,
            draft.fields.map((f) => f.key),
        ),
        label: name,
        type: 'string',
        required: true,
        description: '',
        options: '',
        from_customer: false,
        example: '',
    };
    const text = app.texts.reduce<GalleryApp['texts'][number] | null>((best, x) => (best === null || x.lines > best.lines ? x : best), null);
    const now = text === null ? '' : (draft.texts[text.key] ?? '').trimEnd();
    const texts = text === null ? draft.texts : { ...draft.texts, [text.key]: `${now}${now === '' ? '' : text.lines > 1 ? '\n' : ' · '}${name}: {{${field.key}}}` };
    return { ...draft, fields: [...draft.fields, field], texts };
}

/** Un dato menos: sale también de los mensajes, con su renglón si iba solo. */
export function dropAsked(draft: AppDraft, key: string): AppDraft {
    const mark = new RegExp(`\\{\\{\\s*${key}\\s*\\}\\}`, 'g');
    const label = draft.fields.find((f) => f.key === key)?.label ?? '';
    const without = (text: string) =>
        text
            .split('\n')
            .flatMap((line) => {
                if (!placeholdersIn(line).includes(key)) return [line];
                const rest = line.replace(mark, '').replace(/ {2,}/g, ' ').trim();
                return rest === '' || rest === `${label}:` ? [] : [rest];
            })
            .join('\n');
    return { ...draft, fields: draft.fields.filter((f) => f.key !== key), texts: Object.fromEntries(Object.entries(draft.texts).map(([k, text]) => [k, without(text)])) };
}

/** Lo que se elige de una lista trae lo que va con ello (el embudo de una etapa) y deja sin elegir lo que dependía de lo de antes. */
export function pickOption(app: GalleryApp, draft: AppDraft, key: string, option: AppOption | null): AppDraft {
    if (option !== null && option.value === draft.inputs[key]) return draft;
    const inputs = { ...draft.inputs, [key]: option?.value ?? '' };
    const undone = new Set([key]);
    for (const other of app.inputs) {
        if (other.with === key) inputs[other.key] = option?.with?.[other.key] ?? '';
        if (other.after === key) {
            inputs[other.key] = '';
            undone.add(other.key);
        }
    }
    const labels = Object.fromEntries(Object.entries(draft.labels).filter(([k]) => !undone.has(k)));
    return { ...draft, inputs, labels: option === null ? labels : { ...labels, [key]: option.label } };
}

/** Lo mismo que `settle`, con las columnas que se acaban de traer de esa app. Si no vino ninguna, no se toca nada. */
export function settleApp(app: GalleryApp, draft: AppDraft, table: AppTable, changed: boolean): AppDraft {
    if (app.columns === null || table.columns.length === 0) return draft;
    const known = knownOfApp(app.columns, table);
    if (app.columns.mode === 'say') {
        const { kept } = split(draft.said, known, true);
        return { ...draft, said: kept.length === 0 ? proposeSaid(known, 1) : changed ? kept : draft.said };
    }
    const { kept } = split(draft.filled, known, true);
    return { ...draft, filled: kept.length === 0 ? proposeFilled(known) : changed ? kept : draft.filled };
}

/** Lo que se prueba y se guarda (`agent/app-actions`). Una clave en blanco es la guardada. */
export function appPayload(app: GalleryApp, draft: AppDraft): Record<string, unknown> {
    const base = {
        template: draft.template,
        name: draft.name.trim(),
        when: draft.when.trim(),
        inputs: Object.fromEntries(app.inputs.map((i) => [i.key, cleanPaste(draft.inputs[i.key] ?? '')])),
        labels: draft.labels,
        forget: draft.forget,
        confirm_template: written(draft.confirm),
        done_template: written(draft.done),
    };
    if (app.columns === null) {
        return { ...base, fields: draft.fields.map(askedPayload), texts: Object.fromEntries(app.texts.map((x) => [x.key, (draft.texts[x.key] ?? '').trim()])) };
    }
    if (app.columns.mode === 'say') return { ...base, columns: draft.said.map(({ title, search }) => ({ title, search })) };
    return {
        ...base,
        columns: draft.filled.map((c) => ({ title: c.title.trim(), ...(c.type === null ? {} : { type: c.type }), source: c.source, ...(c.field ? { field: askedPayload(c.field) } : {}) })),
    };
}

/** Lo que obliga a probarla otra vez si cambia: la llamada, la clave y la forma de cada dato. */
export function appPrint(app: GalleryApp, draft: AppDraft): string {
    return JSON.stringify([
        draft.template,
        app.inputs.map((i) => cleanPaste(draft.inputs[i.key] ?? '')),
        [...draft.forget].sort(),
        draft.fields.map(shapeOf),
        app.texts.map((x) => (draft.texts[x.key] ?? '').trim()),
        draft.said.map((c) => [c.title, c.search]),
        draft.filled.map((c) => [c.title.trim(), c.type, c.source, ...shapeOf(c.field)]),
    ]);
}

/** Lo que impide seguir o guardar. `saved`: las claves guardadas (`AppDetail.saved`). */
export function appProblems(app: GalleryApp, draft: AppDraft, { saved = {}, variables = CHAT_VARIABLES }: { saved?: Record<string, string | null>; variables?: readonly string[] } = {}): Problems {
    const out: Problems = {};
    // Dos claves que van juntas se guardan como una sola: si se escribe una, hacen falta las dos.
    const secrets = app.inputs.filter((i) => i.type === 'secret');
    const typing = secrets.some((i) => cleanPaste(draft.inputs[i.key] ?? '') !== '') || secrets.some((i) => draft.forget.includes(i.key));
    for (const input of app.inputs) {
        const kept = input.key in saved && !draft.forget.includes(input.key) && !(input.type === 'secret' && typing);
        const problem = inputProblem(input, draft.inputs[input.key] ?? '', isSecret(input) && kept);
        add(out, `inputs.${input.key}`, problem);
    }
    const keys = [...draft.fields, ...askedList(draft.filled)].map((f) => f.key);
    if (app.columns === null) {
        draft.fields.forEach((f, i) => {
            if (f.label.trim() === '') add(out, `fields.${String(i)}.label`, { key: 'required' });
            askedProblems(out, f, `fields.${String(i)}`);
        });
        if (draft.fields.length > ACTION_LIMITS.fields) add(out, 'fields', { key: 'tooManyAsked', values: { max: ACTION_LIMITS.fields } });
        for (const text of app.texts) {
            const now = draft.texts[text.key] ?? '';
            add(out, `texts.${text.key}`, lengthProblem(now, text.max, !text.optional) ?? unknownProblem(now, [...keys, ...variables]));
        }
    } else if (app.columns.mode === 'say') {
        if (!draft.said.some((c) => c.search)) add(out, 'columns', { key: 'pickSearch' });
        if (draft.said.length > GALLERY_LIMITS.appColumns) add(out, 'columns', { key: 'tooManyColumns', values: { max: GALLERY_LIMITS.appColumns } });
    } else {
        filledProblems(out, draft.filled, GALLERY_LIMITS.appColumns, true);
    }
    wordProblems(out, draft, [...keys, ...variables], []);
    return out;
}

/* ---- Los pasos ---- */

/** A qué paso lleva el botón que lo arregla; `null`, no es un paso (volver a conectar la cuenta) o no hay nada que tocar. */
export function fixStep(fix: Fix | null): WizardStep | null {
    switch (fix) {
        case 'sheet':
        case 'key':
        case 'address':
        case 'share':
            return 0;
        case 'columns':
        case 'choose':
        case 'text':
            return 1;
        case 'retry':
            return 2;
        default:
            return null;
    }
}

/** ¿Va en el primer paso, con la clave? Lo que se elige de una lista necesita la clave puesta: va en el segundo, con lo que la acompaña. */
export const connects = (input: AppInput): boolean => input.type !== 'choice' && input.with === null;

/** En qué paso se arregla lo que falta. */
export function stepOfPath(path: string, app: GalleryApp | null): WizardStep {
    const [root, key] = path.split('.');
    if (root === 'inputs') {
        const input = app?.inputs.find((i) => i.key === key);
        return input === undefined || connects(input) ? 0 : 1;
    }
    if (root === 'sheet' || root === 'header_row' || root === 'template') return 0;
    return root === 'columns' || root === 'fields' || root === 'texts' || root === 'labels' ? 1 : 2;
}

/** Lo que falta en ese paso. */
export const problemsOfStep = (problems: Problems, step: WizardStep, app: GalleryApp | null): Problems =>
    Object.fromEntries(Object.entries(problems).filter(([path]) => stepOfPath(path, app) === step));

/** Lo que le pasó a la hoja o a la otra app, si el hub lo dijo así. */
export function troubleOf(error: unknown): Trouble | null {
    const problem = isApiError(error) ? (error.body as { problem?: Partial<Trouble> } | null)?.problem : undefined;
    return typeof problem?.text === 'string' && typeof problem.reason === 'string' ? { reason: problem.reason, text: problem.text, fix: problem.fix ?? null } : null;
}

/* ---- Los botones de abajo ---- */

export type FootButton = 'next' | 'test' | 'save' | 'draft' | 'activate' | 'resume';

export interface Foot {
    /** El principal: siempre lo que sigue. */
    primary: FootButton;
    /** Por qué todavía no se puede; `same`, no hay nada que guardar. */
    reason: 'untested' | 'failing' | 'same' | null;
    secondary: 'next' | 'draft' | null;
}

/**
 * Qué se puede hacer ahora. Nada llega a un cliente sin una prueba buena de lo que se ve: una nueva se activa después de probarla y a una encendida
 * que cambió se le pide otra, para que no se apague sin querer. `ready`: lo de la pantalla ya se probó bien (en una que falla, ahora mismo).
 */
export function footOf({ current, changed, ready, step }: { current: { status: AgentAction['status']; failing: boolean } | null; changed: boolean; ready: boolean; step: WizardStep }): Foot {
    const draft = changed ? 'draft' : null;
    if (current === null) return step === 2 ? { primary: 'activate', reason: ready ? null : 'untested', secondary: 'draft' } : { primary: 'next', reason: null, secondary: null };
    if (current.status === 'active' && !current.failing && !changed) return { primary: 'save', reason: 'same', secondary: step === 2 ? null : 'next' };
    if (!ready && step !== 2) return { primary: 'test', reason: null, secondary: draft };
    if (current.status !== 'active') return { primary: 'activate', reason: ready ? null : 'untested', secondary: draft ?? (ready && step !== 2 ? 'next' : null) };
    if (current.failing) return { primary: 'resume', reason: ready ? null : 'failing', secondary: ready ? null : draft };
    return ready ? { primary: 'save', reason: null, secondary: step === 2 ? null : 'next' } : { primary: 'save', reason: 'untested', secondary: draft };
}
