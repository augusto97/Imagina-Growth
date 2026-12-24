import { keepPreviousData, type QueryClient, useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback, useEffect, useRef, useState } from 'react';
import { keys, wsPath } from '@/api/queries';
import { noticeKeys } from '@/features/notices/api';
import { api, isApiError } from '@/lib/api';
import { once } from '@/lib/attempts';
import { usePollInterval, usePrivateChannel, useRealtimeBack } from '@/lib/realtime';
import { peopleKeys } from './people';
import type { CaseBrief, CaseDetail, CaseFilters, CaseIntake, CaseKind, CaseKindOption, CaseNew, CaseRoute, CaseSettings, CaseSettingsData, CasesPageData } from './types';

/*
 * Los casos (0.91.0): la lista, un caso, sus pasos, abrir uno y los ajustes. Rutas en hub/routes/api/cases.php. El formulario público tiene lo
 * suyo en `form/api.ts`.
 *
 * Cada paso contesta el caso como quedó, así la pantalla no espera otra vuelta; y lleva `since`, el último paso que se vio: si otra persona hizo
 * algo después, el hub no lo da (409) y manda lo nuevo para leerlo primero.
 */

export const caseKeys = {
    all: (ws: string) => ['ws', ws, 'cases'] as const,
    lists: (ws: string) => ['ws', ws, 'cases', 'list'] as const,
    list: (ws: string, filters: CaseFilters) => ['ws', ws, 'cases', 'list', filters] as const,
    one: (ws: string, id: string) => ['ws', ws, 'cases', 'one', id] as const,
    /** La respuesta que propone la IA con lo que había en `version`: aparte del caso, para no volver a pedirla con cada cambio. */
    answer: (ws: string, id: string, version: string | null) => ['ws', ws, 'cases', 'answer', id, version] as const,
    of: (ws: string, contact: string) => ['ws', ws, 'cases', 'for', contact] as const,
    fresh: (ws: string, from: string) => ['ws', ws, 'cases', 'new', from] as const,
    settings: (ws: string) => ['ws', ws, 'cases', 'settings'] as const,
};

const path = (ws: string) => `${wsPath(ws)}/cases`;

/** El registro completo de un periodo, en una hoja. */
export const caseRecordUrl = (ws: string, days: number) => `${path(ws)}/export?days=${days}`;

/** Un caso en PDF: para entregar, sin las notas ni los nombres del equipo; con `notes`, completo. */
export const casePdfUrl = (ws: string, id: string, notes: boolean) => `${path(ws)}/${id}/pdf${notes ? '?notes=1' : ''}`;

export const caseFileUrl = (ws: string, id: string, file: string, view = false) => `${path(ws)}/${id}/files/${file}${view ? '?view=1' : ''}`;

/** Una foto que todavía está en el chat. */
export const chatFileUrl = (ws: string, file: string) => `${wsPath(ws)}/inbox/attachments/${file}`;

export function useCaseList(ws: string, filters: CaseFilters, enabled: boolean) {
    const every = usePollInterval(30_000, 180_000);
    return useInfiniteQuery({
        queryKey: caseKeys.list(ws, filters),
        enabled,
        initialPageParam: 1,
        queryFn: ({ pageParam, signal }) => {
            const p = new URLSearchParams({ state: filters.state, days: String(filters.days) });
            if (filters.q !== '') p.set('q', filters.q);
            if (pageParam > 1) p.set('page', String(pageParam));
            return api.get<CasesPageData>(`${path(ws)}?${p.toString()}`, signal);
        },
        getNextPageParam: (last) => last.next_page,
        // Al cambiar de filtro, lo de antes sigue a la vista mientras llega lo nuevo: los conteos no parpadean.
        placeholderData: keepPreviousData,
        refetchInterval: every,
    });
}

/** Un caso. Al mirarlo se marca como visto, para que deje de decir que el cliente agregó algo. */
export function useCase(ws: string, id: string) {
    const every = usePollInterval(15_000, 90_000);
    return useQuery({
        queryKey: caseKeys.one(ws, id),
        queryFn: ({ signal }) => api.get<{ data: CaseDetail }>(`${path(ws)}/${id}`, signal).then((r) => r.data),
        refetchInterval: every,
    });
}

