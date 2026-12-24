import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { agentKeys } from './api';
import type { ProposalChange } from './types';

/*
 * «Entrenar» (0.38.0, inteligencia.md §6.20): un chat donde el agente con IA pregunta lo que le falta y la persona le
 * enseña o lo corrige. Cada respuesta del agente puede traer cambios (ficha, pregunta frecuente, regla) con el antes y
 * el después: nada cambia hasta «Aplicar» (o «Enviar a revisión», si quien entrena no administra la bandeja). Aquí van
 * los tipos, las llamadas al hub y la lógica pura (con pruebas en `training.test.tsx`).
 */

/** Cómo empezó: lo que quiera enseñar, una entrevista, corregir una respuesta o responder una pregunta de «Te pregunta». */
export type TrainingKind = 'free' | 'interview' | 'turn' | 'question';

/** En qué quedaron los cambios de un mensaje del agente. */
export type TrainingChangeStatus = 'pending' | 'applied' | 'sent' | 'dismissed' | 'stale' | 'undone';

export interface TrainingMessage {
    id: string;
    role: 'agent' | 'owner';
    text: string;
    /** Qué pregunta el agente: `question` (de «Te pregunta»), `profile` (una parte vacía de la ficha), `turn`, `free`, `ai`. */
    ask: string | null;
    changes: ProposalChange[];
    change_status: TrainingChangeStatus | null;
    /** `rules`: se ordenó sin IA (sin IA disponible o con el tope del día). */
    origin: 'ai' | 'rules' | null;
    created_at: string | null;
}

export interface Training {
    id: string;
    kind: TrainingKind;
    status: 'open' | 'closed';
    /** Al corregir una respuesta: lo que escribió el cliente y lo que respondió el agente, sin datos de la persona. */
    context: { kind: TrainingKind; turn: string | null; question: string | null; customer: string | null; reply: string | null };
    messages: TrainingMessage[];
    created_at: string | null;
}

export interface TrainingResponse {
    data: Training | null;
    /** Administra la bandeja: aplica los cambios; si no, los manda a «Por revisar». */
    can_apply: boolean;
    ai_available: boolean;
    ai_unavailable: string | null;
    text_max: number;
    /** Preguntas que esperan en «Te pregunta» (la entrevista empieza por ellas). */
    pending_questions: number;
}

export interface TrainingStart {
    kind: TrainingKind;
    turn?: string;
    question?: string;
}

/** Lo que la persona cambió de un cambio propuesto antes de aplicarlo. */
export interface ChangeDraft {
    text?: string;
    question?: string;
    skip?: boolean;
}

export type ChangeDrafts = Record<number, ChangeDraft>;

export const trainingKey = (ws: string) => [...agentKeys.all(ws), 'training'] as const;

const base = (ws: string) => `${wsPath(ws)}/agent/training`;

/** La conversación abierta de quien entrena (cada persona ve solo las suyas). */
export function useTraining(ws: string, enabled = true) {
    return useQuery({ queryKey: trainingKey(ws), queryFn: ({ signal }) => api.get<TrainingResponse>(base(ws), signal), enabled });
}

function withTraining(qc: ReturnType<typeof useQueryClient>, ws: string, update: (t: Training | null) => Training | null) {
    qc.setQueryData<TrainingResponse>(trainingKey(ws), (prev) => (prev ? { ...prev, data: update(prev.data) } : prev));
}

/** Empieza una conversación nueva (la anterior queda cerrada). */
export function useStartTraining(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (input: TrainingStart) => api.post<{ data: Training }>(base(ws), input),
        onSuccess: (res) => withTraining(qc, ws, () => res.data),
    });
}

/** La persona responde; el hub devuelve su mensaje y el del agente (con los cambios que propone). */
export function useSendTraining(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, text }: { id: string; text: string }) => api.post<{ data: TrainingMessage[] }>(`${base(ws)}/${id}/messages`, { text }),
        onSuccess: (res, { id }) => withTraining(qc, ws, (t) => (t && t.id === id ? { ...t, messages: [...t.messages, ...res.data] } : t)),
    });
}

function replaceMessage(qc: ReturnType<typeof useQueryClient>, ws: string, message: TrainingMessage) {
    withTraining(qc, ws, (t) => (t ? { ...t, messages: t.messages.map((m) => (m.id === message.id ? message : m)) } : t));
}

/** Aplica los cambios (o los manda a revisión); cambia lo que sabe, así que se vuelve a pedir todo lo del agente. */
export function useApplyTraining(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, edits }: { id: string; edits: Record<number, ChangeDraft> }) =>
            api.post<{ data: TrainingMessage }>(`${base(ws)}/messages/${id}/apply`, Object.keys(edits).length > 0 ? { edits } : {}),
        onSuccess: (res) => {
            replaceMessage(qc, ws, res.data);
            void qc.invalidateQueries({ queryKey: agentKeys.all(ws), predicate: (q) => q.queryKey[3] !== 'training' });
        },
        // Si lo que tocaba cambió mientras tanto, el hub lo marcó: se vuelve a pedir la conversación para verlo.
        onError: () => void qc.invalidateQueries({ queryKey: trainingKey(ws) }),
    });
}

