import { isNumber, readPrice, readQuantity } from './numbers';

/*
 * Pegar varias filas de una vez (0.92.0): las celdas de una hoja de cálculo (separadas por tabuladores) o una lista escrita en un mensaje. Las
 * columnas se reconocen por su título o por lo que traen; una fila que no se entiende entera entra con lo que se entendió, para corregirla.
 */

export interface PastedLine {
    name: string;
    detail: string;
    unit: string;
    quantity: string;
    /** '' = sin precio. */
    price: string;
}

type Column = keyof PastedLine | 'total';

const TITLES: Array<[Column, RegExp]> = [
    ['total', /^(sub ?)?total$|^importe$|^valor total$|^precio total$/],
    ['quantity', /^(cant(idad(es)?)?|qty|unidades|uds?|cantidad solicitada)$/],
    ['unit', /^(unidad|medida|unidad de medida|um|u\/m)$/],
    ['price', /^(precio|valor|costo|tarifa)( unit(ario)?| por unidad| c\/u)?$|^(vr?|p) ?unit(ario)?$|^unitario$/],
    ['detail', /^(detalle|observaci(o|ó)n(es)?|notas?|especificaci(o|ó)n(es)?|referencia|ref)$/],
    ['name', /^(producto|servicio|art(i|í)culo|(i|í)tem|item|descripci(o|ó)n|concepto|nombre|actividad|material)(es|s)?$/],
];

/** Lo que cierra una tabla y no es un renglón. */
const CLOSING = /^(sub ?total|total( general)?|iva|i\.v\.a\.?|impuestos?|descuentos?|anticipo|saldo)\b/i;

const MAX_NAME = 200;

/** Las filas de lo pegado, o null si es un texto normal: se pega donde está el cursor. */
export function readPasted(text: string, locale: string): PastedLine[] | null {
    const rows = cells(text);
    if (rows.length === 0) return null;
    const table = rows.some((r) => r.length > 1);
    // Una sola línea sin tabuladores es solo un nombre.
    if (!table && rows.length < 2) return null;
    const lines = table ? fromTable(rows, locale) : rows.map((r) => fromText(r[0] ?? '', locale));
    const found = lines.filter((l): l is PastedLine => l !== null && l.name !== '');
    return found.length === 0 ? null : found;
}

/** Las celdas, como las copia una hoja de cálculo: entre comillas si traen saltos de línea o tabuladores. */
function cells(text: string): string[][] {
    const rows: string[][] = [];
    let row: string[] = [];
    let cell = '';
    let quoted = false;
    const source = text.replace(/\r\n?/g, '\n');
    const tabs = source.includes('\t');
    for (let i = 0; i < source.length; i++) {
        const c = source[i] ?? '';
        if (quoted) {
            if (c === '"' && source[i + 1] === '"') {
                cell += '"';
                i++;
            } else if (c === '"') quoted = false;
            else cell += c;
        } else if (tabs && c === '"' && cell === '') quoted = true;
        else if (c === '\t') {
            row.push(cell);
            cell = '';
        } else if (c === '\n') {
            rows.push([...row, cell]);
            row = [];
            cell = '';
        } else cell += c;
    }
    rows.push([...row, cell]);
    return rows.map((r) => r.map((v) => v.replace(/\u00a0/g, ' ').trim())).filter((r) => r.some((v) => v !== ''));
}

function fromTable(rows: string[][], locale: string): Array<PastedLine | null> {
    const width = Math.max(...rows.map((r) => r.length));
    const titled = titles(rows[0] ?? []);
    const body = titled === null ? rows : rows.slice(1);
    const columns = titled ?? guess(body, width, locale);
    return body.map((r) => {
        const at = (column: Column): string => r[columns.indexOf(column)] ?? '';
        const name = at('name').replace(/\s*\n\s*/g, ' ');
        if (CLOSING.test(name || (r.find((v) => v !== '') ?? '')) && at('quantity') === '') return null;
        const quantity = readQuantity(at('quantity'), locale);
        const unit = at('unit');
        const price = readPrice(at('price'));
        const total = readPrice(at('total'));
        const each = price ?? (total !== null && quantity !== null && Number(quantity) > 0 ? share(total, quantity) : quantity === null ? total : null);
        return line(name, { quantity: quantity ?? '1', price: each ?? '', unit, detail: at('detail') });
    });
}

