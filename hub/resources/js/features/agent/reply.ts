import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import type { TFunction } from 'i18next';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { agentKeys } from './api';
import { actionsLink, chargesLink, libraryLink, proceduresLink } from './origin';
import type { CriterionKind, TestResult, TestStatus } from './quality';
import type { ChangeDraft, TrainingMessage } from './training';
import type { ProposalChange } from './types';

/*
 * Una respuesta de la IA vista desde el chat (0.87.0, inteligencia.md §6.25): en qué se basó y corregirla sin salir, con una prueba y
 * «Deshacer». Aquí van los tipos, las llamadas al hub (`agent/turns/{turno}/…`) y la lógica pura (`reply.test.tsx`); la ventana es
 * `ReplyDialog`.
 */

/* ---- En qué se basó ---- */

/** Algo que usó la IA para responder (`ReplyBasis` del hub): solo nombres y cantidades. */
export interface BasisItem {
    kind: string;
    name?: string;
    /** El enlace, solo para quien administra el agente. */
    id?: string;
    /** Ya no existe. */
    gone?: boolean;
    count?: number;
    /** `team` (0.90.0): no lo hizo, le pidió permiso al equipo. */
    state?: 'ok' | 'confirm' | 'team' | 'failed' | 'missing';
}

export interface ReplyBasis {
    id: string;
    customer: string | null;
    reply: string | null;
    /** Un mensaje fijo, sin IA. */
    fixed: boolean;
    handoff_reason: string | null;
    items: BasisItem[];
    /** Lo que recordaba de la persona y todavía recuerda; de lo que ya se borró, cuántas cosas eran. */
    memory: { facts: string[]; forgotten: number };
    base: { profile: boolean; instructions: boolean; rules: number } | null;
    can_manage: boolean;
}

/** Qué frase le toca a cada cosa (`agentReply.items.*`); null si este panel todavía no la conoce. */
export function basisKey({ kind, name, count, state }: BasisItem): string | null {
    const named = name !== undefined && name !== '';
    const other = state === 'failed' ? `${kind}Failed` : state === 'missing' ? `${kind}Missing` : kind;
    switch (kind) {
        case 'search':
            if (state === 'failed') return 'searchFailed';
            if (!named) return 'searchAll';
            return count === undefined ? 'searchNamed' : count === 0 ? 'searchNone' : 'search';
        case 'product':
        case 'order':
            return named ? other : null;
        case 'slots':
            return named ? (state === 'missing' ? 'slotsMissing' : 'slots') : null;
        case 'system':
            return named ? (state === 'team' ? 'systemTeam' : state === 'confirm' ? 'systemConfirm' : other) : null;
        case 'identity':
            return state === 'missing' ? 'identityMissing' : 'identity';
        // Lo que ya sabía hacer, con su permiso (0.90.0): un cupón, un cobro, cancelar o mover una cita.
        case 'own':
            return named ? (state === 'team' ? 'ownTeam' : state === 'confirm' ? 'ownConfirm' : 'own') : null;
        case 'reviews':
            return state === 'failed' ? 'reviewsFailed' : state === 'missing' ? 'reviewsMissing' : named ? 'reviews' : 'reviewsAll';
        case 'balance':
            return named ? 'balance' : 'balanceAny';
        case 'photos':
            return named ? 'photos' : null;
        // Los casos (0.93.0): el que abrió y al que le sumó algo, con su número si lo dijo; «cases» es mirarlos.
        case 'case':
        case 'case_added':
            return named ? kind : `${kind}Any`;
        case 'source':
        case 'not_found':
        case 'order_change':
        case 'cart':
        case 'appointment_cancelled':
        case 'package_link':
        case 'quote':
        case 'charge':
        case 'file':
        case 'asked_team':
        case 'team_answer':
        case 'team_decision':
        case 'later':
        case 'procedure':
        case 'team':
        case 'moment':
            return named ? kind : null;
        case 'follow_up':
        case 'points':
        case 'services':
        case 'appointments':
        case 'packages':
        case 'packages_for_sale':
        case 'sales_quote':
        case 'sales_quotes':
        case 'cases':
        case 'qualification':
        case 'forms':
        case 'catalog_order':
        case 'media':
        case 'ad':
            return kind;
        default:
            return null;
    }
}

