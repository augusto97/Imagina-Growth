import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { TFunction } from 'i18next';
import { type LinkProps, useLocation } from 'react-router';
import { wsPath } from '@/api/queries';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { formatNumber, formatRelative } from '@/lib/format';
import { agentKeys, questionChanged } from './api';
import type { AgentQuestion } from './types';

/*
 * «Lo que más te frena» (0.89.0, inteligencia.md §6.26): los asuntos en los que la IA se quedó sin respuesta, con sus chats. Aquí van los tipos,
 * las llamadas al hub (`agent/frictions…`) y las frases; la tarjeta es `Frictions.tsx` y la hoja, `FrictionSheet.tsx`. Se contesta y se
 * descarta con las mismas de «Te pregunta» (`useAnswerQuestion`, `useDismissQuestion`): es la misma lista.
 */

/** Algo que no sabe, algo que ya se le enseñó y sigue pasando, una cita sin espacio o una acción que falla. */
export type FrictionKind = 'unknown' | 'again' | 'slots' | 'action';

export interface Friction {
    /** `aqs_…` (la pregunta), `bs_…` (el servicio) o `aga_…` (la acción). */
    id: string;
    kind: FrictionKind;
    /** El nombre corto del asunto, que completa «no sabe…»; null si no tiene. */
    theme: string | null;
    /** Lo que preguntan, en palabras de un cliente. */
    label: string | null;
    /** El servicio o la acción. */
    name: string | null;
    /** Chats distintos de los últimos días; sin espacio en la agenda, personas. */
    count: number;
    /** Todos pasaron a una persona; si no, en alguno la IA preguntó o dijo que no sabía. */
    all_passed: boolean;
    /** Desde cuándo se le enseñó o desde cuándo falla la acción. */
    since: string | null;
    /** Dónde se arregla, dentro del negocio, y la pregunta: solo para quien administra la bandeja. */
    to: string | null;
    question: AgentQuestion | null;
}

/** Cómo le ha ido a una respuesta, con periodos del mismo largo antes y después. */
export interface FrictionResult {
    id: string;
    theme: string | null;
    label: string;
    /** `early`: es pronto; `better`: bajó a la mitad o menos; `quiet`: nadie antes ni después; `flat`: sigue parecido. */
    state: 'early' | 'better' | 'quiet' | 'flat';
    days: number;
    before: number;
    after: number;
    answered_at: string;
}

export interface FrictionsResponse {
    days: number;
    data: Friction[];
    results: FrictionResult[];
}

export interface FrictionChat {
    chat: string;
    name: string;
    asked: string;
    at: string;
    how: 'passed' | 'asked' | 'missed' | 'slots';
    /** El día que quería la cita, `AAAA-MM-DD`. */
    wanted: string | null;
}

export interface FrictionChats {
    kind: Exclude<FrictionKind, 'action'>;
    theme: string | null;
    label: string | null;
    name: string | null;
    /** Los que se contaron y los que puede abrir esta persona. */
    total: number;
    visible: number;
    data: FrictionChat[];
    page: number;
    more: boolean;
}

export interface FrictionCheck {
    status: 'running' | 'done' | 'failed';
    total: number;
    ok: number;
    at: string;
    items: { asked: string; said: string; result: 'ok' | 'off' | 'passed' | 'asks' | 'error'; why: string | null }[];
}

export interface FrictionDetail {
    question: AgentQuestion;
    /** Se le enseñó y la borraron de lo que sabe: se contesta otra vez. */
    gone: boolean;
    /** Dónde quedó lo que se le enseñó, para corregirlo. */
    to: string;
    /** Con cuántos chats se prueba la respuesta. */
    chats: number;
    check: FrictionCheck | null;
}

/** Cada cuánto se mira cómo va la prueba. */
const CHECK_POLL_MS = 2_500;

const keys = {
    list: (ws: string) => [...agentKeys.all(ws), 'frictions'] as const,
    detail: (ws: string, id: string) => [...agentKeys.all(ws), 'friction', id] as const,
    chats: (ws: string, id: string) => [...agentKeys.all(ws), 'friction', id, 'chats'] as const,
};

const url = (ws: string, id: string) => `${wsPath(ws)}/agent/frictions/${id}`;

export function useFrictions(ws: string) {
    return useQuery({ queryKey: keys.list(ws), queryFn: ({ signal }) => api.get<FrictionsResponse>(`${wsPath(ws)}/agent/frictions`, signal), staleTime: 60_000 });
}

/** La pregunta de un freno, con su respuesta si ya la tiene y cómo va o cómo salió la última prueba. */
export function useFriction(ws: string, id: string, enabled: boolean) {
    return useQuery({
        enabled,
        queryKey: keys.detail(ws, id),
        queryFn: ({ signal }) => api.get<FrictionDetail>(`${url(ws, id)}/check`, signal),
        refetchInterval: (query) => (query.state.data?.check?.status === 'running' ? CHECK_POLL_MS : false),
    });
}

export function useFrictionChats(ws: string, id: string) {
    return useInfiniteQuery({
        queryKey: keys.chats(ws, id),
        initialPageParam: 1,
        queryFn: ({ pageParam, signal }) => api.get<FrictionChats>(`${url(ws, id)}/chats?page=${pageParam}`, signal),
        getNextPageParam: (last) => (last.more ? last.page + 1 : null),
    });
}

