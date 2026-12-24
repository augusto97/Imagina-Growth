import { useMemo } from 'react';
import { useMe } from '@/api/queries';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useInboxAgents } from '../api';
import { useInboxTeams } from '../routing';
import type { InboxAgent } from '../types';
import type { Mate } from './names';

/** Alguien de la lista de «@», con lo que ayuda a elegir: en qué anda o cuántas personas son. */
export interface MateOption extends Mate {
    person?: InboxAgent;
    members?: number;
}

/** El hub compara los nombres así (`NoteMentions`): sin espacios de más. */
const tidy = (name: string) => name.replace(/\s+/g, ' ').trim();

/**
 * A quién puede nombrar quien escribe: los demás que atienden y los equipos donde hay alguien más. Los equipos se piden solo si se va a
 * nombrar a alguien (`wanted`) y hay a quién: una persona sola en su negocio no tiene nada de esto.
 *
 * `loading`: todavía no se sabe quiénes son. «Enviar» espera ese instante para que un nombre no le llegue al cliente.
 */
export function useMates(wanted: boolean): { mates: MateOption[]; loading: boolean } {
    const { workspace } = useWorkspace();
    const me = useMe().data?.user.id;
    const agents = useInboxAgents(workspace.id, false);
    const people = agents.data?.data;
    const others = useMemo(() => (me === undefined ? [] : (people ?? []).filter((p) => p.id !== me)), [people, me]);
    const asks = wanted && others.length > 0;
    const teams = useInboxTeams(workspace.id, asks);
    const groups = teams.data?.data;
    const mates = useMemo<MateOption[]>(() => {
        if (others.length === 0) return [];
        return [
            ...others.map((p) => ({ id: p.id, name: tidy(p.name), kind: 'user' as const, person: p })),
            ...(groups ?? [])
                .filter((team) => team.members.some((m) => m.id !== me))
                .map((team) => ({ id: team.id, name: tidy(team.name), kind: 'team' as const, members: team.members.length })),
        ].filter((m) => m.name !== '');
    }, [others, groups, me]);
    // Si una consulta falla no se detiene a nadie: se sigue con lo que se sabe.
    const waits = (q: { isLoading: boolean; failureCount: number }) => q.isLoading && q.failureCount === 0;
    return { mates, loading: wanted && (waits(agents) || (asks && waits(teams))) };
}
