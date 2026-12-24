import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useRef } from 'react';
import { wsPath } from '@/api/queries';
import { postMultipart } from '@/features/contacts/api';
import { api } from '@/lib/api';
import { leadKeys } from '../api';
import type { Stage } from '../types';

/* «Traer mi embudo» de otro programa (0.92.0, docs/diseno/venta-en-el-chat.md §8). */

export const SOURCES = ['kommo', 'hubspot', 'pipedrive', 'zoho', 'bitrix24', 'clientify', 'sheet', 'other'] as const;
export type ImportSource = (typeof SOURCES)[number];

export type ImportStatus = 'reading' | 'draft' | 'checking' | 'ready' | 'queued' | 'running' | 'completed' | 'failed' | 'undoing' | 'undone';

export interface ImportTotals {
    rows: number;
    open: number;
    won: number;
    lost: number;
    /** La persona ya tenía una venta abierta aquí: se completó, o no se tocó. */
    completed: number;
    kept: number;
    /** Otra venta abierta de la misma persona, escrita en la más reciente. */
    joined: number;
    repeated: number;
    known: number;
    skipped: number;
    rejected: number;
    incomplete: number;
    new_people: number;
    known_people: number;
}

export interface ImportSummary {
    id: string;
    source: ImportSource;
    program: string;
    filename: string;
    people_filename: string | null;
    status: ImportStatus;
    by: string | null;
    totals: ImportTotals;
    created_at: string | null;
    started_at: string | null;
    finished_at: string | null;
    undo_until: string | null;
    undone_at: string | null;
    can_resume: boolean;
    can_discard: boolean;
}

export interface FileColumn {
    name: string;
    filled: number;
    examples: string[];
    /** Qué es: un campo de la venta o de la persona, `note` o `ignore`. */
    is: string;
}

export type GapKind = 'reach' | 'link' | 'order' | 'stages' | 'full';
export type DateOrder = 'dmy' | 'mdy';

export interface Match {
    order: DateOrder | null;
    /** El archivo lo dice solo; si no, hay que elegirlo. */
    order_known: boolean;
    /** Una fecha que se lee de dos formas. */
    example: string | null;
    currency: string;
    /** El archivo dice la de cada valor; si no, hay que elegirla. */
    currency_known: boolean;
    country: string;
    existing: 'complete' | 'keep';
    /** `to`: un embudo de aquí o `new`. */
    pipelines: { name: string; to: string; rows: number }[];
    /** Las que tienen ventas abiertas. `to`: una etapa de aquí, `create` o `skip`. */
    stages: { pipeline: string; name: string; rows: number; open: number; to: string }[];
    statuses: { name: string; rows: number; to: 'open' | 'won' | 'lost' | 'skip' }[];
    owners: { name: string; rows: number; to: string | null }[];
    reasons: { name: string; rows: number; to: string | null }[];
}

export interface Here {
    pipelines: { id: string; name: string; stages: Stage[] }[];
    team: { id: string; name: string }[];
    reasons: string[];
    currency: string;
}

export interface PreviewPipeline {
    id: string | null;
    name: string;
    stages: (Stage & { new: boolean; count: number; value: string })[];
}

export interface PreviewLead {
    row: string;
    name: string | null;
    title: string | null;
    state: 'open' | 'won' | 'lost';
    stage: string;
    value: string | null;
    owner: string | null;
    known: boolean;
    phone: boolean;
    created_at: string;
    closed_at: string | null;
    next_step_at: string | null;
}

export type IssueKind = 'joined' | 'kept' | 'repeated' | 'rejected' | 'incomplete' | 'file' | 'check' | 'start';

export interface ImportIssue {
    row: string;
    kind: IssueKind | (string & {});
    message: string;
}

export interface ImportPreview {
    totals: ImportTotals;
    issues: ImportIssue[];
    notices: string[];
    pipelines: PreviewPipeline[];
    sample: PreviewLead[];
    unused_people: number;
    currency: string;
}

export interface UndoResult {
    leads: number;
    kept_leads: number;
    people: number;
    kept_people: number;
    restored: number;
    stages: number;
    kept_stages: string[];
    why: { moved?: number; worked?: number };
    /** Las primeras, con de quién es cada una y qué es. */
    left: { lead: string; why: 'moved' | 'worked'; name: string | null; about: string | null }[];
}

export interface LeadImport extends ImportSummary {
    rows: number;
    done: number;
    truncated: boolean;
    untitled: boolean;
    unread: string[];
    other_sheets: string[];
    same_file: { id: string; at: string | null } | null;
    columns: FileColumn[];
    people_columns: FileColumn[];
    people_rows: number;
    fields: { deals: string[]; people: string[]; many: string[] } | null;
    match: Match | null;
    here: Here | null;
    missing: { what: GapKind; message: string }[];
    preview: ImportPreview | null;
    issues: ImportIssue[];
    issues_file: boolean;
    undo: UndoResult | null;
    /** El embudo donde quedó la mayoría; null si es el principal. */
    board: string | null;
}