/** Los casos de una persona: su ficha y el panel del chat. */
export function useCasesOf(ws: string, contact: string, enabled = true) {
    return useQuery({
        queryKey: caseKeys.of(ws, contact),
        queryFn: ({ signal }) => api.get<{ data: CaseBrief[] }>(`${path(ws)}/for?contact=${contact}`, signal).then((r) => r.data),
        enabled,
    });
}

/** Lo que muestra un caso en otras partes: la lista, la franja de su chat y la ficha de la persona. */
export function refreshCases(qc: QueryClient, ws: string, of: { conversation?: string | null; contact?: string | null } = {}): void {
    void qc.invalidateQueries({ queryKey: caseKeys.lists(ws) });
    if (of.contact) void qc.invalidateQueries({ queryKey: caseKeys.of(ws, of.contact) });
    // Solo el chat, no lo que cuelga de él (sus acciones, su historial).
    if (of.conversation) void qc.invalidateQueries({ queryKey: peopleKeys.chat(ws, of.conversation), exact: true });
}

interface CaseMoved {
    case?: string;
    conversation?: string | null;
    contact?: string | null;
}

/** Lo que cambia otra persona, el agente o el cliente se ve en el momento. Sin tiempo real, la próxima consulta lo trae. */
export function useLiveCases(ws: string, open: string | null = null): void {
    const qc = useQueryClient();
    const refresh = useCallback(
        (moved: CaseMoved) => {
            refreshCases(qc, ws, moved);
            const id = moved.case ?? open;
            if (id) void qc.invalidateQueries({ queryKey: caseKeys.one(ws, id) });
        },
        [qc, ws, open],
    );
    usePrivateChannel(`workspace.${ws}.inbox`, 'case.updated', (payload) => refresh(payload ?? {}));
    useRealtimeBack(() => refresh({}));
}

/** Con archivos va como formulario; sin ellos, como JSON. */
function body(values: Record<string, unknown>, files: readonly File[]): FormData | Record<string, unknown> {
    if (files.length === 0) return values;
    const form = new FormData();
    for (const [key, value] of Object.entries(values)) {
        if (Array.isArray(value)) value.forEach((v) => form.append(`${key}[]`, String(v)));
        else if (typeof value === 'boolean') form.append(key, value ? '1' : '0');
        // Lo que no se eligió (null) no viaja: el hub lo lee como vacío.
        else if (typeof value === 'string' || typeof value === 'number') form.append(key, String(value));
    }
    files.forEach((file) => form.append('files[]', file, file.name));
    return form;
}

/** Los pasos que se dan en un caso, con lo que lleva cada uno. */
export type CaseStepInput =
    | { do: 'edit'; values: { kind?: CaseKind; subject?: string | null; what?: string; order?: string | null; appointment?: string | null; reference?: string | null } }
    | { do: 'note'; body: string; files: File[] }
    | { do: 'tell'; body: string; files: File[]; wait: boolean }
    | { do: 'assign'; owner: string | null; team: string | null }
    | { do: 'review' }
    | { do: 'wait'; on: 'customer' | 'other'; check_on: string | null }
    | { do: 'step'; key: string; done: boolean }
    | { do: 'extend'; until: string; reason: string }
    | { do: 'resolve'; answer: string; files: File[]; tell: boolean }
    | { do: 'reopen'; body: string; tell: boolean }
    | { do: 'cancel'; reason: string; tell: boolean };

/** El caso como está hoy, si el hub no dio el paso porque alguien más hizo algo primero. */
export function changedCase(error: unknown): CaseDetail | null {
    return isApiError(error) && error.status === 409 ? ((error.body as { data?: CaseDetail | null } | null)?.data ?? null) : null;
}

/** Lo que escribe algo y no puede salir dos veces por una red lenta. */
const WRITES: readonly CaseStepInput['do'][] = ['note', 'tell', 'extend', 'resolve', 'reopen'];

