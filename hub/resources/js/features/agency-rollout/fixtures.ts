import type { ChangedPart, ClientDetail, ClientUnit, Rollout, RolloutClient, RolloutRow, RolloutTableData } from './types';

/* Una plantilla «Recordatorio de cita» y los clientes de una agencia, para las pruebas de «Llevar a mis clientes». */

export const unit = (over: Partial<ClientUnit> = {}): ClientUnit => ({
    unit: 'main',
    kind: 'flow',
    name: 'Recordatorio de cita',
    state: 'update',
    why: null,
    version: 1,
    changed: false,
    own: false,
    deleted: false,
    piece: 'fl_1',
    maybe: null,
    rollout: null,
    uses: null,
    ...over,
});

export const client = (id: string, name: string, units: Partial<ClientUnit>[] = [{}], over: Partial<RolloutClient> = {}): RolloutClient => {
    const all = units.map((u) => unit(u));
    return { id, name, state: all[0]?.state ?? 'missing', has: all.some((u) => u.version !== null), origin: false, units: all, ...over };
};

export const part = (over: Partial<ChangedPart> = {}): ChangedPart => ({
    key: 'node/m1/text',
    group: 'steps',
    change: 'changed',
    text: 'Cambia el mensaje 1',
    show: 'text',
    before: 'Hola, tu cita es mañana.',
    after: 'Hola, tu cita es mañana. ¿Vienes?',
    ...over,
});

export const detail = (over: Partial<ClientDetail> = {}): ClientDetail => ({
    client: { id: 'ws_dental', name: 'Dental Norte' },
    unit: 'main',
    kind: 'flow',
    version: 1,
    latest: 2,
    piece: { id: 'fl_1', name: 'Recordatorio de cita' },
    mine: [part({ key: 'name', text: 'Cambia cuánto espera antes del mensaje 1', show: 'none', before: null, after: null })],
    brings: [part()],
    kept: [],
    merge: { ok: true, why: null, notes: [], changes: [part()] },
    replace: { ok: true, why: null, notes: [], changes: [part()] },
    uses: null,
    people: null,
    ...over,
});

export const table = (clients: RolloutClient[], over: Partial<RolloutTableData> = {}): RolloutTableData => ({
    template: { id: 'atp_1', name: 'Recordatorio de cita', kind: 'flow', version: 2, saved_at: '2026-12-10T15:00:00Z', source: { id: 'ws_spa', name: 'Spa Azul' } },
    units: [{ unit: 'main', kind: 'flow', name: 'Recordatorio de cita' }],
    clients,
    changes: [{ from: 1, clients: clients.length, summary: ['Cambia el mensaje 1'], rows: [part()] }],
    checking: false,
    rollouts: [],
    ...over,
});

export const row = (over: Partial<RolloutRow> = {}): RolloutRow => ({
    unit: 'main',
    kind: 'flow',
    action: 'update',
    status: 'draft',
    doing: null,
    piece: 'fl_1',
    name: 'Recordatorio de cita',
    kept: [],
    notes: [],
    error: null,
    ask: null,
    ask_text: null,
    can_undo: true,
    can_publish: true,
    applied_at: '2026-12-10T15:00:00Z',
    published_at: null,
    undone_at: null,
    ...over,
});

export const rollout = (over: Partial<Rollout> = {}): Rollout => ({
    id: 'aro_1',
    name: 'Recordatorio de cita',
    kind: 'flow',
    version: 2,
    publish: false,
    summary: ['Cambia el mensaje 1'],
    template: 'atp_1',
    by: 'Ana Gómez',
    created_at: '2026-12-10T15:00:00Z',
    undo_until: '2026-12-17T15:00:00Z',
    busy: false,
    counts: { total: 1, doing: 0, draft: 1, waiting: 0, live: 0, failed: 0, skipped: 0, undone: 0 },
    publishable: 1,
    clients: [{ id: 'ws_dental', name: 'Dental Norte', pieces: [row()] }],
    ...over,
});
