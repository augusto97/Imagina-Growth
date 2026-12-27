import { type QueryClient, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import type {
    AgentLesson,
    AgentProposal,
    KnowledgeConflict,
    ProposalsResponse,
    AgentPerformance,
    AgentToday,
    AgentQuestion,
    AgentSettings,
    AgentSettingsResponse,
    ChatMessage,
    LessonStatus,
    LessonsResponse,
    MailRules,
    QuestionSaveAs,
    QuestionStatus,
    QuestionsResponse,
    ReviewFilter,
    ReviewResponse,
    SandboxResult,
    TurnDetail,
} from './types';
import type { DraftPatch } from './draftForm';
import type { DraftSummary } from './procedures';

/* Agente de ventas con IA (M11). */

export const agentKeys = {
    all: (ws: string) => ['ws', ws, 'agent'] as const,
    settings: (ws: string) => ['ws', ws, 'agent', 'settings'] as const,
    /** Cuelga de `settings`: quien invalida los ajustes también pone al día lo que se está editando. */
    studio: (ws: string) => ['ws', ws, 'agent', 'settings', 'draft'] as const,
    review: (ws: string, filter: ReviewFilter, days: number, page: number) => ['ws', ws, 'agent', 'review', filter, days, page] as const,
    turn: (ws: string, id: string) => ['ws', ws, 'agent', 'turn', id] as const,
    performance: (ws: string, days: number) => ['ws', ws, 'agent', 'performance', days] as const,
    today: (ws: string) => ['ws', ws, 'agent', 'today'] as const,
    lessons: (ws: string) => ['ws', ws, 'agent', 'lessons'] as const,
    questions: (ws: string, status: QuestionStatus) => ['ws', ws, 'agent', 'questions', status] as const,
    proposals: (ws: string, status: 'pending' | 'resolved') => ['ws', ws, 'agent', 'proposals', status] as const,
};

/** El desempeño del agente (0.10.0). */
export function useAgentPerformance(ws: string, days: number) {
    return useQuery({
        queryKey: agentKeys.performance(ws, days),
        queryFn: ({ signal }) => api.get<AgentPerformance>(`${wsPath(ws)}/agent/performance?days=${days}`, signal),
        staleTime: 60_000,
    });
}

/** «Lo de hoy» arriba del estudio (0.32.0, C5). */
export function useAgentToday(ws: string, enabled = true) {
    return useQuery({
        enabled,
        queryKey: agentKeys.today(ws),
        queryFn: ({ signal }) => api.get<AgentToday>(`${wsPath(ws)}/agent/today`, signal),
        staleTime: 60_000,
        refetchInterval: 120_000,
    });
}

/**
 * «Corregir y enseñar»: la respuesta correcta queda en «Lo que sabe» como pregunta frecuente (`faq`) o, si es cómo debe
 * responder, como una lección en «Lo que aprendió» (`lesson`, 0.12.0).
 */
export function useTeachTurn(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, question, answer, kind = 'faq' }: { id: string; question: string | null; answer: string; kind?: 'faq' | 'lesson' }) =>
            api.post<{ id: string; review_status: string; source?: { id: string; question: string }; lesson?: AgentLesson }>(`${wsPath(ws)}/agent/turns/${id}/teach`, {
                kind,
                question,
                answer,
            }),
        // También «Lo que sabe» (sus llaves cuelgan de las del agente).
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.all(ws) }),
    });
}

/** Lo que usa el agente en los chats: lo publicado (la bandeja). */
export function useAgentSettings(ws: string) {
    return useQuery({ queryKey: agentKeys.settings(ws), queryFn: ({ signal }) => api.get<AgentSettingsResponse>(`${wsPath(ws)}/agent/settings`, signal) });
}

/**
 * Lo que se edita en el estudio: lo publicado con el borrador encima (0.77.0). Hasta la 0.76.0 esta pantalla cargaba lo
 * publicado: después de guardar volvía a mostrar lo de antes y el siguiente guardado se llevaba lo pendiente.
 */
