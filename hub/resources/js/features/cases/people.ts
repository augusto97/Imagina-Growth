import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import type { PersonStatus } from '@/features/inbox/teamStatus';
import { api } from '@/lib/api';

/*
 * Quién puede encargarse de un caso (0.91.0): las personas y los equipos de la bandeja, con la misma memoria (`inboxKeys.agents` y
 * `teamKeys.list`; lo cuida `people.test.ts`). Se leen aquí para que «Casos», la ficha y ⌘K no bajen la bandeja entera con sus textos.
 */

export interface CasePerson extends PersonStatus {
    id: string;
    name: string;
}

export interface CaseTeam {
    id: string;
    name: string;
    members: { id: string; online: boolean }[];
}

export const peopleKeys = {
    agents: (ws: string) => ['ws', ws, 'inbox', 'agents'] as const,
    teams: (ws: string) => ['ws', ws, 'inbox', 'teams'] as const,
    /** El chat de un caso: su franja cambia con él. */
    chat: (ws: string, id: string) => ['ws', ws, 'inbox', 'conversation', id] as const,
};

export function useCasePeople(ws: string, enabled = true) {
    return useQuery({
        queryKey: peopleKeys.agents(ws),
        queryFn: ({ signal }) => api.get<{ data: CasePerson[] }>(`${wsPath(ws)}/inbox/agents`, signal),
        enabled,
        placeholderData: keepPreviousData,
        staleTime: 30_000,
    });
}

export function useCaseTeams(ws: string, enabled = true) {
    return useQuery({
        queryKey: peopleKeys.teams(ws),
        queryFn: ({ signal }) => api.get<{ data: CaseTeam[] }>(`${wsPath(ws)}/inbox/teams`, signal),
        enabled,
        placeholderData: keepPreviousData,
        staleTime: 30_000,
    });
}

/** Cuántas personas del equipo pueden atender ahora. */
export const onlineIn = (team: CaseTeam): number => team.members.filter((m) => m.online).length;
