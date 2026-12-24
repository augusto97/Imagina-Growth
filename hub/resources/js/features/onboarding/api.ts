import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useRef } from 'react';
import { wsPath } from '@/api/queries';
import type { StrategyKey } from '@/features/strategies/types';
import { api, apiRequest } from '@/lib/api';
import type {
    ActivateRecommendedResponse,
    ActivationResult,
    AgentApplyInput,
    AgentApplyResponse,
    AgentLearn,
    AgentStartResponse,
    AgentStepDraft,
    AgentWhen,
    Onboarding,
    OnboardingStep,
    OnboardingStepKey,
    OnboardingUpdate,
    TryLive,
} from './types';

/* El asistente de configuración: el estado vive en el servidor, así se pausa y se retoma desde cualquier equipo. */

export const onboardingKeys = {
    state: (ws: string) => ['ws', ws, 'onboarding'] as const,
    learn: (ws: string) => ['ws', ws, 'onboarding', 'agent-learn'] as const,
    draft: (ws: string) => ['ws', ws, 'onboarding', 'agent-draft'] as const,
    live: (ws: string) => ['ws', ws, 'onboarding', 'agent-live'] as const,
};

const base = (ws: string) => `${wsPath(ws)}/onboarding`;

export function useOnboarding(ws: string, enabled = true) {
    return useQuery({
        queryKey: onboardingKeys.state(ws),
        queryFn: ({ signal }) => api.get<Onboarding>(base(ws), signal),
        staleTime: 15_000,
        // Mientras se espera la conexión del sitio o corre la importación, el paso avanza solo.
        refetchInterval: (query) => (waiting(query.state.data) ? 5_000 : false),
        enabled,
    });
}

export function useUpdateOnboarding(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (input: OnboardingUpdate) => api.put<Onboarding>(base(ws), input),
        onSuccess: (state) => {
            qc.setQueryData(onboardingKeys.state(ws), state);
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'home'] });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'strategies'] });
        },
    });
}

/** Paso 5: prende de una vez las recomendadas (o las que quedaron encendidas). */
export function useActivateRecommended(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        /** `discounts`: el descuento que se eligió para cada una (0, ninguno); las demás van con el recomendado. */
        mutationFn: ({ keys, discounts }: { keys: StrategyKey[]; discounts: Partial<Record<StrategyKey, number>> }) =>
            api.post<ActivateRecommendedResponse>(`${base(ws)}/strategies`, { keys, ...(Object.keys(discounts).length > 0 ? { discounts } : {}) }),
        onSuccess: (res) => {
            qc.setQueryData(onboardingKeys.state(ws), res.onboarding);
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'home'] });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'strategies'] });
        },
    });
}

/** «Tu agente aprende»: cómo va la lectura de la web y los chats; mientras corre, se pregunta cada 2 s. */
export function useAgentLearn(ws: string, enabled = true) {
    return useQuery({
        queryKey: onboardingKeys.learn(ws),
        queryFn: ({ signal }) => api.get<{ learn: AgentLearn }>(`${base(ws)}/agent/learn`, signal).then((r) => r.learn),
        refetchInterval: (query) => (query.state.data?.status === 'running' ? 2_000 : false),
        enabled,
    });
}

/** Empieza a leer la web y los chats (en la cola `ai`); la respuesta ya dice `running`. */
export function useStartLearning(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ learn: AgentLearn }>(`${base(ws)}/agent/learn`, {}).then((r) => r.learn),
        onSuccess: (learn) => qc.setQueryData(onboardingKeys.learn(ws), learn),
    });
}

/** Lo que la persona escribió en este paso y no guardó (0.81.0). Lo de esta pestaña manda: por eso no se vuelve a pedir. */
export function useAgentDraft(ws: string, enabled = true) {
    return useQuery({
        queryKey: onboardingKeys.draft(ws),
        queryFn: ({ signal }) => api.get<{ draft?: AgentStepDraft | null }>(`${base(ws)}/agent/draft`, signal).then((r) => r.draft ?? null),
        staleTime: Infinity,
        enabled,
    });
}

/** Reemplaza el borrador. Con `keepalive` llega aunque se cierre la pestaña (el navegador no deja si pesa más de 64 KB). */
export function saveAgentDraft(ws: string, draft: AgentStepDraft): Promise<void> {
    return apiRequest(`${base(ws)}/agent/draft`, { method: 'PUT', body: draft, keepalive: new Blob([JSON.stringify(draft)]).size < 60_000 });
}

/** Guarda lo aprobado: la plantilla, la ficha, las preguntas frecuentes y lo que queda por responder. */
export function useApplyAgentSetup(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (input: AgentApplyInput) => api.post<AgentApplyResponse>(`${base(ws)}/agent/apply`, input),
        onSuccess: (res) => {
            qc.setQueryData(onboardingKeys.state(ws), res.onboarding);
            // Ya quedó guardado: el servidor soltó el borrador.
            qc.setQueryData(onboardingKeys.draft(ws), null);
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'agent'] });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'home'] });
        },
    });
}