export function useAgentStudio(ws: string) {
    return useQuery({ queryKey: agentKeys.studio(ws), queryFn: ({ signal }) => api.get<AgentSettingsResponse>(`${wsPath(ws)}/agent/settings?view=draft`, signal) });
}

/** Guarda en el borrador solo lo que cambió, con cómo estaba (`draftForm.ts`); con `overwrite`, aunque otra persona lo haya cambiado. */
export function useSaveAgentSettings(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ patch, overwrite }: { patch: DraftPatch; overwrite?: boolean }) =>
            api.put<{ settings: AgentSettings; draft: DraftSummary }>(`${wsPath(ws)}/agent/settings`, { ...patch.changes, base: patch.base, draft: true, ...(overwrite ? { overwrite: true } : {}) }),
        onSuccess: (r) => {
            qc.setQueryData<AgentSettingsResponse>(agentKeys.studio(ws), (prev) => (prev ? { ...prev, settings: r.settings, draft: r.draft } : prev));
            void qc.invalidateQueries({ queryKey: agentKeys.settings(ws) });
            void qc.invalidateQueries({ queryKey: [...agentKeys.all(ws), 'config'] });
        },
    });
}

export function useAgentReview(ws: string, filter: ReviewFilter, days: number, page: number) {
    return useQuery({
        queryKey: agentKeys.review(ws, filter, days, page),
        queryFn: ({ signal }) => api.get<ReviewResponse>(`${wsPath(ws)}/agent/review?filter=${filter}&days=${days}&page=${page}`, signal),
    });
}

export function useAgentTurn(ws: string, id: string | null) {
    return useQuery({
        queryKey: agentKeys.turn(ws, id ?? ''),
        enabled: id !== null,
        queryFn: ({ signal }) => api.get<TurnDetail>(`${wsPath(ws)}/agent/turns/${id ?? ''}`, signal),
    });
}

export function useReviewTurn(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, status }: { id: string; status: 'ok' | 'wrong' | 'needs_fix' }) => api.put(`${wsPath(ws)}/agent/turns/${id}/review`, { review_status: status }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.all(ws) }),
    });
}

/** «Pruébalo» del correo (0.96.0): el mismo agente, con la forma de escribir que hay en la pantalla y sin guardarla. */
export function useTryMail(ws: string) {
    return useMutation({
        mutationFn: ({ text, mail }: { text: string; mail: Omit<MailRules, 'mode' | 'addresses'> }) =>
            api.post<SandboxResult>(`${wsPath(ws)}/agent/sandbox`, { messages: [{ role: 'user', content: text }], config: 'draft', situation: { channel: 'email' }, mail }),
    });
}

export function useSandbox(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        // Con el borrador por defecto; «Probar lo publicado» (`config: published`) y «Probar este procedimiento» (0.17.0).
        // Con varios agentes (0.23.0), `agent`: la clave, `main` o `route` («Según las reglas»); sin él, el principal.
        mutationFn: ({ messages, config = 'draft', procedure = null, agent = null }: { messages: ChatMessage[]; config?: 'draft' | 'published'; procedure?: string | null; agent?: string | null }) =>
            api.post<SandboxResult>(`${wsPath(ws)}/agent/sandbox`, { messages, config, ...(procedure ? { procedure } : {}), ...(agent ? { agent } : {}) }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.all(ws) }),
    });
}

/* ---- Lo que aprendió (0.12.0) ---- */

export function useAgentLessons(ws: string, enabled = true) {
    return useQuery({ queryKey: agentKeys.lessons(ws), queryFn: ({ signal }) => api.get<LessonsResponse>(`${wsPath(ws)}/agent/lessons`, signal), enabled });
}

/** Aprobar, descartar, volver a usar o cambiar el texto de una lección. */
export function useUpdateLesson(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, ...patch }: { id: string; lesson?: string; status?: LessonStatus; replaces?: string[] }) => api.patch<{ data: AgentLesson }>(`${wsPath(ws)}/agent/lessons/${id}`, patch),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.all(ws) }),
    });
}

/**
 * Una lección escrita por alguien del equipo: queda en uso desde ya. Con `replaces` (0.14.0), lo que chocaba o se repetía
 * deja de usarse.
 */
