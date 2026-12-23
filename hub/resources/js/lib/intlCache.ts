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

/**
 * Una hora nunca se parte al final del renglón (0.84.0): «2:00 p. m.» dejaba la «m.» sola abajo en las tarjetas y filas
 * angostas. Son los mismos espacios, pero de los que no cortan la línea.
 */
export const keepTime = (text: string): string => text.replace(/(\d)\s([ap])\.\s?m\./g, '$1\u00a0$2.\u00a0m.');

/** Toda hora que lee una persona sale de aquí (lo revisa `intlCache.test.ts`), así ninguna queda partida. */
export function dateTimeFormat(locale?: string, options?: Intl.DateTimeFormatOptions): Intl.DateTimeFormat {
    return cached(dates, locale, options, () => {
        const made = new Intl.DateTimeFormat(locale, options);
        if (options?.hour === undefined && options?.timeStyle === undefined) {
            return made;
        }
        const format = made.format.bind(made);
        return Object.defineProperty(made, 'format', { value: (date?: Date | number) => keepTime(format(date)) });
    });
}

export function relativeTimeFormat(locale?: string, options?: Intl.RelativeTimeFormatOptions): Intl.RelativeTimeFormat {
    return cached(relatives, locale, options, () => new Intl.RelativeTimeFormat(locale, options));
}

/** Cuántos formateadores hay guardados (para las pruebas). */
export function intlCacheSize(): number {
    return numbers.size + dates.size + relatives.size;
}
