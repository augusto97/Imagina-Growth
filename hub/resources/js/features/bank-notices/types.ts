/*
 * Avisos del banco (0.96.0, docs/diseno/correo-que-entra.md §5). Lo contestan `BankNoticesPresenter` y `BankPaymentPresenter`.
 */

export type BankPaymentState = 'open' | 'confirmed' | 'dismissed';
export type BankTargetKind = 'order' | 'link' | 'balance' | 'quote' | 'lead' | 'contact';
/** Cómo se confirma cuando no es el pago justo: una parte, pagado así, o ya estaba pagado y solo se anota. */
export type ConfirmAs = 'part' | 'whole' | 'already';

export interface BankPerson {
    id: string;
    name: string | null;
    can_open: boolean;
    /** Cómo termina su teléfono: distingue a dos con el mismo nombre. */
    phone_end: string | null;
    conversation_id: string | null;
}

/** Algo que espera un pago y puede ser este. */
export interface BankCandidate {
    kind: BankTargetKind;
    id: string;
    label: string;
    contact: BankPerson | null;
    /** Cuánto espera; null si no pide un valor (una venta abierta, una persona). */
    expects: string | null;
    since: string | null;
    /** Lo que llegó menos lo que espera; null si es justo. */
    difference: string | null;
    /** Cuánto se parece el nombre de quien pagó. */
    name: 'same' | 'likely' | 'unknown' | 'other' | null;
    /** El comprobante que mandó al chat dice lo mismo. */
    receipt: 'reference' | 'amount' | null;
    paid: boolean;
    agreed: boolean;
    /** Por qué no se puede confirmar desde aquí (la tienda no está conectada). */
    blocked: string | null;
    /** Lo que se le diría al cliente; null si no tiene un chat por dónde decírselo. */
    message: string | null;
}

export interface BankPayment {
    id: string;
    state: BankPaymentState | 'unread' | 'unproven';
    reason: string | null;
    amount: string | null;
    currency: string | null;
    paid_at: string;
    bank: string;
    payer: string | null;
    reference: string | null;
    maybe_same: { id: string; state: string; paid_at: string } | null;
    match: 'one' | 'several' | 'none' | null;
    candidates: BankCandidate[];
    target: { kind: BankTargetKind; id: string; label: string | null; contact: BankPerson | null } | null;
    outcome: 'paid' | 'part' | 'already' | 'noted' | null;
    auto: boolean;
    by: string | null;
    resolved_at: string | null;
    can_undo: boolean;
    /** Lo que sigue hecho en otra parte aunque se deshaga. */
    stays: 'order' | 'booking' | 'package' | null;
}

export interface BankSender {
    id: string;
    name: string;
    domain: string;
    last_read_at: string | null;
    read: number;
    auto: { on: boolean; offer: 'ready' | 'counting' | 'unsigned'; streak: number | null; needed: number; cap: string; off_reason: string | null; off_at: string | null };
}

/** Un aviso que falta enseñar (`unread`) o que no se pudo comprobar (`unproven`). */
export interface WaitingNotice {
    id: string;
    state: 'unread' | 'unproven';
    reason: string | null;
    domain: string;
    bank: string | null;
    from: string | null;
    from_name: string | null;
    to: string | null;
    subject: string | null;
    sent_at: string;
    text: boolean;
    /** El banco que ya se conoce y que tiene casi el mismo dominio. */
    like: string | null;
}

export interface BankSettings {
    can: { manage: boolean; see_all: boolean };
    currency: string;
    ready: boolean;
    boxes: { id: string; email: string | null; address: string | null; last_received_at: string | null }[];
    senders: BankSender[];
    waiting: WaitingNotice[];
}

/** Un dato del aviso y las palabras donde está, de la primera a la última. */
export const TEACH_FIELDS = ['amount', 'payer', 'time', 'reference'] as const;
export type TeachField = (typeof TEACH_FIELDS)[number];
export type Marks = Partial<Record<TeachField, [number, number]>>;

export interface NoticeWord {
    i: number;
    text: string;
    /** Va separada de la anterior. */
    spaced: boolean;
    /** Parece un valor. */
    amount: boolean;
}
export interface NoticeWords {
    subject: string | null;
    lines: NoticeWord[][];
}

/** Lo que se entendió de lo marcado. */
export interface TeachCheck {
    amount: string | null;
    currency: string | null;
    /** El valor se puede leer de dos maneras («1.250»): hay que decir cuál. */
    options: string[];
    payer: string | null;
    time: string | null;
    reference: string | null;
    /** Habla de una compra o un retiro: se pregunta si de verdad es plata que entró. */
    doubts: boolean;
}