/** Empezar a probarla. Gasta la IA del negocio: solo cuando la persona lo pide. */
export function useStartCheck(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ check: FrictionCheck }>(`${url(ws, id)}/check`),
        onSuccess: ({ check }) => qc.setQueryData<FrictionDetail>(keys.detail(ws, id), (old) => (old ? { ...old, check } : old)),
    });
}

/** Lo que se acaba de guardar se ve de una vez, sin esperar a que vuelva del hub. */
export function useShowQuestion(ws: string, id: string) {
    const qc = useQueryClient();
    return (question: AgentQuestion) => qc.setQueryData<FrictionDetail>(keys.detail(ws, id), (old) => (old ? { ...old, question, gone: false, check: null } : old));
}

/** Corrige la respuesta donde quedó, esa pregunta frecuente o esa regla. Lo que salió al probar la de antes ya no dice nada. */
export function useCorrectAnswer(ws: string, id: string) {
    const qc = useQueryClient();
    const show = useShowQuestion(ws, id);
    return useMutation({
        mutationFn: ({ question, answer, replaces }: { question: AgentQuestion; answer: string; replaces: string[] }) => {
            const more = replaces.length > 0 ? { replaces } : {};
            return question.saved_as === 'lesson'
                ? api.patch(`${wsPath(ws)}/agent/lessons/${question.result_id}`, { lesson: answer, ...more })
                : api.post(`${wsPath(ws)}/agent/knowledge/sources/${question.result_id}`, { body: answer, ...more });
        },
        onSuccess: (_saved, { question, answer }) => {
            show({ ...question, answer });
            questionChanged(qc, ws);
        },
    });
}

/* ---- Abrir la hoja ---- */

/** La hoja se abrió desde el estudio: cerrarla es volver atrás. */
const INSIDE = { friction: true } as const;

export function openedInside(state: unknown): boolean {
    return typeof state === 'object' && state !== null && (state as Partial<typeof INSIDE>).friction === true;
}

/**
 * El enlace que abre un freno (`?freno=…`) o sus chats (`&ver=chats`): en el estudio, encima de lo que se está viendo; desde otra pantalla, en «Cómo
 * va». Con la hoja ya abierta cambia lo que muestra sin sumar pasos al historial.
 */
export function useFrictionLink(): (id: string, chats?: boolean) => Pick<LinkProps, 'to' | 'state' | 'replace'> {
    const { workspace } = useWorkspace();
    const { pathname, search, state } = useLocation() as { pathname: string; search: string; state: unknown };
    const studio = `/w/${workspace.id}/bandeja/agente`;
    const here = pathname.replace(/\/$/, '') === studio;
    return (id, chats = false) => {
        const params = new URLSearchParams(here ? search : { seccion: 'resumen' });
        const open = params.has('freno');
        params.set('freno', id);
        if (chats) params.set('ver', 'chats');
        else params.delete('ver');
        return { to: `${studio}?${params.toString()}`, state: open ? state : here ? INSIDE : undefined, replace: open };
    };
}

/* ---- Las frases ---- */

type About = { theme: string | null; label: string | null };

/** Lo que no sabe, para completar «la IA no sabe…»: el nombre del asunto o, sin él, responder lo que preguntan. */
export function aboutText({ theme, label }: About, t: TFunction): string {
    return theme ?? t('agentFrictions.reply', { question: label });
}

/** Para completar «le enseñaste…». */
export function taughtText({ theme, label }: About, t: TFunction): string {
    return theme ?? t('agentFrictions.toReply', { question: label });
}

export function frictionTitle(row: Friction, t: TFunction): string {
    const { kind, count, name } = row;
    if (kind === 'slots' || kind === 'action') return t(`agentFrictions.row.${kind}`, { count, name });
    if (kind === 'again') return t('agentFrictions.row.again', { count, about: taughtText(row, t) });
    return t(row.all_passed ? 'agentFrictions.row.passed' : 'agentFrictions.row.missed', { count, about: aboutText(row, t) });
}

/** Qué hacer; a quien no puede arreglarlo no se le dice nada. */
export function frictionWhy(row: Friction, t: TFunction, locale: string): string | null {
    if (row.to === null) return null;
    if (row.kind !== 'unknown') return t(`agentFrictions.why.${row.kind}`, { when: formatRelative(row.since, locale) });
    return t(row.question?.differ ? 'agentFrictions.why.differ' : row.question?.proposed_answer ? 'agentFrictions.why.ready' : 'agentFrictions.why.plain');
}

export function resultText(result: FrictionResult, t: TFunction, locale: string): string {
    if (result.state === 'early') return t('agentFrictions.result.early', { when: formatRelative(result.answered_at, locale) });
    return t(`agentFrictions.result.${result.state}`, { count: result.after, days: result.days, before: formatNumber(result.before, locale) });
}

/** Cómo salió la prueba, en una frase. */
export function checkText(check: FrictionCheck, t: TFunction): string {
    if (check.status === 'failed' || check.items.every((item) => item.result === 'error')) return t('agentFrictions.check.failed');
    if (check.ok === check.total) return t('agentFrictions.check.good', { count: check.total });
    return check.ok === 0 ? t('agentFrictions.check.none') : t('agentFrictions.check.some', { ok: check.ok, total: check.total });
}