/** Lo que cambió: el servidor conserva lo demás y vuelve a proponer lo que falta. */
export interface ImportChange {
    columns?: string[];
    people?: string[];
    order?: DateOrder;
    currency?: string;
    country?: string;
    existing?: Match['existing'];
    pipelines?: { name: string; to: string }[];
    stages?: { pipeline: string; name: string; to: string }[];
    statuses?: { name: string; to: string }[];
    owners?: { name: string; to: string | null }[];
    reasons?: { name: string; to: string | null }[];
}

/** Lo está haciendo la cola: la pantalla pregunta en qué va. */
const WORKING: readonly ImportStatus[] = ['reading', 'checking', 'queued', 'running', 'undoing'];
export const isWorking = (status: ImportStatus): boolean => WORKING.includes(status);

const keys = {
    list: (ws: string) => ['ws', ws, 'lead-imports'] as const,
    one: (ws: string, id: string) => ['ws', ws, 'lead-imports', id] as const,
};
const path = (ws: string, id?: string) => `${wsPath(ws)}/leads/imports${id === undefined ? '' : `/${encodeURIComponent(id)}`}`;

export function useLeadImports(ws: string, enabled = true) {
    return useQuery({
        queryKey: keys.list(ws),
        enabled,
        queryFn: async ({ signal }) => (await api.get<{ data: ImportSummary[] }>(path(ws), signal)).data,
        refetchInterval: (query) => ((query.state.data ?? []).some((i) => isWorking(i.status)) ? 5000 : false),
    });
}

/** Una importación. Mientras la cola trabaja pregunta cada segundo y medio; al terminar, el embudo y las personas se leen de nuevo. */
export function useLeadImport(ws: string, id: string) {
    const qc = useQueryClient();
    const query = useQuery({
        queryKey: keys.one(ws, id),
        queryFn: ({ signal }) => api.get<LeadImport>(path(ws, id), signal),
        refetchInterval: (q) => (q.state.data && isWorking(q.state.data.status) ? 1500 : false),
    });
    const status = query.data?.status;
    const before = useRef(status);
    useEffect(() => {
        const was = before.current;
        before.current = status;
        if (was !== undefined && was !== status && (was === 'running' || was === 'queued' || was === 'undoing' || status === 'completed' || status === 'undone')) {
            void qc.invalidateQueries({ queryKey: leadKeys.all(ws) });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'contacts'] });
        }
    }, [qc, status, ws]);
    return query;
}

/** Lo que responde cada paso ya es la importación completa: se guarda sin volver a pedirla. */
function useSaved(ws: string) {
    const qc = useQueryClient();
    return (data: LeadImport) => {
        qc.setQueryData(keys.one(ws, data.id), data);
        void qc.invalidateQueries({ queryKey: keys.list(ws), exact: true });
    };
}

export function useUploadLeads(ws: string) {
    const saved = useSaved(ws);
    return useMutation({
        mutationFn: ({ source, file, people }: { source: ImportSource; file: File; people: File | null }) => {
            const form = new FormData();
            form.append('source', source);
            form.append('file', file);
            if (people) form.append('people_file', people);
            return postMultipart<LeadImport>(path(ws), form);
        },
        onSuccess: saved,
    });
}

/** El archivo de los contactos, cuando el de las ventas no trae el teléfono ni el correo. */
export function useAddPeople(ws: string, id: string) {
    const saved = useSaved(ws);
    return useMutation({
        mutationFn: (file: File) => {
            const form = new FormData();
            form.append('file', file);
            return postMultipart<LeadImport>(`${path(ws, id)}/people`, form);
        },
        onSuccess: saved,
    });
}

export function useChangeImport(ws: string, id: string) {
    const saved = useSaved(ws);
    return useMutation({ mutationFn: (change: ImportChange) => api.patch<LeadImport>(path(ws, id), change), onSuccess: saved });
}

export function useImportStep(ws: string, id: string) {
    const saved = useSaved(ws);
    return useMutation({ mutationFn: (step: 'check' | 'start' | 'undo') => api.post<LeadImport>(`${path(ws, id)}/${step}`), onSuccess: saved });
}

export function useDiscardImport(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.delete(path(ws, id)),
        onSuccess: (_, id) => {
            qc.removeQueries({ queryKey: keys.one(ws, id) });
            void qc.invalidateQueries({ queryKey: keys.list(ws), exact: true });
        },
    });
}

/** Las filas que no entraron o entraron distinto, tal como venían, para corregirlas y subirlas otra vez. */
export const leadIssuesUrl = (ws: string, id: string): string => `${path(ws, id)}/issues`;
