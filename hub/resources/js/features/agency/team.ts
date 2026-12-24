import type { AgencyRole } from '@/api/types';
import type { AgencyTeamAccount, AgencyTeamPerson } from './api';

/* Reglas de Agencia → Equipo sin React (0.87.0; se prueban con Vitest). */

export const AGENCY_ROLES: readonly AgencyRole[] = ['owner', 'member'];

/** La gente de la agencia por perfil; quien salió de un equipo y todavía entra va aparte, para decidirlo, y no se repite abajo. */
export function teamGroups(people: readonly AgencyTeamPerson[]): Record<AgencyRole | 'gone', AgencyTeamPerson[]> {
    return {
        gone: people.filter((p) => p.removed !== null),
        owner: people.filter((p) => p.removed === null && p.role === 'owner'),
        member: people.filter((p) => p.removed === null && p.role === 'member'),
    };
}

/** Cuántas personas faltan por decidir, solo en las agencias donde quien mira lo puede decidir. */
export function reviewCount(accounts: readonly AgencyTeamAccount[] | undefined): number {
    return (accounts ?? []).filter((a) => a.can_manage).reduce((n, a) => n + teamGroups(a.people).gone.length, 0);
}
