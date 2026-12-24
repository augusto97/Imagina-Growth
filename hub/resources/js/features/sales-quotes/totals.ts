/*
 * Las cuentas de una cotización mientras se escribe (0.92.0, docs/diseno/venta-en-el-chat.md §2.1). La que vale es la del hub
 * (`QuoteTotals`): esta hace lo mismo para que el total cambie al instante, y las dos pasan los mismos casos
 * (`tests/fixtures/sales-quotes/totals.json`). Con enteros exactos (`bigint`), nunca con `number`.
 */

export interface QuoteLineInput {
    /** «2.5»: hasta tres decimales. */
    quantity: string;
    /** Lo que vale cada unidad, «159900» o «99.90». null = falta el precio, que no es lo mismo que «0» (sin costo). */
    price: string | null;
    discount_type: 'percent' | 'amount';
    discount: string | null;
    /** El impuesto de este renglón si no es el de la cotización («0» = no lleva). */
    tax_rate: string | null;
    optional: boolean;
    chosen: boolean;
}

export interface QuoteTermsInput {
    currency: string;
    taxes: 'none' | 'included' | 'added';
    tax_rate: string | null;
    deposit_type: 'none' | 'percent' | 'amount';
    deposit: string | null;
}

export interface QuoteLineTotals {
    gross: string | null;
    discount: string | null;
    /** Lo que vale el renglón: es lo que se suma. */
    net: string | null;
    counts: boolean;
    /** Solo en los opcionales: lo que cambia el total al ponerlo o quitarlo. */
    change: string | null;
}

export interface QuoteTotals {
    lines: QuoteLineTotals[];
    subtotal: string;
    saved: string;
    taxes: Array<{ rate: string; base: string; amount: string }>;
    tax: string;
    total: string;
    deposit: string;
    balance: string;
    /** Cuántos renglones no tienen precio: con uno solo no se puede mandar. */
    missing: number;
    complete: boolean;
}

/** Los topes de `QuoteLine` y `QuoteTerms`. */
export const QUOTE_LIMITS = { quantity: 999_999.999, price: 9_999_999_999.99, total: '999999999999.99' } as const;

/** Monedas que se cobran sin decimales (`OrderActions::decimals`). */
const WHOLE = ['COP', 'CLP', 'PYG'];

type Net = bigint | null;

export function quoteTotals(lines: QuoteLineInput[], terms: QuoteTermsInput): QuoteTotals {
    const places = WHOLE.includes(terms.currency) ? 0 : 2;
    /** De centavos a la unidad de la moneda, como «159900.00». */
    const text = (value: bigint): string => (places === 0 ? `${value}.00` : `${value / 100n}.${String(value % 100n).padStart(2, '0')}`);
    const unit = 10n ** BigInt(2 - places);

    const rows = lines.map((line) => {
        if (line.price === null) return { gross: null, discount: null, net: null };
        // Cantidad con tres decimales por precio con dos: cinco. Se redondea el renglón, no el precio de cada uno.
        const gross = half(scaled(line.quantity, 3) * scaled(line.price, 2), 10n ** BigInt(5 - places));
        const off = scaled(line.discount, 2);
        const wanted = line.discount_type === 'percent' ? half(gross * off, 10_000n) : half(off, unit);
        const discount = wanted > gross ? gross : wanted;
        return { gross, discount, net: gross - discount };
    });

    const sum = (flipped: number | null) => {
        let subtotal = 0n;
        const bases = new Map<bigint, bigint>();
        lines.forEach((line, i) => {
            const net: Net = rows[i]?.net ?? null;
            const chosen = i === flipped ? !line.chosen : line.chosen;
            if (net === null || (line.optional && !chosen)) return;
            subtotal += net;
            const rate = scaled(line.tax_rate ?? terms.tax_rate, 2);
            if (terms.taxes !== 'none' && rate > 0n) bases.set(rate, (bases.get(rate) ?? 0n) + net);
        });
        const taxes = [...bases]
            .sort(([a], [b]) => (a < b ? 1 : -1))
            .map(([rate, base]) => ({ rate, base, amount: half(base * rate, terms.taxes === 'included' ? 10_000n + rate : 10_000n) }));
        const tax = taxes.reduce((all, t) => all + t.amount, 0n);
        return { subtotal, taxes, tax, total: terms.taxes === 'added' ? subtotal + tax : subtotal };
    };

    const { subtotal, taxes, tax, total } = sum(null);
    const part = terms.deposit_type === 'none' ? 0n : terms.deposit_type === 'percent' ? up(total * scaled(terms.deposit, 2), 10_000n) : up(scaled(terms.deposit, 2), unit);
    const deposit = part > total ? total : part;
    const missing = rows.filter((r) => r.net === null).length;

    return {
        lines: lines.map((line, i) => {
            const row = rows[i] ?? { gross: null, discount: null, net: null };
            const other = line.optional && row.net !== null ? sum(i).total - total : null;
            return {
                gross: row.gross === null ? null : text(row.gross),
                discount: row.discount === null ? null : text(row.discount),
                net: row.net === null ? null : text(row.net),
                counts: !line.optional || line.chosen,
                change: other === null ? null : text(other < 0n ? -other : other),
            };
        }),
        subtotal: text(subtotal),
        saved: text(lines.reduce((all, line, i) => all + (!line.optional || line.chosen ? (rows[i]?.discount ?? 0n) : 0n), 0n)),
        taxes: taxes.map((t) => ({ rate: rateText(t.rate), base: text(t.base), amount: text(t.amount) })),
        tax: text(tax),
        total: text(total),
        deposit: text(deposit),
        balance: text(total - deposit),
        missing,
        complete: missing === 0 && lines.length > 0 && total * unit <= scaled(QUOTE_LIMITS.total, 2),
    };
}

/** «2.5» con tres decimales → 2500n. Vacío o a medio escribir («12.») cuenta como lo que ya se escribió. */
function scaled(value: string | null, digits: number): bigint {
    const [whole = '', decimals = ''] = (value ?? '').split('.');
    if (!/^\d*$/.test(whole) || !/^\d*$/.test(decimals)) return 0n;
    return BigInt((whole || '0') + decimals.slice(0, digits).padEnd(digits, '0'));
}

function half(value: bigint, by: bigint): bigint {
    return (value * 2n + by) / (by * 2n);
}

function up(value: bigint, by: bigint): bigint {
    return (value + by - 1n) / by;
}

/** 1900n → «19», 825n → «8.25». */
function rateText(rate: bigint): string {
    return String(Number(rate) / 100);
}
