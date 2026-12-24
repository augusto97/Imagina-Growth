import { newClientId } from '@/lib/attempts';
import { isNumber, readPercent, readPrice, stored } from './numbers';
import type { PastedLine } from './paste';
import { QUOTE_LIMITS, quoteTotals, type QuoteTotals } from './totals';
import type { CatalogNow, FoundItem, ProposedLine, QuoteFormData, QuoteLineData } from './types';

/*
 * Lo que se está escribiendo en el editor (0.92.0). Los números quedan leídos («2.5») o, si no se entienden, tal como se escribieron: el error
 * se dice en su campo y no se guarda hasta corregirlo. Un renglón en blanco no es un error: no se manda.
 */

export interface LineDraft {
    /** Fija mientras el editor está abierto: el foco y lo que se arrastra no dependen del lugar ni de si ya se guardó. */
    key: string;
    id: string | null;
    name: string;
    detail: string;
    unit: string;
    quantity: string;
    /** '' = falta. No es lo mismo que «0», sin costo. */
    price: string;
    discount_type: 'percent' | 'amount';
    discount: string;
    /** null = el de la cotización; «0» = no lleva. */
    tax_rate: string | null;
    optional: boolean;
    chosen: boolean;
    source: QuoteLineData['source'];
    product_id: string | null;
    service_id: string | null;
    /** Cómo se llama en el catálogo lo que se eligió: si se escribe otra cosa encima, deja de ser ese producto. */
    linked: string;
    now: string | null;
    moved: boolean;
    gone: boolean;
    hint: ProposedLine['hint'];
    similar: number;
    search: string;
}

export interface QuoteForm {
    title: string;
    lines: LineDraft[];
    taxes: 'none' | 'included' | 'added';
    tax_rate: string;
    deposit_type: 'none' | 'percent' | 'amount';
    deposit: string;
    terms: string;
    /** Cuántos días desde que se manda, o hasta qué día. Siempre uno de los dos. */
    valid_days: number | null;
    valid_until: string | null;
    verify: boolean;
}

export const MAX_LINES = 100;
export const MAX_TITLE = 120;
export const MAX_NAME = 200;
export const MAX_DETAIL = 1000;
export const MAX_UNIT = 20;
export const MAX_TERMS = 4000;
export const VALID_DAYS = 15;

let made = 0;

export function blankLine(more: Partial<LineDraft> = {}): LineDraft {
    return {
        key: `n${++made}`, id: null, name: '', detail: '', unit: '', quantity: '1', price: '', discount_type: 'percent', discount: '', tax_rate: null, optional: false, chosen: false,
        source: 'hand', product_id: null, service_id: null, linked: '', now: null, moved: false, gone: false, hint: null, similar: 0, search: '', ...more,
    };
}

/** Todavía no se ha escrito nada en él. */
export function isBlank(line: LineDraft): boolean {
    return line.name.trim() === '' && line.price === '' && line.detail.trim() === '' && line.discount === '' && line.product_id === null && line.service_id === null;
}

export function emptyForm(defaults: Partial<QuoteFormData> = {}): QuoteForm {
    return fromData({ title: null, lines: [], taxes: 'none', tax_rate: null, deposit_type: 'none', deposit: null, terms: null, valid_days: VALID_DAYS, valid_until: null, verify: false, ...defaults });
}

/** Lo que guarda el hub, como lo muestra el editor. */
export function fromData(data: QuoteFormData, catalog: CatalogNow[] = []): QuoteForm {
    return {
        title: data.title ?? '',
        lines: data.lines.map((l, i) => ({
            ...blankLine(),
            id: l.id,
            name: l.name,
            detail: l.detail ?? '',
            unit: l.unit ?? '',
            quantity: stored(l.quantity),
            price: stored(l.price),
            discount_type: l.discount_type,
            discount: stored(l.discount),
            tax_rate: l.tax_rate === null ? null : stored(l.tax_rate),
            optional: l.optional,
            chosen: l.chosen,
            source: l.source,
            product_id: l.product_id,
            service_id: l.service_id,
            linked: l.product_id !== null || l.service_id !== null ? l.name : '',
            ...today(catalog[i]),
        })),
        taxes: data.taxes,
        tax_rate: stored(data.tax_rate),
        deposit_type: data.deposit_type,
        deposit: stored(data.deposit),
        terms: data.terms ?? '',
        valid_days: data.valid_until === null ? (data.valid_days ?? VALID_DAYS) : null,
        valid_until: data.valid_until,
        verify: data.verify,
    };
}