/** Las columnas por su título, si la primera fila los trae: hace falta el nombre y al menos otra. */
function titles(row: string[]): Array<Column | null> | null {
    const found: Array<Column | null> = [];
    for (const cell of row) {
        const text = cell.toLowerCase().replace(/[.:*#]/g, '').replace(/\s+/g, ' ').trim();
        const column = TITLES.find(([key, pattern]) => pattern.test(text) && !found.includes(key))?.[0] ?? null;
        found.push(column);
    }
    if (found.filter((c) => c !== null).length < 2) return null;
    if (!found.includes('name')) {
        const free = found.indexOf(null);
        if (free < 0) return null;
        found[free] = 'name';
    }
    return found;
}

/**
 * Sin títulos: el nombre es la primera columna con palabras. De los números, si hay dos o más, el primero es la cantidad y el segundo el precio
 * («3 | Camiseta | 45.000 | 135.000»); uno solo es el precio si es de plata y la cantidad si es un número pequeño.
 */
function guess(rows: string[][], width: number, locale: string): Array<Column | null> {
    const columns: Array<Column | null> = Array.from({ length: width }, () => null);
    const filled = (i: number) => rows.map((r) => r[i] ?? '').filter((v) => v !== '');
    const numeric = Array.from({ length: width }, (_, i) => {
        const values = filled(i);
        return values.length > 0 && values.filter((v) => readPrice(v) !== null || readQuantity(v, locale) !== null).length * 2 > values.length;
    });
    const name = numeric.findIndex((n, i) => !n && filled(i).length > 0);
    // Todo son números (un código y su valor): el primero es el nombre.
    columns[name < 0 ? 0 : name] = 'name';
    const numbers = numeric.flatMap((n, i) => (n && columns[i] === null ? [i] : []));
    const [first, second, third] = numbers;
    if (first !== undefined && second !== undefined) {
        columns[first] = 'quantity';
        columns[second] = 'price';
        if (third !== undefined) columns[third] = 'total';
    } else if (first !== undefined) {
        const money = filled(first).some((v) => /\$/.test(v) || Number(readPrice(v) ?? 0) >= 1000);
        columns[first] = money ? 'price' : 'quantity';
    }
    const texts = columns.flatMap((c, i) => (c === null && filled(i).length > 0 && !(numeric[i] ?? false) ? [i] : []));
    for (const i of texts) {
        const short = filled(i).every((v) => v.length <= 12 && !/\s.*\s/.test(v));
        if (short && !columns.includes('unit') && columns.includes('quantity')) columns[i] = 'unit';
        else if (!columns.includes('detail')) columns[i] = 'detail';
    }
    return columns;
}

/** «2 x Camiseta talla M - $45.000», «Instalación: 120.000», «• 3 galones de pintura». */
export function fromText(raw: string, locale: string): PastedLine | null {
    let text = raw.replace(/^\s*(?:[•·▪◦*–—-]|\d{1,2}[.)](?=\s))\s*/, '').trim();
    if (text === '' || CLOSING.test(text)) return null;
    let quantity = '1';
    let price = '';
    const priced = /^(.+?)\s*(?:[:=–—-]\s*|\s(?:a|x|por|son)\s+|\s)(\$\s*[\d.,]+|[\d]{1,3}(?:[.,]\d{3})+(?:[.,]\d{1,2})?|\d{4,})(?:\s*(?:c\/u|cada uno|cop|mxn|usd|pesos))?\s*$/i.exec(text);
    if (priced) {
        const read = readPrice(priced[2] ?? '');
        if (read !== null) {
            price = read;
            text = (priced[1] ?? '').trim();
        }
    }
    const counted = /^(\d[\d.,]*|\d+\/\d+|[½¼¾])\s*(?:x|×|und?s?\.?|unidad(?:es)?)?\s+(?:de\s+)?(\S.*)$/i.exec(text) ?? /^(\S.*?)\s*(?:x|×)\s*(\d[\d.,]*)$/i.exec(text);
    if (counted) {
        const [first = '', second = ''] = [counted[1], counted[2]];
        const front = readQuantity(first, locale);
        const back = front === null ? readQuantity(second, locale) : null;
        if (front !== null && Number(front) > 0) [quantity, text] = [front, second];
        else if (back !== null && Number(back) > 0) [quantity, text] = [back, first];
    }
    return line(text, { quantity, price, unit: '', detail: '' });
}

function line(name: string, more: Omit<PastedLine, 'name'>): PastedLine | null {
    const text = name.replace(/\s+/g, ' ').trim();
    if (text === '') return null;
    const zero = isNumber(more.quantity) && Number(more.quantity) === 0;
    return {
        name: text.slice(0, MAX_NAME),
        detail: [text.length > MAX_NAME ? text : '', more.detail].filter(Boolean).join('\n').slice(0, 1000),
        unit: more.unit.slice(0, 20),
        quantity: zero ? '1' : more.quantity,
        price: more.price,
    };
}

/** Solo venía el valor de todo el renglón: cuánto vale cada uno, si da exacto. */
function share(total: string, quantity: string): string | null {
    const each = Math.round((Number(total) / Number(quantity)) * 100) / 100;
    return Math.abs(each * Number(quantity) - Number(total)) < 0.005 ? String(each) : null;
}
