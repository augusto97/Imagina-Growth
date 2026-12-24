import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';
import { recall, remember } from '@/lib/tabMemory';
import { sheetsKey, sheetsRoot } from './api';

/*
 * «Guardar en una hoja» (0.90.0, docs/diseno/conexiones-abiertas.md §2.2): lo que se guarda, cómo se ve y las consultas de
 * `sheets/exports`. Todo es de quien administra el negocio: la hoja lleva a todos sus clientes.
 */

export type SheetSubject = 'leads' | 'sales' | 'appointments' | 'charges' | 'contacts' | 'form';
/** De dónde es el formulario: el sitio, una página de captura, una ventana de la web o un anuncio. */
export type FormKind = 'site' | 'landing' | 'widget' | 'ad';

/** Qué se guarda. Sin embudo son todos; de un formulario hace falta decir cuál. */
export interface SaveTarget {
    subject: SheetSubject;
    pipeline_id?: string | null;
    form?: FormKind | null;
    form_id?: string | null;
    /** El número del formulario en la red de anuncios. */
    form_key?: string | null;
}

export interface ExportForm {
    form: FormKind;
    form_id: string;
    form_key: string | null;
    name: string;
    /** El sitio o la página de donde llega, si hay varios. */
    where: string | null;
}

export interface ExportChoices {
    subjects: { subject: SheetSubject; name: string; pipelines: { id: string; name: string }[] }[];
    forms: ExportForm[];
}

export interface PreviewColumn {
    key: string;
    title: string;
    kind: string;
    chosen: boolean;
}

/** Cómo va a quedar: todas las columnas que se pueden elegir y las últimas filas de verdad, en ese orden. */
export interface ExportPreview {
    what: string;
    /** Cómo se llamará la hoja nueva. */
    file: string;
    columns: PreviewColumn[];
    codes: string[];
    rows: string[][];
    /** Cuántas filas entran con cada plazo. */
    counts: Record<string, number>;
    /** Lo más que se trae de lo anterior: si hay más, las más recientes. */
    past_max: number;
}

/** Con qué se arregla una hoja (`FixExport` del hub); `connect` es volver a conectar la cuenta. */
export type SheetFix = 'connect' | 'retry' | 'column' | 'drop' | 'tab' | 'new' | 'file' | 'continue';

export interface SheetExport extends SaveTarget {
    id: string;
    what: string;
    file: { id: string; name: string };
    tab: string;
    url: string;
    columns: { key: string; title: string }[];
    status: 'on' | 'off' | 'broken';
    /** Se llenó: corrige lo que ya tiene y lo nuevo va a la que sigue. */
    closed: boolean;
    problem: { reason: string; text: string; fixes: SheetFix[] } | null;
    /** Google está tardando: se dice y nadie tiene que hacer nada. */
    waiting: string | null;
    rows: number;
    /** «Traer también lo anterior», mientras quede algo. Sin `total`, todavía está contando. */
    progress: { done: number; total: number | null } | null;
    written_at: string | null;
    since: string;
}

/** «Traer también lo anterior»: nada, 30 días, 90 días o un año. */
export const DAYS = [0, 30, 90, 365] as const;
export type Days = (typeof DAYS)[number];

/** El plazo de fábrica es el más corto que trae algo: así la hoja no empieza vacía si hay con qué llenarla. */
export const defaultDays = (counts: Record<string, number>): Days => DAYS.find((d) => d > 0 && (counts[d] ?? 0) > 0) ?? 0;

/** ¿Ya se sabe qué guardar? Un formulario tiene que decir cuál. */
export const isComplete = (target: SaveTarget | null): target is SaveTarget => target !== null && (target.subject !== 'form' || (Boolean(target.form) && Boolean(target.form_id)));

