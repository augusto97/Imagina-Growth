import type { InboxNow, NowPerson, NowTeam, Transfer } from './now';

/** Ejemplos de «Ahora» como los contesta `Queries\InboxNow`. */
export const NOW = '2026-12-21T15:00:00.000Z';

/** Una hora hace tantos minutos. */
export const ago = (minutes: number): string => new Date(Date.parse(NOW) - minutes * 60_000).toISOString();

export const person = (id: string, name: string, over: Partial<NowPerson> = {}): NowPerson => ({
    id, name, me: false, status: 'available', back_at: null, online: true, version: 'v1', open: 0, waiting: 0, late: 0, since: null, ...over,
});

export const team = (id: string, name: string, over: Partial<NowTeam> = {}): NowTeam => ({ id, name, online: 1, waiting: 0, late: 0, since: null, ...over });

export const transfer = (over: Partial<Transfer> = {}): Transfer => ({
    id: 'itr_1', status: 'done', from: { id: 'usr_2', name: 'Laura' }, team: null, to: { id: 'usr_3', name: 'Pedro' }, by: { id: 'usr_9', name: 'Marta' },
    total: 12, position: 12, moved: 12, unplaced: 0, undone: 0, can_undo: true, at: ago(2), ...over,
});

export const inboxNow = (over: Partial<InboxNow> = {}): InboxNow => ({
    at: NOW,
    minutes: 15,
    waiting: { total: 0, late: 0, since: null, rows: [] },
    people: [person('usr_1', 'Ana', { me: true }), person('usr_2', 'Laura')],
    max_open: null,
    ownerless: { waiting: 0, late: 0, since: null },
    teams: [],
    online: 2,
    ai: { state: 'auto', reason: null, team_hours: false, alone: 0 },
    transfers: [],
    watch: { on: false, chats: 5, minutes: 15 },
    can: { status: true },
    ...over,
});
