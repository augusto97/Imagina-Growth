import type { BaseConnectionInfo, BaseField, BaseSource, BaseSyncRow, CatalogField, SaveSyncBody, SuggestedField } from './api';

/*
 * Imagina Base (0.64.0, modulos.md M19): la lógica pura de la pantalla. Qué campos de Base sirven para cada dato (la
 * misma tabla de `GrowthFields::KINDS` en el hub), el borrador del asistente (lista, campos y opciones), qué falta para
 * guardarlo y en qué va cada sincronización.
 */

export const BASE_SOURCES: readonly BaseSource[] = ['contacts', 'leads', 'orders'];

/** Las tarjetas que se muestran: sin tienda, «Pedidos» solo si ya se está llevando (para poder quitarlo). */
export function visibleSources(store: boolean, rows: readonly { source: BaseSource; sync: unknown }[]): BaseSource[] {
    return BASE_SOURCES.filter((source) => store || source !== 'orders' || rows.some((r) => r.source === source && r.sync !== null));
}

/** Tipos de campo de Base que acepta cada clase de dato (igual que `GrowthFields::KINDS`). */
export const KIND_TYPES: Record<string, readonly string[]> = {
    text: ['text', 'long_text', 'select'],
    long_text: ['long_text', 'text'],
    email: ['email', 'text'],
    phone: ['phone', 'text'],
    number: ['number', 'currency', 'text'],
    money: ['currency', 'number', 'text'],
    date: ['date', 'datetime', 'text'],
    datetime: ['datetime', 'date', 'text'],
    bool: ['checkbox', 'text'],
    select: ['select', 'text'],
    multi: ['multi_select', 'text', 'long_text'],
    url: ['url', 'text'],
    relation: ['relation'],
};

export const accepts = (kind: string, type: string): boolean => (KIND_TYPES[kind] ?? []).includes(type);

/** Lo que se lleva de fábrica a una lista nueva: lo que casi todos quieren ver en Base, sin llenar la lista de columnas. */
export const DEFAULT_FIELDS: Record<BaseSource, readonly string[]> = {
    contacts: ['growth_id', 'name', 'email', 'phone', 'city', 'lifecycle', 'orders_count', 'revenue', 'last_order_at', 'url'],
    leads: ['growth_id', 'contact', 'name', 'phone', 'stage', 'service', 'value', 'owner', 'next_step_at', 'url'],
    orders: ['growth_id', 'number', 'contact', 'name', 'status', 'total', 'paid', 'items', 'created_at', 'url'],
};

/** Un dato de Growth y adónde va: un campo de la lista, uno nuevo («Crear en Base») o todavía nada. */
export interface FieldRow {
    growth: string;
    target: number | 'create' | null;
    direction: 'out' | 'both';
}

export type ListChoice = { mode: 'create'; name: string } | { mode: 'existing'; id: number | null };

export interface SyncDraft {
    source: BaseSource;
    list: ListChoice;
    rows: FieldRow[];
    segmentId: string;
    pipelineId: string;
    onlyPaid: boolean;
    createFromBase: boolean;
}

const catalogOf = (catalog: readonly CatalogField[], key: string): CatalogField | undefined => catalog.find((c) => c.key === key);

/** Una fila nueva: ida y vuelta si el dato lo permite (como sugiere el hub). */
export function newRow(field: CatalogField, target: FieldRow['target'] = 'create'): FieldRow {
    return { growth: field.key, target, direction: field.both ? 'both' : 'out' };
}

/** Un asistente nuevo: una lista nueva con su nombre de fábrica y los datos de siempre, todos «Crear en Base». */
export function newDraft(source: BaseSource, catalog: readonly CatalogField[], listName: string, hasContactsSync: boolean): SyncDraft {
    const rows = DEFAULT_FIELDS[source]
        .map((key) => catalogOf(catalog, key))
        .filter((f): f is CatalogField => f !== undefined && (f.kind !== 'relation' || hasContactsSync))
        .map((f) => newRow(f));
    return { source, list: { mode: 'create', name: listName }, rows, segmentId: '', pipelineId: '', onlyPaid: false, createFromBase: false };
}

/** El borrador de una sincronización que ya existe. */
export function draftFrom(sync: BaseSyncRow): SyncDraft {
    return {
        source: sync.source,
        list: { mode: 'existing', id: sync.list.id },
        rows: sync.fields.map((f) => ({ growth: f.growth, target: f.field_id, direction: f.direction })),
        segmentId: sync.options.segment_id ?? '',
        pipelineId: sync.options.pipeline_id ?? '',
        onlyPaid: sync.options.only_paid,
        createFromBase: sync.create_from_base,
    };
}