/** Dónde se cambia cada cosa. Solo para quien administra el agente. */
export function basisLink(item: BasisItem, workspace: string): string | null {
    if (item.gone) return null;
    if (item.kind === 'source') return item.id !== undefined ? libraryLink(workspace, item.id) : null;
    if (item.kind === 'procedure') return item.id !== undefined ? proceduresLink(workspace) : null;
    if (item.kind === 'system' || item.kind === 'own' || item.kind === 'sales_quote' || item.kind === 'case') return actionsLink(workspace);
    if (item.kind === 'charge') return chargesLink(workspace);
    return null;
}

/** Lo que siempre tiene en cuenta, en palabras («la ficha de tu negocio, tus instrucciones y 4 reglas»); null si no hay nada. */
export function baseText(base: ReplyBasis['base'], t: TFunction, locale: string): string | null {
    if (base === null) return null;
    const parts = [base.profile ? t('agentReply.base.profile') : '', base.instructions ? t('agentReply.base.instructions') : '', base.rules > 0 ? t('agentReply.base.rules', { count: base.rules }) : ''].filter((p) => p !== '');
    return parts.length > 0 ? new Intl.ListFormat(locale, { type: 'conjunction' }).format(parts) : null;
}

/* ---- Corregir ---- */

/** Lo primero que no cumplió una prueba: lo que esperaba, con el motivo, o lo que se revisa sin IA. */
export interface CheckProblem {
    text?: string;
    kind?: CriterionKind;
    reason?: string;
    check?: TestResult['checks'][number]['check'];
    expected?: unknown;
}

export interface FailedTest {
    id: string | null;
    name: string;
    /** Cuándo se había probado antes de esta corrección. */
    before_at: string | null;
    why: CheckProblem | null;
}

export interface CorrectionCheck {
    id: string;
    status: 'running' | 'done' | 'failed';
    total: number;
    done: number;
    /** La prueba de esta respuesta; null si no se guardó. */
    own: { status: 'waiting' | TestStatus; reply: string | null; why: CheckProblem | null } | null;
    /** Salían bien antes de la corrección y ahora fallan. */
    broken: FailedTest[];
    /** Ya fallaban. */
    still: FailedTest[];
    /** Nunca se habían probado. */
    first: FailedTest[];
    /** Las que no se pudieron correr. */
    errors: number;
}

/** Lo que costaría comprobar: se dice antes de gastarlo. */
export interface CorrectionTests {
    others: number;
    own: boolean;
    per_run: number;
    runs_left: number;
    ai: boolean;
}

export interface Correction {
    id: string;
    status: 'pending' | 'applied' | 'sent' | 'dismissed' | 'stale' | 'undone';
    mine: boolean;
    by: string | null;
    at: string | null;
    undone_by: string | null;
    undone_at: string | null;
    changes: ProposalChange[];
    can_undo: boolean;
    test: { id: string; name: string } | null;
    check: CorrectionCheck | null;
    tests: CorrectionTests | null;
}

/** Lo que propone la IA (sin cambios si primero pregunta algo). */
export interface CorrectionProposal {
    message: TrainingMessage;
    can_manage: boolean;
    tests: CorrectionTests | null;
}

/** Lo que no se pudo hacer además de aplicarla, en palabras. */
export type CorrectionProblems = Partial<Record<'rule' | 'test' | 'check', string>>;

/** Cómo queda una respuesta en el chat: corregida, en revisión o como estaba. */
export type AiFix = 'applied' | 'sent' | null;

export const fixOf = (status: Correction['status'] | null | undefined): AiFix => (status === 'applied' || status === 'sent' ? status : null);

const key = (ws: string, turn: string) => [...agentKeys.all(ws), 'reply', turn] as const;
const base = (ws: string, turn: string) => `${wsPath(ws)}/agent/turns/${turn}`;
const isRunning = (c: Correction | null | undefined): boolean => c?.check?.status === 'running';

export function useReplyBasis(ws: string, turn: string, enabled = true) {
    return useQuery({ queryKey: [...key(ws, turn), 'basis'], enabled, queryFn: ({ signal }) => api.get<ReplyBasis>(`${base(ws, turn)}/basis`, signal), staleTime: 60_000 });
}

/** La corrección que tiene esa respuesta. Mientras se comprueba, se vuelve a preguntar. */
export function useCorrection(ws: string, turn: string, enabled: boolean) {
    return useQuery({
        queryKey: [...key(ws, turn), 'correction'],
        enabled,
        queryFn: ({ signal }) => api.get<{ correction: Correction | null }>(`${base(ws, turn)}/correction`, signal),
        refetchInterval: (q) => (isRunning(q.state.data?.correction) ? 2500 : false),
    });
}