export function useCreateLesson(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ lesson, replaces = [] }: { lesson: string; replaces?: string[] }) =>
            api.post<{ data: AgentLesson }>(`${wsPath(ws)}/agent/lessons`, replaces.length > 0 ? { lesson, replaces } : { lesson }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.all(ws) }),
    });
}

/** «Te pregunta» (0.13.0): lo que el agente te pregunta para mejorar. */
export function useAgentQuestions(ws: string, status: QuestionStatus = 'pending', enabled = true) {
    return useQuery({
        queryKey: agentKeys.questions(ws, status),
        queryFn: ({ signal }) => api.get<QuestionsResponse>(`${wsPath(ws)}/agent/questions?status=${status}`, signal),
        enabled,
    });
}

export interface AnswerQuestionInput {
    id: string;
    answer: string;
    save_as: QuestionSaveAs;
    situation?: string | null;
    profile_key?: string | null;
    /** Lo que deja de usarse porque esta respuesta lo reemplaza (0.14.0). */
    replaces?: string[];
}

/** Se enteran todas las pantallas que la muestran (0.89.0): «Te pregunta», «Cómo va», el Inicio y «Pregúntale a la IA». */
export function questionChanged(qc: QueryClient, ws: string): void {
    for (const queryKey of [agentKeys.all(ws), ['ws', ws, 'home'], ['ws', ws, 'brief']]) void qc.invalidateQueries({ queryKey });
}

export function useAnswerQuestion(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, ...body }: AnswerQuestionInput) => api.post<{ data: AgentQuestion }>(`${wsPath(ws)}/agent/questions/${id}/answer`, body),
        onSuccess: () => questionChanged(qc, ws),
    });
}

export function useDismissQuestion(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<{ data: AgentQuestion }>(`${wsPath(ws)}/agent/questions/${id}/dismiss`),
        onSuccess: () => questionChanged(qc, ws),
    });
}

/** Que revise ya sus conversaciones (las preguntas llegan en uno o dos minutos). */
export function useReviewQuestions(ws: string) {
    return useMutation({ mutationFn: () => api.post<{ queued: boolean }>(`${wsPath(ws)}/agent/questions/review`) });
}

/* ---- El agente ordena lo que sabe (0.14.0) ---- */

/** Lo que propone arreglar en lo que sabe (pendientes) o lo que ya resolviste. */
export function useAgentProposals(ws: string, status: 'pending' | 'resolved' = 'pending', enabled = true) {
    return useQuery({
        queryKey: agentKeys.proposals(ws, status),
        queryFn: ({ signal }) => api.get<ProposalsResponse>(`${wsPath(ws)}/agent/proposals?status=${status}`, signal),
        enabled,
        // Mientras revisa, se vuelve a pedir hasta que termine.
        refetchInterval: (q) => (q.state.data?.reviewing ? 5000 : false),
    });
}

/** Aplicar la opción elegida: cambia lo que sabe en una sola transacción. */
export function useApplyProposal(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, option }: { id: string; option: number }) => api.post<{ data: AgentProposal }>(`${wsPath(ws)}/agent/proposals/${id}/apply`, { option }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.all(ws) }),
    });
}

/** «Así está bien»: no se vuelve a proponer lo mismo. */
export function useDismissProposal(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post<{ data: AgentProposal }>(`${wsPath(ws)}/agent/proposals/${id}/dismiss`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.proposals(ws, 'pending') }),
    });
}

/** Que revise ya todo lo que sabe (las propuestas llegan en uno o dos minutos). */
export function useReviewKnowledge(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ queued: boolean }>(`${wsPath(ws)}/agent/proposals/review`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: agentKeys.proposals(ws, 'pending') }),
    });
}

/** Antes de enseñarle algo: ¿choca o repite algo de lo que ya sabe? */
export function useCheckKnowledge(ws: string) {
    return useMutation({
        mutationFn: (input: { text: string; question?: string | null; ref?: string | null }) => api.post<{ conflicts: KnowledgeConflict[] }>(`${wsPath(ws)}/agent/knowledge/check`, input),
    });
}
