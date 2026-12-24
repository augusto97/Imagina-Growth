import { ApiError } from '@/lib/api';
import type { PersonQuality, ScoreRow, TeamQuality, TopicScore } from './quality';

/* Ejemplos de «Calidad» como los contesta `TeamQualityController`, y un hub de mentira que los cambia como él. */

const AT = '2026-12-20T15:00:00.000Z';

const topicId = (name: string) => `act_${name.normalize('NFD').toLowerCase().replace(/\W/g, '')}`;
export const topic = (name: string, over: Partial<TopicScore> = {}): TopicScore => ({ id: topicId(name), name, chats: 3, average: 4.67, low: 0, ...over });

export const personQuality = (id: string, name: string, over: Partial<PersonQuality> = {}): PersonQuality => ({ id, name, me: false, chats: 8, average: 3.88, low: 0, excluded: 0, good: [], help: [], ...over });

type RowChange = Partial<Omit<ScoreRow, 'can'>> & { can?: Partial<ScoreRow['can']> };

/** Una nota de Laura en el chat de Camila, vista por quien administra. */
export const scoreRow = (id: string, { can, ...over }: RowChange = {}): ScoreRow => ({
    id,
    at: AT,
    person: { id: 'usr_laura', name: 'Laura Restrepo', me: false, member: true },
    score: 2,
    low: true,
    reason: 'Le dijo que no se podía sin revisar el caso.',
    resolution: 'unresolved',
    topic: 'Garantías',
    quote: { id: 'msg_1', who: 'person', name: 'Laura Restrepo', text: 'Eso ya no se puede cambiar', at: AT },
    counted: true,
    excluded: null,
    comment: null,
    recheck: null,
    conversation: { id: 'cnv_1', open: true, contact: 'Camila Ortiz' },
    ...over,
    can: { comment: false, edit: false, remove: false, reply: false, count: false, recheck: false, ...can },
});

export const teamQuality = (over: Partial<TeamQuality> = {}): TeamQuality => ({
    manages: true, people_see: false, can_change: true, min_chats: 5, scoring: true, pending: 0, people: [], without: [], rechecks: [], comments: { total: 0, open: 0 }, ...over,
});

/** Lo que hace el hub con cada cambio, para que las pruebas lean el resultado y no un guion. `me`: quién pide. */
export function qualityHub(me: string, team: TeamQuality, rows: ScoreRow[]) {
    const all = new Map([...team.rechecks, ...rows].map((r) => [r.id, r]));
    const hub = {
        team,
        /** Lo que contesta mal, si algo. */
        fails: null as ApiError | null,
        rows: () => [...all.values()],
        row: (id: string) => {
            const row = all.get(id);
            if (row === undefined) throw new ApiError(404, 'not_found', 'No existe');
            return row;
        },
        put: (id: string, over: RowChange) => {
            const row = hub.row(id);
            const now = { ...row, ...over, can: { ...row.can, ...over.can } };
            all.set(id, now);
            hub.team = { ...hub.team, rechecks: hub.team.rechecks.map((r) => (r.id === id ? now : r)).filter((r) => r.recheck?.status === 'asked') };
            return { data: now };
        },
        /** `path`: lo que sigue de `inbox/quality/`. */
        get: (path: string) => {
            const [route = '', query = ''] = path.split('?');
            const params = new URLSearchParams(query);
            const page = (list: ScoreRow[]) => ({ data: list, next_before: null });
            const one = /^scores\/(\w+)$/.exec(route)?.[1];
            if (one !== undefined) return { data: hub.row(one) };
            if (route === 'comments') return page(hub.rows().filter((r) => r.comment !== null && r.person?.id === me));
            const of = /^people\/(\w+)\/chats$/.exec(route)?.[1];
            if (of === undefined) return { data: hub.team };
            return page(hub.rows().filter((r) => r.person?.id === of && (!params.has('low') || r.low) && (!params.has('topic') || topicId(r.topic ?? '') === params.get('topic'))));
        },
        send: (method: 'post' | 'put' | 'delete', path: string, body: { text?: string; counted?: boolean; note?: string; people_see?: boolean } = {}) => {
            if (hub.fails !== null) throw hub.fails;
            if (path === 'settings') {
                hub.team = { ...hub.team, people_see: body.people_see === true };
                return { data: { people_see: hub.team.people_see } };
            }
            const [, id = '', what = ''] = /^scores\/(\w+)\/(.+)$/.exec(path) ?? [];
            const row = hub.row(id);
            switch (`${method} ${what}`) {
                case 'put comment':
                    return hub.put(id, { comment: { text: body.text ?? '', by: 'Ana', me: true, at: AT, reply: null }, can: { comment: false, edit: true, remove: true } });
                case 'delete comment':
                    return hub.put(id, { comment: null, can: { comment: true, edit: false, remove: false } });
                case 'put reply':
                    hub.team = { ...hub.team, comments: { ...hub.team.comments, open: hub.team.comments.open - 1 } };
                    return hub.put(id, { comment: row.comment && { ...row.comment, reply: { text: body.text ?? '', at: AT } }, can: { reply: false } });
                case 'put counted':
                    return hub.put(id, {
                        counted: body.counted === true, excluded: body.counted === true ? null : { by: 'Ana', me: true, at: AT },
                        recheck: row.recheck?.status === 'asked' && body.counted === false ? { ...row.recheck, status: 'removed', by: 'Ana' } : row.recheck,
                    });
                case 'post recheck':
                    return hub.put(id, { recheck: { status: 'asked', note: body.note ?? null, at: AT, by: null }, can: { recheck: false } });
                case 'post recheck/keep':
                    return hub.put(id, { recheck: row.recheck && { ...row.recheck, status: 'kept', by: 'Ana' } });
                default:
                    throw new ApiError(404, 'not_found', `${method} ${path}`);
            }
        },
    };
    return hub;
}

export type QualityHub = ReturnType<typeof qualityHub>;