/** Los pasos de una corrección. Aplicar o deshacer cambia lo que sabe el agente: se vuelve a pedir lo que se esté viendo de él. */
export function useCorrectionActions(ws: string, turn: string) {
    const qc = useQueryClient();
    const put = (correction: Correction | null) => qc.setQueryData([...key(ws, turn), 'correction'], { correction });
    const changed = () => void qc.invalidateQueries({ queryKey: agentKeys.all(ws), predicate: (q) => q.queryKey[3] !== 'reply' });
    const url = (id: string, step: string) => `${base(ws, turn)}/correction/${id}/${step}`;
    return {
        propose: useMutation({
            mutationFn: ({ text, after }: { text: string; after?: string }) => api.post<CorrectionProposal>(`${base(ws, turn)}/correction`, { text, ...(after ? { after } : {}) }),
        }),
        apply: useMutation({
            mutationFn: ({ id, ...body }: { id: string; edits?: Record<number, ChangeDraft>; save_test: boolean; check: boolean }) =>
                api.post<{ correction: Correction; problems: CorrectionProblems }>(url(id, 'apply'), body),
            onSuccess: (r) => {
                put(r.correction);
                changed();
            },
        }),
        check: useMutation({ mutationFn: (id: string) => api.post<{ correction: Correction }>(url(id, 'check')), onSuccess: (r) => put(r.correction) }),
        undo: useMutation({
            mutationFn: (id: string) => api.post<{ correction: Correction; fix: AiFix }>(url(id, 'undo')),
            onSuccess: () => {
                put(null);
                changed();
            },
        }),
        dismiss: useMutation({ mutationFn: (id: string) => api.post<{ dismissed: boolean }>(url(id, 'dismiss')) }),
    };
}

/** Cuántas pruebas corre «Comprobar»: la de esta respuesta (si se guarda o ya la tiene) y las demás que quepan. */
export function testsToRun(tests: CorrectionTests, save: boolean): { total: number; own: boolean; others: number; left: number } {
    const own = save || tests.own;
    const others = Math.min(tests.others, Math.max(0, tests.per_run - (own ? 1 : 0)));
    return { total: others + (own ? 1 : 0), own, others, left: tests.others - others };
}

/** Lo que cuesta comprobar, en una frase. */
export function costText(tests: CorrectionTests, save: boolean, t: TFunction): string {
    const { total, own, others, left } = testsToRun(tests, save);
    const main = !own ? t('agentReply.cost.others', { count: others }) : others === 0 ? t('agentReply.cost.own') : t('agentReply.cost.both', { count: others, total });
    return left > 0 ? `${main} ${t('agentReply.cost.left', { count: left, max: tests.per_run })}` : main;
}

/** Por qué ahora no se puede comprobar; null si se puede. */
export function checkBlocked(tests: CorrectionTests | null, save: boolean): 'ai' | 'runs' | 'none' | null {
    if (tests === null || testsToRun(tests, save).total === 0) return 'none';
    if (!tests.ai) return 'ai';
    return tests.runs_left <= 0 ? 'runs' : null;
}

/**
 * Cómo salió la comprobación: `good`, nada empeoró; `broken`, ahora falla otra que antes salía bien; `own`, la corrección no logró lo que
 * se pidió; `error`, no se pudo comprobar.
 */
export type CheckOutcome = 'running' | 'good' | 'broken' | 'own' | 'error';

export function checkOutcome(check: CorrectionCheck): CheckOutcome {
    if (check.status === 'running') return 'running';
    if (check.own?.status === 'fail') return 'own';
    if (check.broken.length > 0) return 'broken';
    // Sin la prueba de esta respuesta, o sin ninguna, no se sabe si quedó bien.
    if (check.own !== null && check.own.status !== 'pass') return 'error';
    return check.done > check.errors ? 'good' : 'error';
}

/** Cuántas pruebas no se pudieron correr: la IA falló en ellas o la comprobación se cortó. */
export const notRun = (check: CorrectionCheck): number => (check.status === 'running' ? 0 : check.errors + (check.own?.status === 'error' ? 1 : 0) + Math.max(0, check.total - check.done));
