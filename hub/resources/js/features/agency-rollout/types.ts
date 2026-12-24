import type { PortableKind } from '@/features/agency/api';

/* «Llevar a mis clientes» (0.94.0, docs/diseno/para-la-agencia.md §2): lo que contesta `AgencyRolloutController` en el hub. */

/** Una plantilla es una pieza o un kit con varias. */
export type TemplateKind = PortableKind | 'kit';

/** Cómo está una pieza en un cliente (`RolloutTable`). */
export type UnitState = 'update' | 'changed' | 'missing' | 'current' | 'draft' | 'waiting' | 'running' | 'blocked' | 'detached' | 'lookalike' | 'checking';

/** Qué se le hace: ponerla al día, sumarle lo nuevo a lo suyo, poner la nueva o agregarla. */
export type RolloutAction = 'update' | 'merge' | 'replace' | 'add';

/**
 * Algo que cambia, en palabras (`PieceWords`). `show` dice cómo se lee el antes y el después: un texto, un ajuste del agente o algo que el
 * panel ya sabe describir en su editor (un paso, cuándo empieza, la meta, una condición, cuándo sale una ventana).
 */
export interface ChangedPart {
    /** En un kit, de cuál de sus piezas es. */
    unit?: string;
    piece?: string;
    key: string;
    group: string;
    change: 'added' | 'changed' | 'removed';
    text: string;
    show: 'text' | 'setting' | 'step' | 'trigger' | 'goal' | 'rule' | 'targeting' | 'none';
    kind?: string;
    fields?: string[];
    before: unknown;
    after: unknown;
}

export interface ClientUnit {
    unit: string;
    kind: PortableKind;
    name: string;
    state: UnitState;
    /** Por qué no se puede, en palabras. */
    why: string | null;
    version: number | null;
    changed: boolean;
    /** El agente que ese negocio armó por su lado, sin venir de esta plantilla. */
    own: boolean;
    /** Ese cliente la borró. */
    deleted: boolean;
    piece: string | null;
    /** Una que se parece y nadie ha dicho si es la misma. */
    maybe: { id: string; name: string } | null;
    /** El envío que la tiene en camino o por publicar. */
    rollout: string | null;
    /** Qué usa ese grupo en su cuenta («2 campañas y 1 automatización»). */
    uses: string | null;
}

export interface RolloutClient {
    id: string;
    name: string;
    state: UnitState;
    /** Ya tiene algo de esta plantilla. */
    has: boolean;
    /** De aquí salió. */
    origin: boolean;
    units: ClientUnit[];
}

/** Qué cambia para quienes tienen esa versión. */
export interface VersionChanges {
    from: number;
    clients: number;
    summary: string[];
    rows: ChangedPart[];
}

export interface TemplateHead {
    id: string;
    name: string;
    kind: TemplateKind;
    version: number;
    saved_at: string | null;
    source: { id: string; name: string } | null;
}

export interface RolloutTableData {
    template: TemplateHead;
    units: { unit: string; kind: PortableKind; name: string }[];
    clients: RolloutClient[];
    changes: VersionChanges[];
    /** Faltan clientes por comparar: se vuelve a preguntar. */
    checking: boolean;
    rollouts?: RolloutHead[];
}

/** Cómo quedaría de una de las dos formas. */
export interface Outcome {
    ok: boolean;
    why: string | null;
    notes: string[];
    changes: ChangedPart[];
}

export interface ClientDetail {
    client: { id: string; name: string };
    unit: string;
    kind: PortableKind;
    version: number | null;
    latest: number;
    piece: { id: string; name: string } | null;
    /** Lo que cambió ese cliente. */
    mine: ChangedPart[];
    /** Lo que trae la mejora. */
    brings: ChangedPart[];
    /** Lo que cambiaron los dos: se queda lo suyo. */
    kept: ChangedPart[];
    merge: Outcome | null;
    replace: Outcome | null;
    uses: string | null;
    used_in?: { kind: string; name: string }[];
    people: { now: number; merge: number | null; replace: number | null } | null;
}

export type RowStatus = 'pending' | 'draft' | 'waiting' | 'live' | 'failed' | 'skipped' | 'undone';

export interface RolloutRow {
    unit: string;
    kind: PortableKind;
    action: RolloutAction;
    status: RowStatus;
    doing: 'apply' | 'publish' | 'undo' | null;
    piece: string | null;
    name: string | null;
    kept: string[];
    notes: string[];
    error: string | null;
    ask: 'changed_since' | 'turned_on' | null;
    ask_text: string | null;
    can_undo: boolean;
    can_publish: boolean;
    applied_at: string | null;
    published_at: string | null;
    undone_at: string | null;
}

export interface RolloutHead {
    id: string;
    name: string;
    kind: TemplateKind;
    version: number;
    publish: boolean;
    summary: string[];
    template: string | null;
    by: string | null;
    created_at: string;
    undo_until: string;
    busy: boolean;
    counts: Partial<Record<RowStatus | 'total' | 'doing', number>>;
}

export interface Rollout extends RolloutHead {
    counts: Record<Exclude<RowStatus, 'pending'> | 'total' | 'doing', number>;
    /** En cuántos la publicaría «Publicarla en los que están igual». */
    publishable: number;
    clients: { id: string; name: string; pieces: RolloutRow[] }[];
}

/** Lo que un cliente tiene de la agencia. */
export interface ClientPiece {
    template: { id: string; name: string; kind: TemplateKind; version: number };
    unit: string;
    kind: PortableKind;
    piece: { id: string; name: string } | null;
    version: number;
    state: 'deleted' | 'detached' | 'waiting' | 'draft' | 'behind' | 'current';
    changed: boolean;
    origin: boolean;
}

/** Lo que se lleva desde su propio editor. */
export type CarryKind = Exclude<PortableKind, 'campaign'>;

/** Una plantilla que tiene la pieza que se está editando. `news`: la pieza tiene algo que la plantilla no; `behind`: le falta la última versión. */
export interface CarryTemplate {
    id: string;
    name: string;
    kind: PortableKind;
    version: number;
    behind: boolean;
    installed: number;
    news: boolean;
}

/** `others`: cuántos clientes más tiene la agencia. */
export interface CarryAnswer {
    others: number;
    templates: CarryTemplate[];
}
