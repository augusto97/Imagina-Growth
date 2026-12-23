import { isApiError } from '@/lib/api';
import { parseAmount } from '@/lib/money';
import type { ChargeResult, PaymentLink, PaymentLinkStatus } from './api';

/*
 * Cobros (0.51.0), lógica pura: el estado de la tarjeta de Conexiones, la vigencia y qué hacer
 * con un enlace que se creó pero no salió por el chat.
 */

/** Cuánto dura el enlace, en horas (el servidor acepta de 1 a 720). */
export const CHARGE_HOURS = [24, 72, 168, 720] as const;
export const DEFAULT_CHARGE_HOURS = 72;
export const MAX_CONCEPT = 120;

export type ChargeProblem = 'concept' | 'amount' | null;

export function chargeProblem(concept: string, amount: string): ChargeProblem {
    if (concept.trim() === '' || concept.trim().length > MAX_CONCEPT) return 'concept';
    if (parseAmount(amount) === null) return 'amount';
    return null;
}

/**
 * De qué es un cobro sin repetirlo: el anticipo y el saldo de una cita ya llegan como «Anticipo · Clase por horas» (0.82.0) y la
 * pantalla pone la etiqueta delante.
 */
export function conceptOf(kind: string | undefined, concept: string): string {
    return kind === 'deposit' || kind === 'balance' ? concept.replace(/^(Anticipo|Saldo) · /, '') : concept;
}

/** El color del estado: pagado en verde, pendiente en ámbar, vencido o anulado en gris. */
export function linkTone(status: PaymentLinkStatus): 'success' | 'warning' | 'secondary' {
    if (status === 'paid') return 'success';
    if (status === 'pending') return 'warning';
    return 'secondary';
}

/**
 * Un enlace que se creó y no salió por el chat (fuera de la hora legal, ventana cerrada…): la respuesta de error trae el
 * enlace para copiarlo. null si el error no lo trae.
 */
export function unsentLink(error: unknown): PaymentLink | null {
    if (!isApiError(error)) return null;
    const body = error.body as Partial<ChargeResult> | null;
    const link = body?.link;
    return link && typeof link.url === 'string' && link.url !== '' ? link : null;
}

/** Lo que pagó en total: lo que queda y lo que se le devolvió después a medias (0.84.0). */
export function paidInAll(left: string | null | undefined, refunded: string | null | undefined): string {
    return String(Number(left ?? 0) + Number(refunded ?? 0));
}

/** Lo cobrado de la persona: la suma de lo pagado y cuántos enlaces siguen pendientes. */
export function chargeTotals(links: PaymentLink[]): { paid: number; pending: number } {
    return links.reduce(
        (acc, l) => ({
            paid: acc.paid + (l.status === 'paid' ? Number(l.paid_amount ?? l.amount) || 0 : 0),
            pending: acc.pending + (l.status === 'pending' ? 1 : 0),
        }),
        { paid: 0, pending: 0 },
    );
}
