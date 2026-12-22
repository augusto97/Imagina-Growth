/*
 * Los montos escritos a mano (0.75.0). En Colombia «850.000» son ochocientos cincuenta mil: `Number('850.000')` da 850.
 * Todo campo de dinero usa `MoneyInput` (components/ui/money-input), que lee el monto con estas funciones, muestra debajo
 * cuánto es y entrega el valor ya normalizado («850000», «99.9»).
 */

/**
 * El monto como lo escribe la gente: «150.000», «150000», «1.250.000,50» o «99.90». Un punto o una coma seguidos de
 * grupos de tres cifras son miles; si están los dos, el último es el decimal. Acepta cero; null si no es un monto.
 */
export function parseMoney(raw: string): number | null {
    const value = parseNumber(raw);
    return value === null ? null : Math.round(value * 100) / 100;
}

/** Un número escrito a mano con las mismas reglas («1.000» es mil), con todos sus decimales. */
export function parseNumber(raw: string): number | null {
    // El separador que queda al final mientras se escribe («1.250.») no cuenta.
    const text = raw.replace(/[\s$]/g, '').replace(/[.,]$/, '');
    if (!/^[0-9.,]*\d[0-9.,]*$/.test(text)) return null;
    let normalized: string;
    const dot = text.lastIndexOf('.');
    const comma = text.lastIndexOf(',');
    if (dot >= 0 && comma >= 0) {
        const decimal = dot > comma ? '.' : ',';
        const thousands = decimal === '.' ? ',' : '.';
        normalized = text.split(thousands).join('').replace(decimal, '.');
    } else if (/^[1-9]\d{0,2}([.,]\d{3})+$/.test(text)) {
        normalized = text.replace(/[.,]/g, '');
    } else {
        normalized = text.replace(',', '.');
    }
    if ((normalized.match(/\./g) ?? []).length > 1) return null;
    const value = Number(normalized);
    return Number.isFinite(value) ? value : null;
}

/** Igual que `parseMoney`, para un cobro o una compra: tiene que ser mayor que cero. */
export function parseAmount(raw: string): number | null {
    const value = parseMoney(raw);
    return value === null || value <= 0 ? null : value;
}

/** Un porcentaje o un número con decimales («12,5»): aquí un punto o una coma nunca son miles. */
export function parseDecimal(raw: string): number | null {
    const text = raw.trim().replace(/[.,]$/, '').replace(',', '.');
    return /^(\d+(\.\d+)?|\.\d+)$/.test(text) ? Number(text) : null;
}

/** El valor guardado («850000.00», 850000) como se escribe en el campo («850000»). Vacío si no hay. */
export function moneyText(value: string | number | null | undefined): string {
    if (value === null || value === undefined || value === '') return '';
    const number = Number(value);
    if (!Number.isFinite(number)) return String(value);
    // Un número guardado con tres decimales (12.345) se leería como doce mil: con un cero al final sigue siendo decimal.
    return String(number).replace(/^(-?[1-9]\d{0,2}\.\d{3})$/, '$10');
}
