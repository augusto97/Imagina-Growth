import type { BankCandidate, BankPayment, ConfirmAs, Marks, TeachField } from './types';

/*
 * La lógica pura de «Avisos del banco» (0.96.0).
 */

export const BANK_VIEWS = ['open', 'confirmed', 'dismissed'] as const;
export type BankView = (typeof BANK_VIEWS)[number];
const VIEW_PARAM: Record<BankView, string | null> = { open: null, confirmed: 'confirmados', dismissed: 'descartados' };

export const viewOf = (param: string | null): BankView => BANK_VIEWS.find((v) => VIEW_PARAM[v] === param) ?? 'open';
export const viewParam = (view: BankView): string | null => VIEW_PARAM[view];

/** El que se propone: solo si hay uno claro. Con varios no se marca ninguno. */
export const proposedOf = (p: Pick<BankPayment, 'match' | 'candidates'>): BankCandidate | null => (p.match === 'one' ? (p.candidates[0] ?? null) : null);

const cents = (value: string | null): number => Math.round(Number(value ?? 0) * 100);

/** Cuánto falta (negativo: sobra) con este pago; null si es justo o si no espera un valor. */
export function gapOf(amount: string | null, c: Pick<BankCandidate, 'expects' | 'paid'>): string | null {
    if (c.expects === null || c.paid) return null;
    const gap = cents(c.expects) - cents(amount);
    return gap === 0 ? null : (gap / 100).toFixed(2);
}

/**
 * Lo que hay que decidir antes de confirmarlo ahí. `part`: llegó menos y hay que decir si es una parte (los pedidos y los enlaces no llevan la
 * cuenta de lo que falta; el saldo de una cita y una cotización, sí). `already`: ya estaba pagado y solo se anota que es ese.
 */
export function needs(amount: string | null, c: Pick<BankCandidate, 'kind' | 'expects' | 'paid'>): 'part' | 'already' | null {
    if (c.paid) return 'already';
    const gap = gapOf(amount, c);
    return gap !== null && Number(gap) > 0 && (c.kind === 'order' || c.kind === 'link') ? 'part' : null;
}

/** Se confirma con un toque: es el propuesto, justo, sin nada que decidir. */
export const oneTouch = (p: Pick<BankPayment, 'amount' | 'match' | 'candidates' | 'maybe_same'>): BankCandidate | null => {
    const c = proposedOf(p);
    return c !== null && c.blocked === null && p.maybe_same === null && gapOf(p.amount, c) === null && !c.paid ? c : null;
};

/** Por qué se propone, de lo que más pesa a lo que menos: textos en `bankNotices.why`. */
export function whyKeys(c: BankCandidate): string[] {
    return [
        c.receipt === 'reference' ? 'receiptReference' : c.receipt === 'amount' ? 'receiptAmount' : null,
        c.name === 'same' ? 'nameSame' : c.name === 'likely' ? 'nameLikely' : c.name === 'other' ? 'nameOther' : null,
    ].filter((k) => k !== null);
}

/** Cómo mandar `as` al confirmar: solo lo que hace falta. */
export const asOf = (need: ReturnType<typeof needs>, picked: 'part' | 'whole' | null): ConfirmAs | undefined => (need === 'already' ? 'already' : need === 'part' ? (picked ?? undefined) : undefined);

/** El filtro de Gmail para reenviar solo lo que escribe el banco. */
export const bankFilter = (from: string): string => `from:(${from.trim().toLowerCase()})`;

/** De quién escribe el banco sirve un correo completo o su dominio («@banco.example»). */
export const looksLikeSender = (from: string): boolean => /^([^\s@()]+)?@?[^\s@()]+\.[a-z]{2,}$/i.test(from.trim());

/** Lo marcado, sin un dato. */
export const without = (marks: Marks, field: TeachField): Marks => Object.fromEntries(Object.entries(marks).filter(([f]) => f !== field));

/**
 * Tocar una palabra: la primera vez marca esa sola; otra después (o antes) alarga hasta ahí; tocar la única marcada la quita. El valor siempre es
 * una palabra.
 */
export function touchWord(marks: Marks, field: TeachField, i: number): Marks {
    const at = marks[field];
    const rest = without(marks, field);
    if (field === 'amount') return at?.[0] === i ? rest : { ...rest, amount: [i, i] };
    if (at === undefined) return { ...rest, [field]: [i, i] };
    if (at[0] === i && at[1] === i) return rest;
    // Dentro de lo marcado: se empieza otra vez desde esa palabra.
    if (i >= at[0] && i <= at[1]) return { ...rest, [field]: [i, i] };
    return { ...rest, [field]: i < at[0] ? [i, at[1]] : [at[0], i] };
}

/** De qué dato es una palabra. */
export function fieldAt(marks: Marks, i: number): TeachField | null {
    for (const [field, at] of Object.entries(marks) as [TeachField, [number, number]][]) {
        if (i >= at[0] && i <= at[1]) return field;
    }
    return null;
}