export const sameTarget = (a: SaveTarget, b: SaveTarget): boolean =>
    a.subject === b.subject && (a.pipeline_id ?? null) === (b.pipeline_id ?? null) && (a.form_id ?? null) === (b.form_id ?? null) && (a.form_key ?? null) === (b.form_key ?? null);

/** La hoja que ya guarda eso mismo, si hay una andando. */
export const savedAs = (saved: readonly SheetExport[], target: SaveTarget): SheetExport | undefined => saved.find((one) => one.status !== 'off' && !one.closed && sameTarget(one, target));

/** Un formulario, dicho en una sola palabra (el valor de una lista). */
export const formValue = (form: Pick<SaveTarget, 'form_id' | 'form_key'>): string => [form.form_id, form.form_key].filter(Boolean).join('/');

/** Lo que pide una pantalla, si este negocio lo puede guardar. Con un solo embudo no hace falta decir cuál. */
export function knownTarget(target: SaveTarget | null, choices: ExportChoices): SaveTarget | null {
    const subject = choices.subjects.find((s) => s.subject === target?.subject);
    if (target === null || subject === undefined) return null;
    if (target.subject === 'form') {
        if (choices.forms.some((f) => sameTarget({ subject: 'form', ...f }, target))) return target;
        // Una lista que junta varios («Últimos leads» de los anuncios): si solo hay uno, es ese; si no, se pregunta cuál.
        const [only, more] = target.form_id ? [] : choices.forms.filter((f) => f.form === target.form);
        return only && !more ? { subject: 'form', form: only.form, form_id: only.form_id, form_key: only.form_key } : { subject: 'form' };
    }
    return { subject: target.subject, pipeline_id: subject.pipelines.some((p) => p.id === target.pipeline_id) ? target.pipeline_id : null };
}

/** Lo de ese tipo. Con un solo formulario no hace falta preguntar cuál. */
export function targetOf(subject: SheetSubject, choices: ExportChoices): SaveTarget {
    const [only, more] = subject === 'form' ? choices.forms : [];
    return only && !more ? { subject, form: only.form, form_id: only.form_id, form_key: only.form_key } : { subject };
}

/** Con qué se empieza si nadie dijo qué guardar: lo primero que todavía no se guarda. */
export function firstTarget(choices: ExportChoices, saved: readonly SheetExport[]): SaveTarget | null {
    const all = choices.subjects.map((s) => targetOf(s.subject, choices));
    const free = (one: SaveTarget) => (one.subject === 'form' && !isComplete(one) ? choices.forms.some((f) => savedAs(saved, { subject: 'form', ...f }) === undefined) : savedAs(saved, one) === undefined);
    return all.find(free) ?? all[0] ?? null;
}

/** Cambia de lugar una columna con su vecina. */
export function moveColumn(keys: readonly string[], key: string, by: -1 | 1): string[] {
    const from = keys.indexOf(key);
    const to = from + by;
    if (from < 0 || to < 0 || to >= keys.length) return [...keys];
    const out = keys.filter((k) => k !== key);
    out.splice(to, 0, key);
    return out;
}

/** Cada cuánto se vuelve a preguntar cómo van: seguido mientras una trae lo anterior, de vez en cuando si espera su primera fila. */
export function refreshEvery(saved: readonly SheetExport[]): number | false {
    const on = saved.filter((one) => one.status === 'on');
    return on.some((one) => one.progress !== null) ? 5_000 : on.some((one) => one.written_at === null) ? 20_000 : false;
}

/* ── Lo que se estaba armando cuando hubo que ir a Google a dar el permiso ── */

export interface SaveDraft {
    target: SaveTarget;
    columns: string[] | null;
    days: Days | null;
    /** La pantalla de donde salió, para volver. */
    from: string | null;
}

const DRAFT_MINUTES = 60;
const draftKey = (ws: string) => `sheet:${ws}`;

export const keepDraft = (ws: string, draft: SaveDraft): void => remember(draftKey(ws), { ...draft, at: Date.now() });