const today = (c: CatalogNow | undefined) => ({ now: c?.now === undefined || c.now === null ? null : stored(c.now), moved: c?.moved ?? false, gone: c?.gone ?? false });

export function fromProposal(lines: ProposedLine[]): LineDraft[] {
    return lines.map((l) =>
        blankLine({
            name: l.name, detail: l.detail ?? '', unit: l.unit ?? '', quantity: stored(l.quantity), price: stored(l.price), source: l.source, product_id: l.product_id, service_id: l.service_id,
            linked: l.product_id !== null || l.service_id !== null ? l.name : '', hint: l.hint, similar: l.similar, search: l.search,
        }),
    );
}

export function fromPaste(lines: PastedLine[]): LineDraft[] {
    return lines.map((l) => blankLine(l));
}

/** Lo que cambia en un renglón al elegir algo del catálogo o de la agenda. La cantidad y el descuento que ya tenía se quedan. */
export function pick(found: FoundItem, parent: FoundItem | null = null): Partial<LineDraft> {
    const name = parent !== null && found.option !== null && !found.name.toLowerCase().includes(found.option.toLowerCase()) ? `${parent.name} - ${found.option}` : found.name;
    return {
        name: name.slice(0, MAX_NAME), price: stored(found.price), source: found.kind === 'service' ? 'service' : 'catalog', product_id: found.kind === 'product' ? found.id : null,
        service_id: found.kind === 'service' ? found.id : null, linked: name, now: null, moved: false, gone: false, hint: found.options ? 'options' : null, similar: 0, search: '',
    };
}

const plain = (text: string) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();

/** Lo encontrado empieza como lo que se escribió, sin contar tildes ni mayúsculas: es lo que se está terminando de escribir. */
export const startsLike = (found: string, typed: string): boolean => plain(typed) !== '' && plain(found).startsWith(plain(typed));

/** Escribir el nombre: si ya no se parece en nada a lo que se había elegido, deja de ser ese producto. */
export function rename(line: LineDraft, name: string): Partial<LineDraft> {
    if (line.linked === '') return { name };
    const [now, was] = [plain(name), plain(line.linked)];
    const same = now !== '' && (was.startsWith(now) || now.split(/[^a-z0-9ñ]+/).some((w) => w.length >= 3 && was.includes(w)));
    return same ? { name } : { name, source: 'hand', product_id: null, service_id: null, linked: '', now: null, moved: false, gone: false, hint: null };
}

/**
 * El descuento como se escriba: «10», «10 %», «$20.000» o «20.000». Un porcentaje no pasa de 100: un número más grande es plata. Null si no se
 * entiende; vacío lo quita.
 */
export function readDiscount(raw: string, type: LineDraft['discount_type']): Pick<LineDraft, 'discount' | 'discount_type'> | null {
    const text = raw.trim();
    if (text === '') return { discount: '', discount_type: type };
    const percent = text.includes('%');
    const money = !percent && (type === 'amount' || text.includes('$') || /^[1-9]\d{0,2}([.,]\d{3})+$/.test(text));
    const rate = money ? null : readPercent(text);
    if (rate !== null && (percent || Number(rate) <= 100)) return { discount: rate, discount_type: 'percent' };
    const amount = readPrice(text);
    return amount === null ? null : { discount: amount, discount_type: 'amount' };
}

/** Lo que no se puede guardar así, por campo. Las claves son las de `salesQuotes.errors`. */
export type LineProblem = Partial<Record<'name' | 'quantity' | 'price' | 'discount' | 'tax_rate', 'name' | 'quantity' | 'price' | 'discount' | 'percent' | 'rate' | 'big'>>;
export interface Problems {
    lines: Record<string, LineProblem>;
    tax_rate: 'rate' | 'rateNeeded' | null;
    deposit: 'depositNeeded' | 'depositPercent' | 'price' | 'big' | null;
    count: number;
}

