import { isApiError } from '@/lib/api';
import type { ChargeResult, PaymentLink, PaymentLinkStatus } from './api';

/*
 * Cobros (0.51.0), lógica pura: el estado de la tarjeta de Conexiones, el monto escrito a mano, la vigencia y qué hacer
 * con un enlace que se creó pero no salió por el chat.
 */

/** Cuánto dura el enlace, en horas (el servidor acepta de 1 a 720). */
export const CHARGE_HOURS = [24, 72, 168, 720] as const;
export const DEFAULT_CHARGE_HOURS = 72;
export const MAX_CONCEPT = 120;

/**
 * El monto como lo escribe la gente: «150.000», «150000», «1.250.000,50» o «99.90». Un punto o una coma seguidos de
 * grupos de tres cifras son miles; si están los dos, el último es el decimal. null si no es un monto mayor que cero.
 */
export function parseAmount(raw: string): number | null {
    const text = raw.replace(/[\s$]/g, '');
    if (text === '' || !/^[0-9.,]+$/.test(text)) return null;
    let normalized: string;
    const dot = text.lastIndexOf('.');
    const comma = text.lastIndexOf(',');
    if (dot >= 0 && comma >= 0) {
        const decimal = dot > comma ? '.' : ',';
        const thousands = decimal === '.' ? ',' : '.';
        normalized = text.split(thousands).join('').replace(decimal, '.');
    } else if (/^\d{1,3}([.,]\d{3})+$/.test(text)) {
        normalized = text.replace(/[.,]/g, '');
    } else {
        normalized = text.replace(',', '.');
    }
    if ((normalized.match(/\./g) ?? []).length > 1) return null;
    const value = Number(normalized);
    if (!Number.isFinite(value) || value <= 0) return null;
    return Math.round(value * 100) / 100;
}

export type ChargeProblem = 'concept' | 'amount' | null;

export function chargeProblem(concept: string, amount: string): ChargeProblem {
    if (concept.trim() === '' || concept.trim().length > MAX_CONCEPT) return 'concept';
    if (parseAmount(amount) === null) return 'amount';
    return null;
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