/** Dar un paso. Contesta el caso como quedó, o null si con eso la persona dejó de verlo (se lo pasó a alguien más). */
export function useCaseStep(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ do: step, ...input }: CaseStepInput): Promise<{ data: CaseDetail | null }> => {
            const { files = [], ...values } = input as Record<string, unknown> & { files?: File[] };
            const since = qc.getQueryData<CaseDetail>(caseKeys.one(ws, id))?.version ?? null;
            if (step === 'edit') return api.patch(`${path(ws)}/${id}`, { ...(values.values as object), since });
            const send = (more: Record<string, unknown> = {}) => api.post<{ data: CaseDetail | null }>(`${path(ws)}/${id}/${step}`, body({ ...values, ...more, since }, files));
            // Los archivos cuentan para saber si es lo mismo: dos fotos distintas sin texto son dos envíos.
            const same = { ...values, files: files.map((f) => `${f.name}:${f.size}:${f.lastModified}`) };
            return WRITES.includes(step) ? once(`case:${id}:${step}`, same, ({ client_id }) => send({ client_id })) : send();
        },
        onSuccess: ({ data }) => {
            if (data !== null) qc.setQueryData(caseKeys.one(ws, id), data);
        },
        onError: (error) => {
            const now = changedCase(error);
            if (now !== null) qc.setQueryData(caseKeys.one(ws, id), now);
        },
        onSettled: () => {
            const c = qc.getQueryData<CaseDetail>(caseKeys.one(ws, id));
            refreshCases(qc, ws, { conversation: c?.conversation_id, contact: c?.contact?.id });
        },
    });
}

/**
 * Abrir un caso lo marca como visto: lo que agregó el cliente deja de ser nuevo para todos y sus avisos quedan leídos. Devuelve desde cuándo era
 * nuevo, para seguir señalándolo mientras se lee.
 */
export function useSeenCase(ws: string, c: CaseDetail | undefined): string | null {
    const qc = useQueryClient();
    const [from, setFrom] = useState<{ id: string; at: string } | null>(null);
    const told = useRef('');
    const id = c?.id;
    const news = c?.news_at ?? null;
    // Lo primero sin ver manda: si agrega algo más mientras se lee, lo de antes sigue señalado.
    if (id !== undefined && news !== null && from?.id !== id) setFrom({ id, at: news });
    useEffect(() => {
        if (id === undefined || told.current === `${id}:${news ?? ''}`) return;
        told.current = `${id}:${news ?? ''}`;
        api.post<{ read: number }>(`${path(ws)}/${id}/seen`)
            .then(({ read }) => {
                if (read > 0) void qc.invalidateQueries({ queryKey: noticeKeys.all(ws) });
                if (news !== null) void qc.invalidateQueries({ queryKey: caseKeys.lists(ws) });
            })
            // Marcarlo como visto no es algo que la persona pidió: si falla, la próxima vez.
            .catch(() => {
                told.current = '';
            });
    }, [qc, ws, id, news]);
    return from !== null && from.id === id ? from.at : null;
}

/** La respuesta que propone la IA. No guarda nada: se pide una vez, al abrir la ventana de resolver. `version`: lo último del caso en ese momento. */
export function useCaseAnswer(ws: string, id: string, version: string | null, enabled: boolean) {
    return useQuery({
        queryKey: caseKeys.answer(ws, id, version),
        queryFn: () => api.post<{ data: { text: string; starter: string } }>(`${path(ws)}/${id}/answer`).then((r) => r.data),
        enabled,
        // Cerrar y volver a abrir la ventana sin que haya pasado nada no la vuelve a pedir: cada una cuesta.
        gcTime: 10 * 60_000,
        staleTime: Infinity,
        retry: false,
        refetchOnWindowFocus: false,
        refetchOnReconnect: false,
    });
}

/* --- Abrir uno --- */

/** De quién es: del chat que se está atendiendo o de una persona. */
export type CaseFrom = { conversation: string } | { contact: string };

