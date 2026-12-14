/*
 * Formateadores de `Intl` reutilizados (0.42.0, docs/rendimiento.md): crear un `Intl.NumberFormat` o un
 * `Intl.DateTimeFormat` cuesta mucho más que usarlo, y las listas (chats, contactos, pedidos) formatean cientos de
 * cifras y fechas en cada render. Uno por idioma y opciones; un idioma o una moneda inválidos lanzan igual que antes y
 * no se guardan.
 */

/** Tope de formateadores distintos por tipo (las pantallas usan unas decenas; nunca crece sin fin). */
const MAX = 200;

function cached<T>(store: Map<string, T>, locale: string | undefined, options: object | undefined, make: () => T): T {
    const key = `${locale ?? ''}|${options === undefined ? '' : JSON.stringify(options)}`;
    const hit = store.get(key);
    if (hit !== undefined) {
        return hit;
    }
    const made = make();
    if (store.size >= MAX) {
        store.clear();
    }
    store.set(key, made);
    return made;
}

const numbers = new Map<string, Intl.NumberFormat>();
const dates = new Map<string, Intl.DateTimeFormat>();
const relatives = new Map<string, Intl.RelativeTimeFormat>();

export function numberFormat(locale?: string, options?: Intl.NumberFormatOptions): Intl.NumberFormat {
    return cached(numbers, locale, options, () => new Intl.NumberFormat(locale, options));
}

export function dateTimeFormat(locale?: string, options?: Intl.DateTimeFormatOptions): Intl.DateTimeFormat {
    return cached(dates, locale, options, () => new Intl.DateTimeFormat(locale, options));
}

export function relativeTimeFormat(locale?: string, options?: Intl.RelativeTimeFormatOptions): Intl.RelativeTimeFormat {
    return cached(relatives, locale, options, () => new Intl.RelativeTimeFormat(locale, options));
}

/** Cuántos formateadores hay guardados (para las pruebas). */
export function intlCacheSize(): number {
    return numbers.size + dates.size + relatives.size;
}
