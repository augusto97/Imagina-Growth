import type { PendingInvitation, TeamSeats } from '@/api/types';

/* Reglas de «Equipo» sin React (se prueban con Vitest). */

/**
 * ¿Ya no cabe nadie más en el plan? (E20) Cuentan los miembros y las invitaciones pendientes, igual que
 * `TeamSeats::hasRoom` en el hub, que es quien decide al invitar.
 */
export function seatsFull(seats: TeamSeats | undefined): boolean {
    return seats !== undefined && seats.limit !== null && seats.used >= seats.limit;
}

/** ¿Se muestra «3 de 5 personas de tu plan»? Solo con límite. */
export function seatsLabel(seats: TeamSeats | undefined): { used: number; limit: number } | null {
    return seats !== undefined && seats.limit !== null ? { used: seats.used, limit: seats.limit } : null;
}

/** El «Revocar» que está cargando es solo el de la fila que se tocó (E21). */
export function isRevoking(pending: boolean, variables: string | undefined, id: string): boolean {
    return pending && variables === id;
}

/** Cuánto antes de vencer una invitación se avisa «Vence pronto». */
export const EXPIRES_SOON_MS = 48 * 3600 * 1000;

export type InvitationStatus = 'expired' | 'soon' | 'pending';

/** En qué va una invitación (A9): vencida (se puede reenviar), por vencer o al día. */
export function invitationStatus(inv: Pick<PendingInvitation, 'expires_at' | 'expired'>, now: number = Date.now()): InvitationStatus {
    const at = Date.parse(inv.expires_at);
    if (inv.expired === true || (!Number.isNaN(at) && at <= now)) return 'expired';
    return !Number.isNaN(at) && at - now <= EXPIRES_SOON_MS ? 'soon' : 'pending';
}

/** La invitación que está cargando en «Copiar enlace» o «Reenviar» es solo la de la fila que se tocó. */
export function busyInvitation(pending: boolean, variables: { id: string } | undefined, id: string): boolean {
    return pending && variables?.id === id;
}