export const dropDraft = (ws: string): void => remember(draftKey(ws), null);

export function readDraft(ws: string): SaveDraft | null {
    const kept = recall(draftKey(ws)) as (SaveDraft & { at?: number }) | null;
    if (kept === null || typeof kept !== 'object' || typeof kept.target !== 'object' || Date.now() - (kept.at ?? 0) > DRAFT_MINUTES * 60_000) return null;
    return { target: kept.target, columns: kept.columns, days: kept.days, from: kept.from };
}

/* ── Consultas ── */

const root = (ws: string) => `${sheetsRoot(ws)}/exports`;
export const exportsKey = (ws: string) => [...sheetsKey(ws), 'exports'] as const;

function targetParams(target: SaveTarget): Record<string, string> {
    const out: Record<string, string> = { subject: target.subject };
    for (const key of ['pipeline_id', 'form', 'form_id', 'form_key'] as const) {
        const value = target[key];
        if (value) out[key] = value;
    }
    return out;
}

/** Todas las hojas. Mientras una se está llenando, se ponen al día solas. */
export function useSheetExports(ws: string, enabled = true) {
    return useQuery({
        queryKey: exportsKey(ws),
        queryFn: ({ signal }) => api.get<{ data: SheetExport[]; max: number }>(root(ws), signal),
        enabled,
        staleTime: 15_000,
        refetchInterval: (q) => refreshEvery(q.state.data?.data ?? []),
    });
}

export function useExportChoices(ws: string, enabled = true) {
    return useQuery({ queryKey: [...exportsKey(ws), 'choices'], queryFn: ({ signal }) => api.get<ExportChoices>(`${root(ws)}/choices`, signal), enabled });
}

export function useExportPreview(ws: string, target: SaveTarget | null) {
    const params = new URLSearchParams(isComplete(target) ? targetParams(target) : {}).toString();
    return useQuery({
        queryKey: [...exportsKey(ws), 'preview', params],
        queryFn: ({ signal }) => api.get<ExportPreview>(`${root(ws)}/preview?${params}`, signal),
        enabled: params !== '',
    });
}

export interface SaveBody extends SaveTarget {
    days: Days;
    columns: string[];
    /** Sin archivo, uno nuevo. */
    file_id: string | null;
}

/** Empezar, cambiar, arreglar y dejar de guardar. Después se ponen al día la lista y la tarjeta. */
export function useExportActions(ws: string) {
    const qc = useQueryClient();
    const refresh = () => qc.invalidateQueries({ queryKey: sheetsKey(ws) });
    return {
        save: useMutation({
            mutationFn: ({ days, columns, file_id, ...target }: SaveBody) =>
                api.post<{ data: SheetExport }>(root(ws), { ...targetParams(target), days, columns, ...(file_id === null ? {} : { file_id }) }).then((r) => r.data),
            onSettled: () => void refresh(),
        }),
        // Estas esperan la lista nueva: el botón sigue trabajando hasta que la fila se ve arreglada.
        change: useMutation({
            mutationFn: ({ id, ...body }: { id: string } & ({ columns: string[] } | { status: 'on' | 'off' })) => api.patch<{ data: SheetExport }>(`${root(ws)}/${id}`, body),
            onSettled: refresh,
        }),
        fix: useMutation({
            mutationFn: ({ id, ...body }: { id: string; fix: Exclude<SheetFix, 'connect'>; file_id?: string }) =>
                api.post<{ data: SheetExport; done: Exclude<SheetFix, 'connect'> }>(`${root(ws)}/${id}/fix`, body),
            onSettled: refresh,
        }),
        // Esta no: con la lista nueva la fila ya no está, y no habría quién dijera qué falta borrar a mano.
        stop: useMutation({ mutationFn: (id: string) => api.delete<{ left: string[] }>(`${root(ws)}/${id}`), onSettled: () => void refresh() }),
    };
}