export function problems(form: QuoteForm): Problems {
    const lines: Record<string, LineProblem> = {};
    let count = 0;
    for (const l of form.lines) {
        if (isBlank(l)) continue;
        const wrong: LineProblem = {};
        if (l.name.trim() === '') wrong.name = 'name';
        if (over(l.quantity, QUOTE_LIMITS.quantity)) wrong.quantity = 'big';
        else if (!isNumber(l.quantity) || Number(l.quantity) <= 0 || places(l.quantity) > 3) wrong.quantity = 'quantity';
        if (l.price !== '' && !money(l.price)) wrong.price = over(l.price) ? 'big' : 'price';
        if (l.discount !== '' && !money(l.discount)) wrong.discount = over(l.discount) ? 'big' : 'discount';
        else if (l.discount_type === 'percent' && Number(l.discount) > 100) wrong.discount = 'percent';
        if (l.tax_rate !== null && !rate(l.tax_rate)) wrong.tax_rate = 'rate';
        const n = Object.keys(wrong).length;
        if (n > 0) lines[l.key] = wrong;
        count += n;
    }
    const tax_rate = form.taxes === 'none' ? null : form.tax_rate === '' ? (form.taxes === 'added' ? 'rateNeeded' : null) : rate(form.tax_rate) ? null : 'rate';
    const deposit =
        form.deposit_type === 'none' ? null
        : form.deposit === '' ? 'depositNeeded'
        : form.deposit_type === 'percent' ? (rate(form.deposit) && Number(form.deposit) >= 1 ? null : 'depositPercent')
        : money(form.deposit) && Number(form.deposit) > 0 ? null
        : over(form.deposit) ? 'big'
        : 'price';
    return { lines, tax_rate, deposit, count: count + (tax_rate === null ? 0 : 1) + (deposit === null ? 0 : 1) };
}

const COLUMNS: Record<keyof LineProblem, string> = { name: 'name', quantity: 'quantity', price: 'price', discount: 'discount', tax_rate: 'tax' };

/** Un renglón y el campo que hay que mirar en él (`data-col`). */
export interface LinePoint {
    key: string;
    col: string;
}

/** Lo que falta en los renglones para poder mandarla, en orden. Una plantilla puede guardarse con precios en blanco. */
export function pending(form: QuoteForm, wrong: Problems, template = false): LinePoint[] {
    return filled(form).flatMap((l) => {
        const field = Object.keys(wrong.lines[l.key] ?? {})[0] as keyof LineProblem | undefined;
        if (field !== undefined) return [{ key: l.key, col: COLUMNS[field] }];
        return l.price === '' && !template ? [{ key: l.key, col: 'price' }] : [];
    });
}

const places = (value: string) => value.split('.')[1]?.length ?? 0;
const money = (value: string) => isNumber(value) && Number(value) <= QUOTE_LIMITS.price && places(value) <= 2;
const rate = (value: string) => isNumber(value) && Number(value) <= 100 && places(value) <= 2;
const over = (value: string, limit: number = QUOTE_LIMITS.price) => isNumber(value) && Number(value) > limit;

/** Lo que se manda al hub: sin los renglones en blanco y con todo leído. Solo si `problems` no encontró nada. */
export function toData(form: QuoteForm): QuoteFormData {
    const text = (value: string) => (value.trim() === '' ? null : value.trim());
    return {
        title: text(form.title),
        lines: filled(form).map((l) => ({
            id: l.id, name: l.name.trim(), detail: text(l.detail), unit: text(l.unit), quantity: l.quantity, price: l.price === '' ? null : l.price, discount_type: l.discount_type,
            discount: Number(l.discount) > 0 ? l.discount : null, tax_rate: l.tax_rate, optional: l.optional, chosen: l.optional && l.chosen, source: l.source, product_id: l.product_id, service_id: l.service_id,
        })),
        taxes: form.taxes,
        tax_rate: form.taxes === 'none' || form.tax_rate === '' ? null : form.tax_rate,
        deposit_type: form.deposit_type,
        deposit: form.deposit_type === 'none' ? null : form.deposit,
        terms: text(form.terms),
        valid_days: form.valid_until === null ? (form.valid_days ?? VALID_DAYS) : null,
        valid_until: form.valid_until,
        verify: form.verify,
    };
}

export const filled = (form: QuoteForm): LineDraft[] => form.lines.filter((l) => !isBlank(l));

/** Para saber si cambió algo: lo que se manda, sin los identificadores que pone el hub. */
export function signature(form: QuoteForm): string {
    const data = toData(form);
    return JSON.stringify({ ...data, lines: data.lines.map((line) => ({ ...line, id: null })) });
}

