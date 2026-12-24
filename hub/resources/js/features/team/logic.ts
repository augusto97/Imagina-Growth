import type { Member, PendingInvitation, TeamSeats } from '@/api/types';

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

/** Dijo por qué no está o la app la puso en «Ausente» (0.88.0): se lee en vez de su último ingreso, que ahí no dice nada. */
export function steppedOut(m: Pick<Member, 'status'>): boolean {
    return m.status === 'pause' || m.status === 'lunch' || m.status === 'meeting' || m.status === 'absent';
}

export interface TeamSummary {
    people: number;
    online: number;
    twoFactor: number;
    teams: { name: string; count: number }[];
}

/**
 * El resumen del equipo (0.61.0): cuántas personas hay, cuántas atienden la bandeja ahora, cuántas tienen la
 * verificación en dos pasos y los equipos de la bandeja con cuántas personas tiene cada uno (de más a menos).
 */
export function teamSummary(members: readonly Pick<Member, 'two_factor_enabled' | 'online' | 'teams'>[]): TeamSummary {
    const teams = new Map<string, number>();
    for (const m of members) {
        for (const name of m.teams ?? []) teams.set(name, (teams.get(name) ?? 0) + 1);
    }
    return {
        people: members.length,
        online: members.filter((m) => m.online === true).length,
        twoFactor: members.filter((m) => m.two_factor_enabled).length,
        teams: [...teams.entries()].map(([name, count]) => ({ name, count })).sort((a, b) => b.count - a.count || a.name.localeCompare(b.name)),
    };
}

/** «Ana, Beto y Carla». */
export function listOf(names: readonly string[], locale: string): string {
    return new Intl.ListFormat(locale, { type: 'conjunction' }).format(names);
}

/** «Ana, Beto o Carla»: a cualquiera de estas personas. */
export function anyOf(names: readonly string[], locale: string): string {
    return new Intl.ListFormat(locale, { type: 'disjunction' }).format(names);
}
