import { useMemo, useState } from 'react';
import { isApiError } from '@/lib/api';

/*
 * Un formulario sobre un borrador compartido (0.77.0, docs/inteligencia.md §6.14): cada parte (una opción de un grupo, un
 * texto, una lista) se compara y se guarda por separado.
 *
 * - `base` es cómo estaba cada parte cuando la persona empezó a cambiarla; `form`, lo que ve en la pantalla.
 * - Al guardar sale solo lo que cambió, con su `base`: el servidor lo junta con el borrador de ese momento y, si alguien más
 *   cambió esa misma parte entre tanto, lo dice en lugar de pisarlo.
 * - Si llega algo nuevo del servidor (otra pestaña, otra persona, recargar), se pone al día lo que la persona no ha tocado y
 *   lo que está escribiendo se queda.
 */

type Rec = Record<string, unknown>;

const isRec = (v: unknown): v is Rec => typeof v === 'object' && v !== null && !Array.isArray(v);

/** Vacío es vacío (null, texto en blanco) y el orden de las claves no cuenta: igual que `AgentDraftPatch` en el hub. */
function plain(v: unknown): unknown {
    if (Array.isArray(v)) return v.map(plain);
    if (isRec(v)) return Object.fromEntries(Object.entries(v).sort(([a], [b]) => (a < b ? -1 : 1)).map(([k, x]) => [k, plain(x)]));
    if (typeof v === 'string') return v.trim() === '' ? null : v.trim();
    return v === undefined ? null : v;
}

export function same(a: unknown, b: unknown): boolean {
    return JSON.stringify(plain(a)) === JSON.stringify(plain(b));
}

type Path = [field: string, key: string | null];

function paths(value: Rec, grouped: readonly string[]): Path[] {
    return Object.entries(value).flatMap(([field, v]): Path[] => (grouped.includes(field) && isRec(v) ? Object.keys(v).map((key): Path => [field, key]) : [[field, null]]));
}

const read = (o: Rec, [field, key]: Path): unknown => (key === null ? o[field] : isRec(o[field]) ? o[field][key] : undefined);

function write(o: Rec, [field, key]: Path, value: unknown): void {
    o[field] = key === null ? value : { ...(isRec(o[field]) ? o[field] : {}), [key]: value };
}

/** `handoff_rules.on_sale` → su ruta. */
const toPath = (name: string): Path => {
    const dot = name.indexOf('.');
    return dot === -1 ? [name, null] : [name.slice(0, dot), name.slice(dot + 1)];
};

export interface DraftPatch {
    /** Solo lo que cambió, con la forma en que se guarda. */
    changes: Rec;
    /** Cómo estaba eso mismo. */
    base: Rec;
    /** Los campos que cambiaron. */
    fields: string[];
}

/**
 * Lo que cambió entre `base` y `form`. `payload` les da la forma en que se guardan (textos limpios, un descuento apagado sin
 * datos): lo que solo cambia de forma no es un cambio.
 */
export function draftPatch<T extends object>(base: T, form: T, payload: (v: T) => object, grouped: readonly string[]): DraftPatch {
    const from = payload(base) as Rec;
    const to = payload(form) as Rec;
    const changes: Rec = {};
    const was: Rec = {};
    for (const path of paths(to, grouped)) {
        if (same(read(to, path), read(from, path))) continue;
        write(changes, path, read(to, path) ?? null);
        write(was, path, read(base as Rec, path) ?? null);
    }
    return { changes, base: was, fields: Object.keys(changes) };
}

/**
 * Lo nuevo del servidor debajo de lo que la persona está cambiando. Lo que tocó conserva su valor y su `base` (así, al
 * guardar, se sabe si otro cambió lo mismo); `drop` son las partes en las que decidió quedarse con lo del servidor.
 */
export function rebase<T extends object>(base: T, form: T, server: T, grouped: readonly string[], drop: readonly string[] = []): { base: T; form: T } {
    const nextBase: Rec = { ...(server as Rec) };
    const nextForm: Rec = { ...(server as Rec) };
    const dropped = drop.map(toPath);
    for (const path of paths({ ...(server as Rec), ...(form as Rec) }, grouped)) {
        if (dropped.some(([f, k]) => f === path[0] && k === path[1])) continue;
        const mine = read(form as Rec, path);
        const before = read(base as Rec, path);
        if (same(mine, before)) continue;
        write(nextForm, path, mine);
        if (!same(mine, read(server as Rec, path))) write(nextBase, path, before);
    }
    return { base: nextBase as T, form: nextForm as T };
}

/**
 * En qué chocan dos personas: las partes que cambié (`base` → `form`) y que en el servidor ya no están como cuando empecé ni como las
 * dejé. Lo usa quien guarda todo junto y no parte por parte (0.86.0): si no hay ninguna, lo mío se guarda encima de lo nuevo sin preguntar.
 */
export function clashes<T extends object>(base: T, form: T, server: T, payload: (v: T) => object, grouped: readonly string[]): string[] {
    const [was, mine, now] = [payload(base) as Rec, payload(form) as Rec, payload(server) as Rec];
    return paths(mine, grouped)
        .filter((path) => !same(read(mine, path), read(was, path)) && !same(read(now, path), read(was, path)) && !same(read(now, path), read(mine, path)))
        .map(([field, key]) => (key === null ? field : `${field}.${key}`));
}

export interface DraftForm<T> {
    form: T;
    base: T;
    patch: DraftPatch;
    dirty: boolean;
    change: (update: (form: T) => T) => void;
    /** Ya se guardó `sent` y el servidor contestó con `server`: lo que se escribió mientras tanto sigue sin guardar. */
    saved: (sent: T, server: T) => void;
    /** Deja lo del servidor en esas partes y conserva lo demás que se estaba cambiando. */
    take: (server: T, drop: readonly string[]) => void;
    /** Tira lo que no se ha guardado. */
    reset: () => void;
}

export function useDraftForm<T extends object>(server: T, payload: (v: T) => object, grouped: readonly string[]): DraftForm<T> {
    const [seen, setSeen] = useState(server);
    const [state, setState] = useState({ base: server, form: server });
    if (server !== seen) {
        setSeen(server);
        setState((s) => rebase(s.base, s.form, server, grouped));
    }
    const patch = useMemo(() => draftPatch(state.base, state.form, payload, grouped), [state, payload, grouped]);
    return {
        ...state,
        patch,
        dirty: patch.fields.length > 0,
        change: (update) => setState((s) => ({ ...s, form: update(s.form) })),
        saved: (sent, next) => setState((s) => rebase(sent, s.form, next, grouped)),
        take: (next, drop) => setState((s) => rebase(s.base, s.form, next, grouped, drop)),
        reset: () => setState({ base: server, form: server }),
    };
}

/** Otra pestaña u otra persona cambió lo mismo (409 del hub): qué partes y cómo están ahora. */
export interface DraftConflict<T> {
    fields: string[];
    current: T;
}

export function draftConflict<T>(error: unknown, current: (body: Rec) => unknown): DraftConflict<T> | null {
    if (!isApiError(error, 'draft_conflict') || !isRec(error.body)) return null;
    const now = current(error.body);
    const fields = Array.isArray(error.body.conflicts) ? error.body.conflicts.filter((f): f is string => typeof f === 'string') : [];
    return isRec(now) && fields.length > 0 ? { fields, current: now as T } : null;
}
