import { expect, it } from 'vitest';
import { inboxKeys } from '@/features/inbox/api';
import { teamAvailability, teamKeys, type InboxTeam } from '@/features/inbox/routing';
import { onlineIn, peopleKeys } from './people';

// `people.ts` no trae la bandeja; si allá cambia dónde se guarda algo, aquí se nota.
it('las personas, los equipos y el chat son los de la bandeja: una sola memoria', () => {
    expect(peopleKeys.agents('ws_1')).toEqual(inboxKeys.agents('ws_1'));
    expect(peopleKeys.teams('ws_1')).toEqual(teamKeys.list('ws_1'));
    expect(peopleKeys.chat('ws_1', 'cv_1')).toEqual(inboxKeys.detail('ws_1', 'cv_1'));
    const team = { id: 'itm_1', name: 'Soporte', members: [{ id: 'usr_1', online: true }, { id: 'usr_2', online: false }] } as unknown as InboxTeam;
    expect(onlineIn(team)).toBe(teamAvailability(team).online);
});
