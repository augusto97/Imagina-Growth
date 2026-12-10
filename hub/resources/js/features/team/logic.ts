import type { TeamSeats } from '@/api/types';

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
