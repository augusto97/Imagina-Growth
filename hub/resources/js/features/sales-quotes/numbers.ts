import { numberFormat } from '@/lib/intlCache';
import { parseMoney } from '@/lib/money';

/*
 * Los números de un renglón, escritos a mano o pegados desde otro lado (0.92.0). Cada campo guarda el número ya leído («2.5»,
 * «1250000») o, si no se entiende, lo escrito tal cual: `isNumber` los distingue y el error se dice en su lugar.
 */

/** «1250000», «2.5»: ya leído. */
export const isNumber = (value: string): boolean => /^\d+(\.\d+)?$/.test(value);

const FRACTIONS: Record<string, string> = { '½': '.5', '¼': '.25', '¾': '.75' };

/** Con qué se escriben los decimales en el país del negocio: coma en Colombia, punto en México. */
export function decimalMark(locale: string): ',' | '.' {
    return numberFormat(locale, { minimumFractionDigits: 1 }).format(1.5).includes(',') ? ',' : '.';
}

/**
 * Una cantidad: «2,5», «1.200», «1/2» o «2½». Un separador seguido de tres cifras es decimal si es el del país («1,250» son 1,25 en
 * Colombia y 1.250 en México). Null si no es un número.
 */
export function readQuantity(raw: string, locale: string): string | null {
    let text = raw.replace(/[\s\u00a0]/g, '').replace(/[.,]$/, '');
    const half = /^(\d*)([½¼¾])$/.exec(text);
    if (half) return clean(`${half[1] || '0'}${FRACTIONS[half[2] ?? ''] ?? ''}`);
    const part = /^(\d{1,4})\/(\d{1,4})$/.exec(raw.trim());
    if (part) return Number(part[2]) > 0 ? clean(String(Math.round((Number(part[1]) / Number(part[2])) * 1000) / 1000)) : null;
    if (!/^[\d.,]*\d[\d.,]*$/.test(text)) return null;
    const mark = decimalMark(locale);
    const last = Math.max(text.lastIndexOf('.'), text.lastIndexOf(','));
    if (last >= 0) {
        const used = text[last] ?? '';
        const both = text.includes('.') && text.includes(',');
        const thousands = !both && /^[1-9]\d{0,2}([.,]\d{3})+$/.test(text) && (used !== mark || text.split(used).length > 2);
        text = thousands ? text.replace(/[.,]/g, '') : `${text.slice(0, last).replace(both ? /[.,]/g : used === '.' ? /,/g : /\./g, '')}.${text.slice(last + 1)}`;
    }
    return /^\d*\.?\d*$/.test(text) ? clean(text) : null;
}

/** Un precio o un descuento en plata: «$ 1.250.000», «COP 85.000», «99,90». Null si no es un monto. */
export function readPrice(raw: string): string | null {
    const text = raw.replace(/[\u00a0\s]/g, '').replace(/^(?:[A-Za-z]{2,4}\.?)?\$?/, '').replace(/(?:[A-Za-z]{2,4}\.?|\$)$/, '').replace(/,-$|\.-$/, '');
    const value = parseMoney(text);
    return value === null ? null : clean(String(value));
}

/** Un porcentaje: «10», «12,5 %». Aquí un punto nunca son miles. */
export function readPercent(raw: string): string | null {
    const text = raw.replace(/[\s\u00a0%]/g, '').replace(/[.,]$/, '').replace(',', '.');
    return /^(\d+(\.\d*)?|\.\d+)$/.test(text) ? clean(text) : null;
}

/** «2.500» → «2.5», «007» → «7», «.5» → «0.5». */
function clean(text: string): string {
    const [whole = '', decimals = ''] = text.split('.');
    const rest = decimals.replace(/0+$/, '');
    return `${whole.replace(/^0+(?=\d)/, '') || '0'}${rest === '' ? '' : `.${rest}`}`;
}

/** Cómo se ve cuando no se está escribiendo: «1.200» o «2,5» según el país. Lo que no se entendió se ve tal cual. */
export function shown(value: string, locale: string, decimals = 3): string {
    return isNumber(value) ? numberFormat(locale, { maximumFractionDigits: decimals, useGrouping: true }).format(Number(value)) : value;
}

/** Un precio con sus centavos, si los tiene: «1.250.000», «85,50». Sin el signo: va en la columna. */
export function shownPrice(value: string, locale: string): string {
    return isNumber(value) ? numberFormat(locale, { minimumFractionDigits: value.includes('.') ? 2 : 0, maximumFractionDigits: 2, useGrouping: true }).format(Number(value)) : value;
}

/** Para escribir encima, sin los miles: «1250000», «2,5». Con el decimal del país se vuelve a leer igual. */
export function editable(value: string, locale: string): string {
    return isNumber(value) ? value.replace('.', decimalMark(locale)) : value;
}

/** Lo que guarda el hub («1.000», «1200000.00») como lo guarda el editor («1», «1200000»). */
export function stored(value: string | null): string {
    return value === null ? '' : isNumber(value) ? clean(value) : value;
}