/** Deja al agente atendiendo, con cuándo responde. */
export function useStartAgent(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        // `follow_up` (0.73.0): «Retomar a quien deja de responder». `publish` (0.89.0): publica antes lo del borrador.
        mutationFn: (body: { when: AgentWhen; follow_up: boolean; publish?: true }) => api.post<AgentStartResponse>(`${base(ws)}/agent/start`, body),
        onSuccess: (res) => {
            qc.setQueryData(onboardingKeys.state(ws), res.onboarding);
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'agent'] });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'home'] });
        },
    });
}

/** Cada cuánto se pregunta por el chat de prueba: más seguido mientras se espera el mensaje o la respuesta. */
export const LIVE_POLL_MS = { waiting: 3_000, answered: 6_000 } as const;

/**
 * «Pruébalo desde tu celular» (0.20.0): el chat que llega desde el celular, en vivo. La primera pregunta va sin `since`
 * y el servidor responde su hora; las siguientes la reenvían (el reloj del navegador puede estar corrido). Solo pregunta
 * con la pestaña a la vista (TanStack Query no repite en segundo plano).
 */
export function useTryLive(ws: string, enabled: boolean) {
    const since = useRef<string | null>(null);
    return useQuery({
        queryKey: onboardingKeys.live(ws),
        queryFn: async ({ signal }) => {
            const query = since.current !== null ? `?since=${encodeURIComponent(since.current)}` : '';
            const res = await api.get<TryLive>(`${base(ws)}/agent/live${query}`, signal);
            since.current ??= res.since;
            return res;
        },
        refetchInterval: (query) => livePollMs(query.state.data),
        enabled,
        staleTime: 0,
        gcTime: 0,
    });
}

// ── Lógica pura ─────────────────────────────────────────────────────────────

/** Cada cuánto preguntar según lo que ya llegó: esperando el mensaje o la respuesta, cada 3 s; respondido, cada 6 s. */
export function livePollMs(live: TryLive | undefined): number {
    return live?.chat && !live.chat.waiting_reply ? LIVE_POLL_MS.answered : LIVE_POLL_MS.waiting;
}

/** El orden de los pasos lo da el servidor: una tienda conecta su web primero; un negocio de servicios, su WhatsApp. */
export function stepOrder(state: Pick<Onboarding, 'steps'>): OnboardingStepKey[] {
    return state.steps.map((s) => s.key);
}

function step<K extends OnboardingStepKey>(state: Pick<Onboarding, 'steps'>, key: K): Extract<OnboardingStep, { key: K }> | undefined {
    return state.steps.find((s): s is Extract<OnboardingStep, { key: K }> => s.key === key);
}

/** Hay algo que se espera solo (el sitio conectándose o la importación corriendo). */
export function waiting(state: Pick<Onboarding, 'steps' | 'current_step'> | undefined): boolean {
    if (state === undefined) {
        return false;
    }
    const connect = step(state, 'connect');
    const history = connect?.history;
    return (
        (state.current_step === 'connect' && connect !== undefined && !connect.done) ||
        history?.status === 'running' ||
        history?.status === 'queued' ||
        // Recién conectada: se espera a que la web empiece a mandar su historial.
        (state.current_step === 'connect' && connect?.done === true && history !== undefined && history.status === null && !history.done)
    );
}

/** El paso siguiente al actual (para «Continuar»). */
export function nextStep(state: Pick<Onboarding, 'steps'>, current: OnboardingStepKey): OnboardingStepKey {
    const order = stepOrder(state);
    const i = order.indexOf(current);
    return order[Math.min(i + 1, order.length - 1)] ?? 'done';
}

/** El avance de la barra de progreso, de 0 a 1. */
export function progressRatio(state: Pick<Onboarding, 'progress'>): number {
    return state.progress.total > 0 ? Math.min(1, state.progress.completed / state.progress.total) : 0;
}

/** El asistente se ofrece a quien no lo terminó ni lo saltó. */
export function shouldOffer(state: Pick<Onboarding, 'status'>): boolean {
    return state.status === 'not_started' || state.status === 'in_progress';
}

/** Cuántas quedaron prendidas tras el paso 5 y cuáles piden algo antes. */
export function summarizeActivation(results: readonly ActivationResult[]): { on: StrategyKey[]; pending: ActivationResult[] } {
    return {
        on: results.filter((r) => r.result === 'activated' || r.result === 'already_active').map((r) => r.key),
        pending: results.filter((r) => r.result !== 'activated' && r.result !== 'already_active'),
    };
}