/**
 * Al elegir una lista que ya existe: lo que el hub emparejó solo por el nombre y, si no encontró el ID de Growth, ese
 * dato como campo nuevo (es lo que evita duplicados y deja traer los cambios de Base).
 */
export function rowsFromSuggestions(catalog: readonly CatalogField[], suggested: readonly SuggestedField[]): FieldRow[] {
    const rows: FieldRow[] = suggested
        .map((s) => ({ s, f: catalogOf(catalog, s.growth) }))
        .filter((x): x is { s: SuggestedField; f: CatalogField } => x.f !== undefined)
        .map(({ s, f }) => ({ growth: s.growth, target: s.field_id, direction: f.both && s.direction === 'both' ? 'both' : 'out' }));
    const id = catalogOf(catalog, 'growth_id');
    if (id && !rows.some((r) => r.growth === 'growth_id')) {
        rows.unshift(newRow(id));
    }
    return rows;
}

/** Los datos que todavía se pueden agregar (ninguno dos veces; la relación «Cliente» solo con los clientes ya en Base). */
export function addableFields(catalog: readonly CatalogField[], rows: readonly FieldRow[], hasContactsSync: boolean): CatalogField[] {
    const used = new Set(rows.map((r) => r.growth));
    return catalog.filter((f) => !used.has(f.key) && (f.kind !== 'relation' || hasContactsSync));
}

/**
 * Los campos de la lista que sirven para un dato: de un tipo que lo acepta, no usados por otra fila y, si es la relación
 * «Cliente», que apunten a la lista de clientes.
 */
export function fieldChoices(field: CatalogField, baseFields: readonly BaseField[], rows: readonly FieldRow[], index: number, contactsListId: number | null): BaseField[] {
    const taken = new Set(rows.filter((_, i) => i !== index).map((r) => r.target).filter((t): t is number => typeof t === 'number'));
    return baseFields.filter(
        (b) => !taken.has(b.id) && accepts(field.kind, b.type) && (b.type !== 'relation' || (contactsListId !== null && b.target_list_id === contactsListId)),
    );
}

export const setRow = (rows: readonly FieldRow[], index: number, patch: Partial<FieldRow>): FieldRow[] => rows.map((r, i) => (i === index ? { ...r, ...patch } : r));

export const removeRow = (rows: readonly FieldRow[], index: number): FieldRow[] => rows.filter((_, i) => i !== index);

export type ListProblem = 'listName' | 'listPick';
export type RowsProblem = 'empty' | 'unpicked' | 'noKey';
export type OptionsProblem = 'fromBaseId' | 'fromBaseWho';
export type DraftProblem = ListProblem | RowsProblem | OptionsProblem;

/** Lo primero que falta para guardar, o null. */
export function draftProblem(draft: SyncDraft): DraftProblem | null {
    if (draft.list.mode === 'create' && draft.list.name.trim() === '') return 'listName';
    if (draft.list.mode === 'existing' && draft.list.id === null) return 'listPick';
    return rowsProblem(draft) ?? optionsProblem(draft);
}

/**
 * Lo que falta en los campos (paso 2). Toda sincronización lleva el «ID en Imagina Growth» (revisión 2026-12): Base no
 * tiene clave de idempotencia y, si un alta se corta, el hub encuentra por ese dato lo que ya quedó creado en lugar de
 * duplicarlo (igual que `SaveBaseSync::requireGrowthId`).
 */
export function rowsProblem(draft: Pick<SyncDraft, 'rows' | 'source'>): RowsProblem | null {
    if (draft.rows.length === 0) return 'empty';
    if (draft.rows.some((r) => r.target === null)) return 'unpicked';
    if (!draft.rows.some((r) => r.growth === 'growth_id')) return 'noKey';
    return null;
}

/** ¿Una sincronización guardada antes de la revisión 2026-12 sigue sin el ID de Growth? La tarjeta pide editarla. */
export const missingGrowthId = (fields: readonly { growth: string }[]): boolean => !fields.some((f) => f.growth === 'growth_id');

/** Lo que falta en las opciones (paso 3): crear desde Base pide el ID de Growth y con quién crear. */
export function optionsProblem(draft: Pick<SyncDraft, 'rows' | 'source' | 'createFromBase'>): OptionsProblem | null {
    if (!draft.createFromBase || draft.source === 'orders') return null;
    const keys = draft.rows.map((r) => r.growth);
    if (!keys.includes('growth_id')) return 'fromBaseId';
    const who = draft.source === 'contacts' ? ['email', 'phone'] : ['contact', 'email', 'phone'];
    return keys.some((k) => who.includes(k)) ? null : 'fromBaseWho';
}