/** Lo que se ve al escribir. Un número que no se entiende cuenta como si faltara; un renglón en blanco no cuenta. */
export function totalsOf(form: QuoteForm, currency: string): QuoteTotals {
    const number = (value: string) => (isNumber(value) ? value : '0');
    return quoteTotals(
        form.lines.map((l) => ({
            quantity: number(l.quantity),
            // Un renglón en blanco vale cero para la cuenta y no sale como uno sin precio.
            price: isBlank(l) ? '0' : isNumber(l.price) ? l.price : null,
            discount_type: l.discount_type,
            discount: isNumber(l.discount) ? l.discount : null,
            tax_rate: l.tax_rate !== null && isNumber(l.tax_rate) ? l.tax_rate : null,
            optional: l.optional,
            chosen: l.chosen,
        })),
        { currency, taxes: form.taxes, tax_rate: form.tax_rate === '' ? null : number(form.tax_rate), deposit_type: form.deposit_type, deposit: form.deposit === '' ? null : number(form.deposit) },
    );
}

export type FormAction =
    | { type: 'set'; patch: Partial<Omit<QuoteForm, 'lines'>> }
    | { type: 'line'; key: string; patch: Partial<LineDraft> }
    /** Después de `after`; sin él, al final. Los renglones en blanco del final se reemplazan. */
    | { type: 'add'; lines: LineDraft[]; after?: string }
    | { type: 'remove'; key: string }
    /** Quitar de una vez lo que se pegó. */
    | { type: 'drop'; keys: string[] }
    | { type: 'restore'; line: LineDraft; at: number }
    | { type: 'move'; key: string; to: number }
    | { type: 'replace'; form: QuoteForm }
    /** El hub guardó: los identificadores de cada renglón que se mandó, en su orden. */
    | { type: 'saved'; keys: string[]; ids: Array<string | null>; catalog: CatalogNow[] };

/** El editor siempre tiene al menos un renglón donde escribir. */
export function formReducer(form: QuoteForm, action: FormAction): QuoteForm {
    const next = reduce(form, action);
    return next.lines.length > 0 ? next : { ...next, lines: [blankLine()] };
}

function reduce(form: QuoteForm, action: FormAction): QuoteForm {
    switch (action.type) {
        case 'set':
            return { ...form, ...action.patch };
        case 'line':
            return { ...form, lines: form.lines.map((l) => (l.key === action.key ? { ...l, ...action.patch } : l)) };
        case 'add': {
            if (action.after !== undefined) {
                const at = form.lines.findIndex((l) => l.key === action.after) + 1;
                return { ...form, lines: [...form.lines.slice(0, at), ...action.lines, ...form.lines.slice(at)].slice(0, MAX_LINES) };
            }
            let end = form.lines.length;
            while (end > 0 && isBlank(form.lines[end - 1] ?? blankLine())) end--;
            return { ...form, lines: [...form.lines.slice(0, end), ...action.lines].slice(0, MAX_LINES) };
        }
        case 'remove':
            return { ...form, lines: form.lines.filter((l) => l.key !== action.key) };
        case 'drop':
            return { ...form, lines: form.lines.filter((l) => !action.keys.includes(l.key)) };
        case 'restore': {
            // El que quedó en blanco para no dejar la lista vacía se quita al volver el otro.
            const lines = form.lines.length === 1 && isBlank(form.lines[0] ?? blankLine()) ? [] : form.lines;
            return { ...form, lines: [...lines.slice(0, action.at), action.line, ...lines.slice(action.at)] };
        }
        case 'move': {
            const from = form.lines.findIndex((l) => l.key === action.key);
            const line = form.lines[from];
            const to = Math.max(0, Math.min(form.lines.length - 1, action.to));
            if (line === undefined || from === to) return form;
            const rest = form.lines.filter((l) => l.key !== action.key);
            return { ...form, lines: [...rest.slice(0, to), line, ...rest.slice(to)] };
        }
        case 'replace':
            return action.form;
        case 'saved': {
            const ids = new Map(action.keys.map((key, i) => [key, { id: action.ids[i] ?? null, ...today(action.catalog[i]) }]));
            return {
                ...form,
                lines: form.lines.map((l) => {
                    const hub = ids.get(l.key);
                    if (hub === undefined) return l;
                    // Lo que vino de una plantilla con un precio viejo se sigue señalando hasta que alguien lo cambie: para el hub, guardarlo es aceptarlo.
                    const now = hub.now ?? l.now;
                    return { ...l, ...hub, now, moved: hub.moved || (l.moved && now !== null && now !== l.price) };
                }),
            };
        }
    }
}

/** Identifica cada intento de crear la cotización: repetirlo por una red lenta no hace dos. */
export const newDraftId = newClientId;
