import { keepPreviousData, queryOptions, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import type { Ability } from '@/api/types';
import { api, isApiError } from '@/lib/api';
import type {
    ActivateInput,
    ActivateResponse,
    NeedsSetupError,
    PauseResponse,
    PendingScreen,
    PendingStepsResponse,
    PlanRequiredError,
    SectionStrategiesResponse,
    SectionStrategy,
    StrategySection,
    StrategyCatalog,
    StrategyDetail,
    StrategyGoal,
    StrategyKey,
    StrategyRequirement,
    StrategyStatus,
    StrategySummary,
    Vertical,
} from './types';

/* Hooks de TanStack Query de las estrategias y la lógica pura que comparten las pantallas. */

export const strategyKeys = {
    all: (ws: string) => ['ws', ws, 'strategies'] as const,
    detail: (ws: string, key: string) => ['ws', ws, 'strategies', key] as const,
    /** Las sugeridas de una sección (0.20.0); fuera de `all` para no refrescarlas con cada catálogo. */
    section: (ws: string, section: StrategySection) => ['ws', ws, 'section-strategies', section] as const,
    /** Lo que le falta a cada estrategia prendida en una pantalla (0.20.0). */
    steps: (ws: string, screen: PendingScreen) => ['ws', ws, 'strategy-steps', screen] as const,
};

const base = (ws: string) => `${wsPath(ws)}/strategies`;

/** El catálogo de la vertical del negocio (también para precargarlo al pasar el puntero por el menú). */
export function strategiesQuery(ws: string) {
    return queryOptions({ queryKey: strategyKeys.all(ws), queryFn: ({ signal }) => api.get<StrategyCatalog>(base(ws), signal), staleTime: 30_000 });
}

/** El catálogo; con `vertical`, ordena «Recomendadas para ti» para esa vertical en lugar de la del negocio. */
export function useStrategies(ws: string, enabled = true, vertical?: Vertical) {
    return useQuery({
        queryKey: vertical === undefined ? strategyKeys.all(ws) : [...strategyKeys.all(ws), { vertical }],
        queryFn: ({ signal }) => api.get<StrategyCatalog>(vertical === undefined ? base(ws) : `${base(ws)}?vertical=${encodeURIComponent(vertical)}`, signal),
        staleTime: 30_000,
        enabled,
    });
}

export function useStrategy(ws: string, key: string | undefined) {
    return useQuery({
        queryKey: strategyKeys.detail(ws, key ?? ''),
        queryFn: ({ signal }) => api.get<StrategyDetail>(`${base(ws)}/${encodeURIComponent(key ?? '')}`, signal),
        enabled: key !== undefined && key !== '',
    });
}

/** La estrategia como quedaría con otro descuento (0.84.0): la promesa, los pasos y la vista previa. Con el recomendado no pregunta. */
export function useStrategyWith(ws: string, key: string | undefined, discount: number | null) {
    return useQuery({
        queryKey: [...strategyKeys.detail(ws, key ?? ''), { discount }],
        queryFn: ({ signal }) => api.get<StrategyDetail>(`${base(ws)}/${encodeURIComponent(key ?? '')}?discount=${discount ?? ''}`, signal),
        enabled: key !== undefined && key !== '' && discount !== null,
        staleTime: 5 * 60_000,
        placeholderData: keepPreviousData,
    });
}

/**
 * Activar o pausar cambia el catálogo, el Inicio, el asistente y el menú (0.15.0: sus herramientas aparecen solas,
 * `workspace.in_use` de /api/me): se refrescan todos.
 */
function useInvalidate(ws: string) {
    const qc = useQueryClient();
    return (detail: StrategyDetail) => {
        qc.setQueryData(strategyKeys.detail(ws, detail.key), detail);
        void qc.invalidateQueries({ queryKey: strategyKeys.all(ws), exact: true });
        void qc.invalidateQueries({ queryKey: ['ws', ws, 'home'] });
        void qc.invalidateQueries({ queryKey: ['ws', ws, 'onboarding'] });
        void qc.invalidateQueries({ queryKey: ['ws', ws, 'section-summary'] });
        void qc.invalidateQueries({ queryKey: ['ws', ws, 'section-strategies'] });
        void qc.invalidateQueries({ queryKey: ['ws', ws, 'strategy-steps'] });
        void qc.invalidateQueries({ queryKey: ['me'] });
    };
}

export function useActivateStrategy(ws: string) {
    const refresh = useInvalidate(ws);
    return useMutation({
        mutationFn: ({ key, input }: { key: StrategyKey; input?: ActivateInput }) =>
            api.post<ActivateResponse>(`${base(ws)}/${encodeURIComponent(key)}/activate`, input ?? {}),
        onSuccess: refresh,
    });
}

export function usePauseStrategy(ws: string) {
    const refresh = useInvalidate(ws);
    return useMutation({
        mutationFn: (key: StrategyKey) => api.post<PauseResponse>(`${base(ws)}/${encodeURIComponent(key)}/pause`),
        onSuccess: refresh,
    });
}

/** Las estrategias que más ayudan en Conversaciones o Clientes (0.20.0, docs/diseno/enfoque-v3.md §2.2). */
export function useSectionStrategies(ws: string, section: StrategySection, enabled = true) {
    return useQuery({
        queryKey: strategyKeys.section(ws, section),
        queryFn: ({ signal }) => api.get<SectionStrategiesResponse>(`${wsPath(ws)}/sections/${section}/strategies`, signal),
        staleTime: 30_000,
        enabled,
    });
}

/**
 * «Ahora no» (por persona, 30 días; la guarda el servidor) y su «Deshacer». La tarjeta sale de la lista en el momento y
 * la sección vuelve a pedir la suya: la siguiente del mismo puesto puede ocupar el lugar.
 */
export function useDismissSectionStrategy(ws: string, section: StrategySection) {
    const qc = useQueryClient();
    const key = strategyKeys.section(ws, section);
    const path = (strategy: StrategyKey) => `${wsPath(ws)}/sections/${section}/strategies/${encodeURIComponent(strategy)}/dismiss`;
    const refresh = () => void qc.invalidateQueries({ queryKey: key });
    const dismiss = useMutation({
        mutationFn: (strategy: StrategyKey) => api.post<{ until: string }>(path(strategy)),
        onMutate: (strategy) => {
            qc.setQueryData<SectionStrategiesResponse>(key, (old) => (old ? { ...old, data: old.data.filter((s) => s.key !== strategy) } : old));
        },
        onSettled: refresh,
    });
    const undo = useMutation({ mutationFn: (strategy: StrategyKey) => api.delete<unknown>(path(strategy)), onSettled: refresh });
    return { dismiss, undo };
}

/** Lo que le falta a cada estrategia prendida que usa esta pantalla (0.20.0, docs/diseno/enfoque-v3.md §2.3). */
export function usePendingSteps(ws: string, screen: PendingScreen, enabled = true) {
    return useQuery({
        queryKey: strategyKeys.steps(ws, screen),
        queryFn: ({ signal }) => api.get<PendingStepsResponse>(`${wsPath(ws)}/strategies/pending-steps?screen=${screen}`, signal),
        staleTime: 30_000,
        enabled,
    });
}

// ── Lógica pura ─────────────────────────────────────────────────────────────

/** Prendida (funcionando, con un problema que revisar o esperando que Meta apruebe sus textos de WhatsApp). */
export function isOn(status: StrategyStatus): boolean {
    return status === 'active' || status === 'attention' || status === 'waiting';
}

/** Se puede activar desde el catálogo (los requisitos obligatorios los revisa el servidor y los devuelve si faltan). */
export function canActivate(strategy: Pick<StrategySummary, 'status'>): boolean {
    return strategy.status === 'available' || strategy.status === 'paused' || strategy.status === 'needs_setup';
}

/** Lo que pide escribir antes de prender (el enlace de Google o el número del botón de WhatsApp). */
export function inlineInputs(strategy: Pick<StrategySummary, 'requirements'>): ('google_review_url' | 'wa_number')[] {
    const out: ('google_review_url' | 'wa_number')[] = [];
    for (const r of strategy.requirements) {
        if (!r.met && r.key === 'google_url') out.push('google_review_url');
        if (!r.met && r.key === 'wa_number') out.push('wa_number');
    }
    return out;
}

/**
 * Los datos que pide la estrategia y siguen vacíos: mientras falte uno, «Prender» no se puede tocar (antes se tocaba y
 * el servidor respondía que faltaba configurarla).
 */
export function missingInputs(strategy: Pick<StrategySummary, 'requirements'>, inputs: ActivateInput): ('google_review_url' | 'wa_number')[] {
    const required = inlineInputs({ requirements: strategy.requirements.filter((r) => r.required) });
    return required.filter((field) => (inputs[field] ?? '').trim() === '');
}

/** «Recomendadas para ti» en el orden que mandó el servidor. */
export function forYou(catalog: Pick<StrategyCatalog, 'for_you' | 'data'>): StrategySummary[] {
    return catalog.for_you.map((key) => catalog.data.find((s) => s.key === key)).filter((s): s is StrategySummary => s !== undefined);
}

/** La persona tiene todos los permisos que pide la estrategia para activarla o pausarla. */
export function canManage(strategy: Pick<StrategySummary, 'abilities'>, abilities: readonly Ability[]): boolean {
    return strategy.abilities.every((a) => abilities.includes(a));
}

/** Los requisitos obligatorios que faltan, en el orden en que conviene resolverlos. */
export function blockingRequirements(strategy: Pick<StrategySummary, 'requirements'>): StrategyRequirement[] {
    return strategy.requirements.filter((r) => r.required && !r.met);
}

/** El primer paso para dejarla funcionando: el requisito que falta, o null si ya se puede activar. */
export function nextFix(strategy: Pick<StrategySummary, 'requirements'>): StrategyRequirement | null {
    return blockingRequirements(strategy)[0] ?? null;
}

/** El catálogo agrupado por objetivo, en el orden de los objetivos; las que le sirven al negocio primero en cada grupo. */
export function byGoal(catalog: Pick<StrategyCatalog, 'goals' | 'data'>): { goal: StrategyGoal; items: StrategySummary[] }[] {
    return catalog.goals
        .map((g) => ({
            goal: g.key,
            items: catalog.data.filter((s) => s.goal === g.key).sort((a, b) => Number(b.relevant) - Number(a.relevant)),
        }))
        .filter((g) => g.items.length > 0);
}

/** El error de activar, para mostrar qué falta (422) o qué plan la incluye (402). */
export function activationProblem(error: unknown): { kind: 'needs_setup'; body: NeedsSetupError } | { kind: 'plan_required'; body: PlanRequiredError } | null {
    if (isApiError(error, 'needs_setup') || isApiError(error, 'coming_soon')) {
        return { kind: 'needs_setup', body: error.body as NeedsSetupError };
    }
    if (isApiError(error, 'plan_required')) {
        return { kind: 'plan_required', body: error.body as PlanRequiredError };
    }
    return null;
}

/**
 * Las sugeridas que se muestran en la sección (hasta 2): solo las que la persona puede activar y nunca la misma que ya
 * propone «Empieza por aquí» (`nextTo`, p. ej. `estrategias/payment_pending`).
 */
export function sectionSuggestions(data: readonly SectionStrategy[], abilities: readonly Ability[], nextTo: string | null, max = 2): SectionStrategy[] {
    return data.filter((s) => canManage(s, abilities) && nextTo !== `estrategias/${s.key}`).slice(0, max);
}