/** El cuerpo de `PUT syncs/{source}`. */
export function draftBody(draft: SyncDraft): SaveSyncBody {
    const options: SaveSyncBody['options'] =
        draft.source === 'contacts' ? { segment_id: draft.segmentId || null } : draft.source === 'leads' ? { pipeline_id: draft.pipelineId || null } : { only_paid: draft.onlyPaid };
    return {
        list: draft.list.mode === 'create' ? { create: { name: draft.list.name.trim() } } : { id: draft.list.id },
        // `draftProblem` ya revisó que ninguna fila quede sin campo; una sin elegir no se manda.
        fields: draft.rows.flatMap((r): SaveSyncBody['fields'] =>
            r.target === 'create' ? [{ growth: r.growth, create: true, direction: r.direction }] : r.target === null ? [] : [{ growth: r.growth, field_id: r.target, direction: r.direction }],
        ),
        options,
        create_from_base: draft.source !== 'orders' && draft.createFromBase,
    };
}

/** Cuántos van de ida y vuelta. */
export const twoWayCount = (rows: readonly Pick<FieldRow, 'direction'>[]): number => rows.filter((r) => r.direction === 'both').length;

export type SyncState = 'paused' | 'error' | 'waiting' | 'syncing' | 'ok';

/** En qué va una sincronización, para la insignia de su tarjeta. */
export function syncState(sync: Pick<BaseSyncRow, 'enabled' | 'status' | 'paused_until' | 'caught_up'>, now: Date = new Date()): SyncState {
    if (!sync.enabled) return 'paused';
    if (sync.status === 'error') return 'error';
    if (sync.paused_until !== null && new Date(sync.paused_until) > now) return 'waiting';
    if (!sync.caught_up || sync.status === 'pending' || sync.status === 'syncing') return 'syncing';
    return 'ok';
}

/** El avance de 0 a 100: cuántos de los que se llevan ya tienen su registro en Base. */
export function syncProgress(counts: Pick<BaseSyncRow['counts'], 'linked' | 'total'>): number {
    if (counts.total <= 0) return counts.linked > 0 ? 100 : 0;
    return Math.min(100, Math.round((counts.linked / counts.total) * 100));
}

/** ¿Alguna sincronización necesita los avisos de Base (un campo de ida y vuelta o crear desde Base)? */
export const needsInbound = (syncs: readonly (BaseSyncRow | null)[]): boolean =>
    syncs.some((s) => s !== null && s.enabled && (s.create_from_base || s.fields.some((f) => f.direction === 'both')));

export type WebhookState = 'off' | 'active' | 'unavailable' | 'failed';

/** Cómo llegan los cambios de Base: no hacen falta, al instante, no se pueden recibir (sin https público) o falló. */
export function webhookState(connection: Pick<BaseConnectionInfo, 'webhook'>, syncs: readonly (BaseSyncRow | null)[]): WebhookState {
    if (!needsInbound(syncs)) return 'off';
    const status = connection.webhook.status;
    if (status === 'unavailable' || status === 'failed') return status;
    return status === 'active' ? 'active' : 'failed';
}

/** Lo que está mal en la llave antes de mandarla (la de Base empieza por `ib_pat_`). */
export function tokenProblem(token: string): 'empty' | 'prefix' | null {
    const clean = token.trim();
    if (clean === '') return 'empty';
    return /^ib_pat_[A-Za-z0-9_-]{16,200}$/.test(clean) ? null : 'prefix';
}

/** Una dirección propia de Base: solo https y sin rutas (la de fábrica si se deja vacía). */
export function baseUrlProblem(url: string): 'https' | 'path' | null {
    const clean = url.trim();
    if (clean === '') return null;
    try {
        const parsed = new URL(clean);
        if (parsed.protocol !== 'https:') return 'https';
        return parsed.pathname === '/' || parsed.pathname === '' ? null : 'path';
    } catch {
        return 'https';
    }
}

/** El error del servidor que va con una fila del paso de campos (`fields.N.*`). */
export function rowError(fieldErrors: Record<string, string>, index: number): string | undefined {
    return fieldErrors[`fields.${index}.field_id`] ?? fieldErrors[`fields.${index}.growth`];
}

/** El paso del asistente donde se arregla un error del servidor. */
export function stepOfError(fieldErrors: Record<string, string>): 0 | 1 | 2 | null {
    const keys = Object.keys(fieldErrors);
    if (keys.length === 0) return null;
    if (keys.some((k) => k === 'list' || k.startsWith('list.') || k === 'connection' || k === 'source')) return 0;
    if (keys.some((k) => k === 'fields' || k.startsWith('fields.'))) return 1;
    return 2;
}