const fromQuery = (from: CaseFrom) => new URLSearchParams(from).toString();

export function useCaseNew(ws: string, from: CaseFrom | null) {
    return useQuery({
        queryKey: caseKeys.fresh(ws, from === null ? '' : fromQuery(from)),
        queryFn: ({ signal }) => api.get<{ data: CaseNew }>(`${path(ws)}/new?${from === null ? '' : fromQuery(from)}`, signal).then((r) => r.data),
        enabled: from !== null,
        gcTime: 0,
        refetchOnWindowFocus: false,
    });
}

/** Las fechas y el mensaje si lo dijo otro día (`2026-12-23T15:04`); sin decir cuándo, desde ahora. */
export function useCaseDates(ws: string, from: CaseFrom | null, received: string | null) {
    return useQuery<{ kinds: CaseKindOption[]; route: CaseRoute }>({
        queryKey: [...caseKeys.fresh(ws, from === null ? '' : fromQuery(from)), 'dates', received],
        queryFn: ({ signal }) =>
            api
                .get<{ data: { kinds: CaseKindOption[]; route: CaseRoute } }>(`${path(ws)}/new/dates?${from === null ? '' : fromQuery(from)}${received ? `&received=${encodeURIComponent(received)}` : ''}`, signal)
                .then((r) => r.data),
        enabled: from !== null && received !== null,
        placeholderData: keepPreviousData,
        retry: false,
    });
}

/** Lo que propone la IA para «De qué es» y «Qué pasó»; null si no pudo. */
export function useCaseIntake(ws: string, from: CaseFrom | null, enabled: boolean) {
    return useQuery({
        queryKey: [...caseKeys.fresh(ws, from === null ? '' : fromQuery(from)), 'ai'] as const,
        queryFn: () => api.post<{ data: CaseIntake | null }>(`${path(ws)}/new/ai`, from ?? {}).then((r) => r.data),
        enabled: enabled && from !== null,
        gcTime: 0,
        staleTime: Infinity,
        retry: false,
        refetchOnWindowFocus: false,
        refetchOnReconnect: false,
    });
}

export interface NewCaseValues {
    kind: CaseKind;
    what: string;
    subject?: string;
    order?: string;
    appointment?: string;
    reference?: string;
    received?: string;
    owner?: string;
    team?: string;
    parent?: string;
    tell: boolean;
    attachments?: string[];
    client_id: string;
}

export function useOpenCase(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ from, values, files }: { from: CaseFrom; values: NewCaseValues; files: File[] }) => api.post<{ data: CaseDetail }>(path(ws), body({ ...from, ...values }, files)).then((r) => r.data),
        onSuccess: (c, { from }) => {
            qc.setQueryData(caseKeys.one(ws, c.id), c);
            refreshCases(qc, ws, { conversation: 'conversation' in from ? from.conversation : c.conversation_id, contact: c.contact?.id });
            // El primero hace aparecer «Casos» en el menú.
            void qc.invalidateQueries({ queryKey: keys.me });
        },
    });
}

/* --- Los ajustes --- */

export function useCaseSettings(ws: string, enabled = true) {
    return useQuery({ queryKey: caseKeys.settings(ws), queryFn: ({ signal }) => api.get<CaseSettingsData>(`${path(ws)}/settings`, signal), enabled });
}

export interface CaseSettingsPatch {
    kinds?: Partial<CaseSettings['kinds']>;
    owner?: string | null;
    team?: string | null;
    steps?: Partial<CaseSettings['steps']>;
    quiet?: boolean;
    menu?: boolean;
}

export function useSaveCaseSettings(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (values: CaseSettingsPatch) => api.patch<CaseSettingsData>(`${path(ws)}/settings`, values),
        onSuccess: (data) => {
            qc.setQueryData(caseKeys.settings(ws), data);
            // La página pública dice los tipos que quedaron prendidos, y el menú puede mostrar «Casos».
            void qc.invalidateQueries({ queryKey: [...caseKeys.all(ws), 'form'] });
            void qc.invalidateQueries({ queryKey: keys.me });
        },
    });
}