/** «Descartar»: así no; no cambia nada. */
export function useDismissTraining(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<{ data: TrainingMessage }>(`${base(ws)}/messages/${id}/dismiss`),
        onSuccess: (res) => replaceMessage(qc, ws, res.data),
    });
}

/* ---- Lógica pura ---- */

const TURN_ID = /^agt_[0-9A-Za-z]{10,32}$/;
const QUESTION_ID = /^aqs_[0-9A-Za-z]{10,32}$/;

/**
 * Cómo empezar según la URL: `?respuesta=agt_…` (el «Corregir» de la bandeja o de «Por revisar»), `?pregunta=aqs_…`
 * («Responder en el chat» de «Te pregunta») o `?empezar=preguntas|corregir`. Null si no pide empezar nada.
 */
export function trainingStartFromParams(params: URLSearchParams): TrainingStart | null {
    const turn = params.get('respuesta') ?? '';
    if (TURN_ID.test(turn)) return { kind: 'turn', turn };
    const question = params.get('pregunta') ?? '';
    if (QUESTION_ID.test(question)) return { kind: 'question', question };
    const start = params.get('empezar');
    if (start === 'preguntas') return { kind: 'interview' };
    if (start === 'corregir') return { kind: 'free' };
    return null;
}

/** La URL sin lo que pedía empezar (para no volver a empezar al recargar). */
export function withoutStartParams(params: URLSearchParams): URLSearchParams {
    const next = new URLSearchParams(params);
    for (const key of ['respuesta', 'pregunta', 'empezar']) next.delete(key);
    return next;
}

/** El enlace a «Entrenar» desde otra pantalla (relativo a /w/:ws). */
export function trainingLink(start: { turn?: string; question?: string; begin?: 'preguntas' | 'corregir' }): string {
    const params = new URLSearchParams({ seccion: 'entrenar' });
    if (start.turn) params.set('respuesta', start.turn);
    else if (start.question) params.set('pregunta', start.question);
    else if (start.begin) params.set('empezar', start.begin);
    return `bandeja/agente?${params.toString()}`;
}

/** Se puede mandar: con texto, sin pasar del tope y sin otra respuesta en camino. */
export function canSend(text: string, max: number, busy: boolean): boolean {
    const clean = text.trim();
    return !busy && clean.length > 0 && text.length <= max;
}

/** Lo que va al hub: solo los cambios que la persona tocó (texto, pregunta o «Quitar»). */
export function editsPayload(changes: ProposalChange[], drafts: ChangeDrafts): Record<number, ChangeDraft> {
    const out: Record<number, ChangeDraft> = {};
    changes.forEach((c, i) => {
        const d = drafts[i];
        if (!d) return;
        if (d.skip) {
            out[i] = { skip: true };
            return;
        }
        const edit: ChangeDraft = {};
        if (d.text !== undefined && c.after !== null && d.text.trim() !== c.after.trim()) edit.text = d.text.trim();
        if (d.question !== undefined && (d.question.trim() !== (c.question ?? '').trim())) edit.question = d.question.trim();
        if (Object.keys(edit).length > 0) out[i] = edit;
    });
    return out;
}

/** Cuántos cambios quedan (sin los que quitó). */
export function keptChanges(changes: ProposalChange[], drafts: ChangeDrafts): number {
    return changes.filter((_, i) => !drafts[i]?.skip).length;
}

/** Algún cambio editado quedó vacío: no se puede aplicar así. */
export function emptyEdit(changes: ProposalChange[], drafts: ChangeDrafts): boolean {
    return changes.some((c, i) => {
        const d = drafts[i];
        return Boolean(d && !d.skip && d.text !== undefined && c.after !== null && d.text.trim() === '');
    });
}

/** El cambio con lo que la persona editó, para mostrar cómo quedaría. */
export function draftedChange(change: ProposalChange, draft: ChangeDraft | undefined): ProposalChange {
    if (!draft || draft.skip) return change;
    return {
        ...change,
        after: draft.text !== undefined && change.after !== null ? draft.text : change.after,
        question: draft.question !== undefined ? draft.question : change.question,
    };
}

/** Hay cambios que esperan «Aplicar» en la conversación (al empezar otra se quedarían sin aplicar). */
export function hasPendingChanges(training: Training | null | undefined): boolean {
    return Boolean(training?.messages.some((m) => m.role === 'agent' && m.change_status === 'pending' && m.changes.length > 0));
}

/** Se puede editar la pregunta de un cambio: solo en una pregunta frecuente que se agrega o se edita. */
export function editableQuestion(change: ProposalChange): boolean {
    return change.type === 'faq' && change.after !== null;
}
