import { hashKey, keepPreviousData, type QueryClient, type QueryKey, useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api, isApiError } from '@/lib/api';
import { isRealtimeConnected, usePollInterval } from '@/lib/realtime';
import { useEffect, useState } from 'react';
import { addHistoryPage, type ChatHistory, eventTouchesList, type ListPages, mergeListPages, withFirstPage } from './lib';
import type { StartChatBody } from './newChat';
import { confirmSending, endSending, startSending } from './sending';
import type { AutoReplyBody } from './autoReply';
import type { ConfirmPaymentBody, ConfirmPaymentResult } from './chatPayment';
import type { SavedNote } from './mentions/types';
import type { AccessLink } from '@/features/agenda/types';
import { noticeKeys } from '@/features/notices/api';
import type {
    AiMode,
    AiMemory,
    ChatActions,
    ChatHistoryPage,
    ChatQuestionSet,
    ContactPanelData,
    ConversationDetail,
    ConversationList,
    ConversationStatus,
    InboxAgent,
    InboxBadge,
    InboxChannel,
    InboxMetrics,
    InboxPeek,
    InboxProduct,
    InboxProductOption,
    AutoReplySettings,
    BlockedPerson,
    InboxSettings,
    InboxTemplate,
    InboxUpload,
    InboxView,
    LibraryFile,
    LibraryFileUse,
    QuickReply,
    QuickRepliesMeta,
    QuickReplyPlace,
    QuickReplyUse,
    SendBody,
    SendResult,
    ServiceLevelData,
    ServiceSettings,
    StartChatTask,
    SuggestedFile,
    SuggestionSource,
    ShippingAddress,
    ShippingQuote,
} from './types';
import { type MetricsPeriod, metricsQuery } from './metricsPeriod';

/*
 * Bandeja (M11). La lista y el chat abiertos se consultan cada 5 s; con Reverb conectado, cada 30 s (los cambios llegan
 * por el canal). Cada acción refresca solo lo que cambia (docs/rendimiento.md §7.1, 6): el chat con la respuesta de la
 * API y la lista; nunca las plantillas, las respuestas rápidas, el equipo ni las métricas.
 */

export const POLL_MS = 5000;

export interface ListFilters {
    view: InboxView;
    status: ConversationStatus | 'all';
    q: string;
    label: string;
    intent: string;
    channel: InboxChannel | '';
    /** Solo los chats con nota baja (1–2) o de un tema de «Desempeño» (0.18.0; `topicName` es para mostrarlo). */
    quality?: 'low' | '';
    topic?: string;
    topicName?: string;
    /** Solo las que tienen una respuesta de la IA esperando aprobación (0.22.0). */
    ai_review?: boolean;
    /** «Te preguntan» (0.87.0): solo los chats donde la IA espera que el equipo le conteste algo. */
    ai_question?: boolean;
    /** Solo las que atiende un agente de IA (0.23.0; `main` = el principal). */
    ai_agent?: string;
    /** El orden (C8, 0.27.0): sin él, lo más reciente primero; `waiting`, quién lleva más esperando. */
    sort?: 'waiting';
    /** Solo los chats de un equipo (0.39.0, `itm_…`). */
    team?: string;
    /** «No leídos» (0.59.1): solo los chats con mensajes sin leer, con cualquier vista y filtro. */
    unread?: boolean;
    /** Buscar, o pedir cómo terminaron (0.88.0), pasó el estado de «Abiertas» a «Todas» (0.78.0): al quitarlo vuelve, y no cuenta como un filtro puesto. */
    widened?: boolean;
    /** De una cifra de «Ahora» (0.88.0): los de una persona (`usr_…`; `assigneeName` es para mostrarlo) o los que no tiene nadie (`none`). */
    assignee?: string;
    assigneeName?: string;
    /** El nombre del `team`, si se llegó por la cola de un equipo. */
    teamName?: string;
    /** Los que esperan a una persona hace más de tantos minutos. */
    waited?: number;
    /** Los que la IA atiende sola en este momento. */
    ai_alone?: boolean;
    /** «Cómo terminó» (0.88.0): la clave de un resultado, o `none` los que se cerraron sin decirlo (`outcomeName` es para mostrarlo). */
    outcome?: string;
    outcomeName?: string;
    /** De una cifra de «Cómo terminaron los chats»: quién los cerró (`usr_…`, `ai` o `system`) y entre qué días, con los dos incluidos. */
    closed_by?: string;
    closedByName?: string;
    closed_from?: string;
    closed_to?: string;
}

export const inboxKeys = {
    all: (ws: string) => ['ws', ws, 'inbox'] as const,
    lists: (ws: string) => ['ws', ws, 'inbox', 'list'] as const,
    list: (ws: string, f: ListFilters) => ['ws', ws, 'inbox', 'list', f] as const,
    details: (ws: string) => ['ws', ws, 'inbox', 'conversation'] as const,
    detail: (ws: string, id: string) => ['ws', ws, 'inbox', 'conversation', id] as const,
    panel: (ws: string, id: string) => ['ws', ws, 'inbox', 'panel', id] as const,
    replies: (ws: string) => ['ws', ws, 'inbox', 'replies'] as const,
    templates: (ws: string, conversationId?: string) => ['ws', ws, 'inbox', 'templates', ...(conversationId ? [conversationId] : [])] as const,
    agents: (ws: string) => ['ws', ws, 'inbox', 'agents'] as const,
    settings: (ws: string) => ['ws', ws, 'inbox', 'settings'] as const,
    metrics: (ws: string, period: MetricsPeriod) => ['ws', ws, 'inbox', 'metrics', period] as const,
    products: (ws: string, q: string) => ['ws', ws, 'inbox', 'products', q] as const,
    productOptions: (ws: string, conversation: string, product: string) => ['ws', ws, 'inbox', 'product-options', conversation, product] as const,
    directPayment: (ws: string, conversation: string, items: string) => ['ws', ws, 'inbox', 'direct-payment', conversation, items] as const,
    badge: (ws: string) => ['ws', ws, 'inbox', 'badge'] as const,
    labels: (ws: string) => ['ws', ws, 'inbox', 'labels'] as const,
    // Debajo del chat: lo que cambia en él (llegó un mensaje, terminó una acción) también cambia qué se puede hacer.
    chatActions: (ws: string, id: string) => ['ws', ws, 'inbox', 'conversation', id, 'actions'] as const,
    /** Lo programado y los recordatorios del chat. */
    later: (ws: string, id: string) => ['ws', ws, 'inbox', 'later', id] as const,
    questionSets: (ws: string) => ['ws', ws, 'inbox', 'question-sets'] as const,
    blocked: (ws: string) => ['ws', ws, 'inbox', 'blocked'] as const,
    libraryFiles: (ws: string) => ['ws', ws, 'inbox', 'library-files'] as const,
    /** Mi estado (0.88.0, `myStatus.ts`) y la pestaña «Ahora» (`now/api.ts`). */
    status: (ws: string) => ['ws', ws, 'inbox', 'status'] as const,
    now: (ws: string) => ['ws', ws, 'inbox', 'now'] as const,
};

/** Lo que va en «Tomar el chat»: a quién se veía asignado; sin el chat en la caché, nada (el hub no lo compara). */
function seenAssignee(c: ConversationDetail | undefined): { seen?: string | null } {
    return c ? { seen: c.assignee?.id ?? null } : {};
}

/** Las etiquetas de los chats que la persona ve, las más usadas primero (el filtro de la lista, C8 0.27.0). */
export function useInboxLabels(ws: string, enabled: boolean) {
    return useQuery({
        queryKey: inboxKeys.labels(ws),
        queryFn: ({ signal }) => api.get<{ data: string[] }>(`${wsPath(ws)}/inbox/labels`, signal),
        enabled,
        staleTime: 60_000,
        select: (r) => r.data,
    });
}

/** El archivo de un mensaje del chat (lo sirve el hub con los permisos del chat). */
export function attachmentUrl(ws: string, id: string, download = false): string {
    return `${wsPath(ws)}/inbox/attachments/${id}${download ? '?download=1' : ''}`;
}

/** Chats sin leer y los que esperan a una persona (la pestaña del navegador y los avisos, 0.9.0). */
export function useInboxBadge(ws: string, enabled: boolean, intervalMs: number) {
    return useQuery({
        queryKey: inboxKeys.badge(ws),
        queryFn: ({ signal }) => api.get<InboxBadge>(`${wsPath(ws)}/inbox/badge`, signal),
        enabled,
        refetchInterval: intervalMs,
        refetchIntervalInBackground: true,
    });
}

export function fetchPeek(ws: string, id: string): Promise<InboxPeek> {
    return api.get<InboxPeek>(`${wsPath(ws)}/inbox/conversations/${id}/peek`);
}

/** ¿La respuesta es el chat completo (con sus mensajes)? Así se deja en la caché sin volver a pedirlo. */
function isConversationDetail(data: unknown, id: string): data is ConversationDetail {
    if (typeof data !== 'object' || data === null) return false;
    const d = data as { id?: unknown; messages?: unknown };
    return d.id === id && Array.isArray(d.messages);
}

/** Los filtros de la lista en la URL de la API; `before` es el `next_before` de la página anterior (0.26.1). */
export function listQuery(f: ListFilters, before?: string | null): string {
    const p = new URLSearchParams();
    if (f.view !== 'all') p.set('view', f.view);
    p.set('status', f.status);
    if (f.q.trim() !== '') p.set('q', f.q.trim());
    if (f.label !== '') p.set('label', f.label);
    if (f.intent !== '') p.set('intent', f.intent);
    if (f.channel !== '') p.set('channel', f.channel);
    if (f.quality === 'low') p.set('quality', 'low');
    if (f.topic) p.set('topic', f.topic);
    if (f.ai_review) p.set('ai_review', '1');
    if (f.ai_question) p.set('ai_question', '1');
    if (f.ai_agent) p.set('ai_agent', f.ai_agent);
    if (f.team) p.set('team', f.team);
    if (f.unread) p.set('unread', '1');
    if (f.sort === 'waiting') p.set('sort', 'waiting');
    if (f.assignee) p.set('assignee', f.assignee);
    if (f.waited) p.set('waited', String(f.waited));
    if (f.ai_alone) p.set('ai_alone', '1');
    if (f.outcome) p.set('outcome', f.outcome);
    if (f.closed_by) p.set('closed_by', f.closed_by);
    if (f.closed_from) p.set('closed_from', f.closed_from);
    if (f.closed_to) p.set('closed_to', f.closed_to);
    if (before) p.set('before', before);
    return `?${p.toString()}`;
}

/**
 * Lo que la lista necesita de su consulta: la de la página (`useConversations`) o una de prueba. Con más páginas,
 * `hasNextPage` y `fetchNextPage` piden la siguiente.
 */
export interface ConversationListQuery {
    data: ConversationList | undefined;
    isPending: boolean;
    isError: boolean;
    error: Error | null;
    refetch: () => unknown;
    hasNextPage?: boolean;
    isFetchingNextPage?: boolean;
    fetchNextPage?: () => unknown;
}

/**
 * La lista por páginas (E1, 0.26.1): la siguiente se pide con el `next_before` de la última. En la vuelta de respaldo TanStack
 * pide de nuevo todas las páginas cargadas, cada una con el cursor de la anterior recién traída, y `mergeListPages` las junta
 * sin repetir chats; los conteos son los de la primera. Con un aviso en vivo, y sin tiempo real cada 5 s, solo se pide la
 * primera (0.84.0, `applyInboxBatch`): con 25 páginas cargadas eran 26 peticiones por mensaje.
 */
export function useConversations(ws: string, f: ListFilters) {
    const qc = useQueryClient();
    useEffect(() => {
        const timer = setInterval(() => {
            if (!isRealtimeConnected() && document.visibilityState === 'visible' && pagedLists(qc, ws).length > 0) applyInboxBatch(qc, ws, { ...emptyBatch(), lists: true });
        }, POLL_MS);
        return () => clearInterval(timer);
    }, [qc, ws]);
    const every = usePollInterval(POLL_MS);
    return useInfiniteQuery({
        queryKey: inboxKeys.list(ws, f),
        queryFn: ({ signal, pageParam }) => api.get<ConversationList>(`${wsPath(ws)}/inbox/conversations${listQuery(f, pageParam)}`, signal),
        initialPageParam: null as string | null,
        getNextPageParam: (last) => last.next_before ?? undefined,
        select: mergeListPages,
        placeholderData: keepPreviousData,
        refetchInterval: (query) => ((query.state.data?.pages.length ?? 0) > 1 ? 60_000 : every),
    });
}

export function useConversation(ws: string, id: string | undefined) {
    const every = usePollInterval(POLL_MS);
    return useQuery({
        queryKey: inboxKeys.detail(ws, id ?? ''),
        queryFn: ({ signal }) => api.get<ConversationDetail>(`${wsPath(ws)}/inbox/conversations/${id ?? ''}`, signal),
        enabled: id !== undefined,
        refetchInterval: every,
    });
}

/**
 * «Ver mensajes anteriores» (E2, 0.26.1): cada página llega con `GET …/history?before=` desde el `next_before` del chat (o
 * de la página anterior) y se junta con lo que el chat tenía a la vista (`addHistoryPage`). Vive mientras el chat está
 * abierto (el chat se monta de nuevo al cambiar de conversación).
 */
export function useChatHistory(ws: string, chat: ConversationDetail) {
    const [history, setHistory] = useState<ChatHistory | null>(null);
    const cursor = history ? history.next : (chat.next_before ?? null);
    const load = useMutation({
        // `shown`: el chat tal como estaba al pedir la página (si llega un mensaje mientras tanto, no queda un hueco).
        mutationFn: ({ before }: { before: string; shown: ConversationDetail }) =>
            api.get<ChatHistoryPage>(`${wsPath(ws)}/inbox/conversations/${chat.id}/history?before=${encodeURIComponent(before)}`),
        onSuccess: (page, { shown }) => setHistory((prev) => addHistoryPage(prev, shown, page)),
    });
    return {
        history,
        /** Hay más por cargar y se sabe desde dónde. */
        canLoad: (history ? history.hasMore : chat.has_more) && cursor !== null,
        loading: load.isPending,
        error: load.error,
        /** Desde dónde se carga la página siguiente. */
        cursor,
        loadOlder: () => {
            if (cursor !== null && !load.isPending) load.mutate({ before: cursor, shown: chat });
        },
    };
}

/**
 * La conversación que ya tiene abierta el chat, para el perfil de al lado (0.21.0: el visitante de la web): lee la misma
 * caché sin pedirla otra vez al montar; el chat la sigue consultando.
 */
export function useConversationSnapshot(ws: string, id: string) {
    return useQuery({
        queryKey: inboxKeys.detail(ws, id),
        queryFn: ({ signal }) => api.get<ConversationDetail>(`${wsPath(ws)}/inbox/conversations/${id}`, signal),
        staleTime: Number.POSITIVE_INFINITY,
    });
}

/** Respuestas que dicen «este chat ya no está para ti»: sin permiso, no existe o se borró. */
const GONE = [403, 404, 410];

export function chatIsGone(error: unknown): boolean {
    return isApiError(error) && GONE.includes(error.status);
}

/**
 * ¿El chat abierto ya no está para esta persona? (0.84.0) Lee lo que ya pidió el chat, sin pedir nada, y solo vuelve a pintar si eso
 * cambia: el chat dice qué pasó y la columna del perfil no se abre para repetir el mismo error.
 */
export function useChatGone(ws: string, id: string | undefined): boolean {
    const { error } = useQuery({
        queryKey: inboxKeys.detail(ws, id ?? ''),
        queryFn: ({ signal }) => api.get<ConversationDetail>(`${wsPath(ws)}/inbox/conversations/${id ?? ''}`, signal),
        enabled: false,
        notifyOnChangeProps: ['error'],
    });
    return id !== undefined && chatIsGone(error);
}

/** La IA olvida un dato de lo que recuerda de la persona (`index`) o todo (0.12.0). */
export function useForgetAiMemory(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (index: number | null) => api.delete<{ ai_memory: AiMemory | null }>(`${wsPath(ws)}/inbox/conversations/${id}/ai-memory${index === null ? '' : `?index=${index}`}`),
        onSuccess: () => void qc.invalidateQueries({ queryKey: inboxKeys.panel(ws, id) }),
    });
}

/**
 * «Sumar compra en el local» (0.56.0): acredita los puntos con la clave del diálogo (la misma clave devuelve la misma
 * suma) y vuelve a pedir el panel para ver el saldo nuevo.
 */
export function useCreditInStore(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: { amount: string; note?: string; idempotency_key: string }) =>
            api.post<{ points: number; balance: number }>(`${wsPath(ws)}/inbox/conversations/${id}/in-store-purchases`, body),
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: inboxKeys.panel(ws, id) });
            void qc.invalidateQueries({ queryKey: ['ws', ws, 'loyalty'] });
        },
    });
}

/**
 * «Confirmar pago» (0.32.0, C4): el sitio pasa el pedido a «procesando» y, si se pide, sale «Recibimos tu pago». Vuelve a
 * pedir el panel (el pedido ya no espera pago) y el chat (la línea de la historia y el aviso).
 */
export function useConfirmPayment(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: ConfirmPaymentBody) => api.post<{ data: ConfirmPaymentResult }>(`${wsPath(ws)}/inbox/conversations/${id}/confirm-payment`, body).then((r) => r.data),
        onSettled: () => {
            void qc.invalidateQueries({ queryKey: inboxKeys.panel(ws, id) });
            void qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, id) });
            void qc.invalidateQueries({ queryKey: inboxKeys.lists(ws) });
        },
    });
}

/**
 * «Nuevo chat» y `bandeja?contacto=` (C1, 0.27.0): abre el chat de la persona o lo crea vacío (POST inbox/conversations,
 * sin enviar nada). Responde el ID del chat; la lista se vuelve a pedir para que aparezca.
 */
export function useStartChat(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: StartChatBody) => api.post<StartChatResult>(`${wsPath(ws)}/inbox/conversations`, body),
        onSuccess: () => void qc.invalidateQueries({ queryKey: inboxKeys.lists(ws) }),
    });
}

export interface StartChatResult {
    conversation_id: string;
    created: boolean;
    contact_created: boolean;
}

export function useContactPanel(ws: string, id: string | undefined) {
    return useQuery({
        queryKey: inboxKeys.panel(ws, id ?? ''),
        queryFn: ({ signal }) => api.get<ContactPanelData>(`${wsPath(ws)}/inbox/conversations/${id ?? ''}/panel`, signal),
        enabled: id !== undefined,
        staleTime: 30_000,
    });
}

/**
 * Lo que cambia con un evento de la bandeja en tiempo real (solo trae IDs): las listas y ese chat. Un cambio de estado de
 * un mensaje (`delivery`, 0.10.3) solo pide de nuevo ese chat. Desde la 0.42.0 un evento con conversación pide de nuevo
 * solo ese chat (antes, todos los chats guardados); sin conversación, todos.
 */
export function invalidateConversations(qc: QueryClient, ws: string, event?: { conversation?: string | null; reason?: string | null }): void {
    const batch = emptyBatch();
    addToBatch(batch, event ?? {});
    applyInboxBatch(qc, ws, batch);
}

/** Lo que juntan los eventos de una ventana (0.42.0): si cambian las listas, todos los chats o solo algunos. */
export interface InboxEventBatch {
    lists: boolean;
    allChats: boolean;
    chats: Set<string>;
    /** Los chats en los que cambió lo programado: alguien lo puso, salió o se canceló porque el cliente escribió (0.84.0). */
    later?: Set<string>;
}

/** Ventana del freno de los eventos en tiempo real: el primero sale enseguida y los de la ventana, juntos al final. */
export const REALTIME_THROTTLE_MS = 750;

function emptyBatch(): InboxEventBatch {
    return { lists: false, allChats: false, chats: new Set() };
}

function addToBatch(batch: InboxEventBatch, event: { conversation?: string | null; reason?: string | null }): void {
    if (!event.conversation) {
        batch.lists = true;
        batch.allChats = true;
        return;
    }
    batch.chats.add(event.conversation);
    if (event.reason === 'scheduled' || event.reason === 'reminder') (batch.later ??= new Set()).add(event.conversation);
    if (eventTouchesList(event.reason)) batch.lists = true;
}

/** Una petición que tarda más que esto ya no va a llegar (se cortó la red): se suelta para poder pedir otra. */
const STUCK_MS = 20_000;

/** En lo que cambió: no se sabe qué (volvió la conexión), hay que pedirlo todo. */
const ANYTHING = '*';

/** Lo que se está pidiendo por un aviso en vivo y lo que cambió desde que salió esa petición (null: nada). */
const refreshing = new WeakMap<QueryClient, Map<string, { again: Set<string> | null }>>();

/**
 * Pide de nuevo algo de la bandeja por un aviso en vivo, sin cancelar lo que viene en camino (0.84.0). Con mensajes entrando
 * uno tras otro, cada aviso cancelaba la petición del anterior y la lista se quedaba quieta justo cuando más chats llegaban.
 * Los avisos que llegan mientras tanto se juntan y al terminar se pide una vez más.
 */
export async function refreshLive(
    qc: QueryClient,
    queryKey: QueryKey,
    changed: Iterable<string> = [],
    run: (changed: ReadonlySet<string>) => Promise<unknown> = () => refetchLive(qc, queryKey),
): Promise<void> {
    const running = refreshing.get(qc) ?? new Map<string, { again: Set<string> | null }>();
    refreshing.set(qc, running);
    const id = hashKey(queryKey);
    const current = running.get(id);
    if (current) {
        current.again = new Set([...(current.again ?? []), ...changed]);
        return;
    }
    const own: { again: Set<string> | null } = { again: new Set(changed) };
    running.set(id, own);
    try {
        while (own.again !== null) {
            const batch: ReadonlySet<string> = own.again;
            own.again = null;
            await run(batch);
        }
    } finally {
        running.delete(id);
    }
}

async function refetchLive(qc: QueryClient, queryKey: QueryKey): Promise<void> {
    const ask = async () => {
        let timer: ReturnType<typeof setTimeout> | undefined;
        const stuck = new Promise<boolean>((resolve) => {
            timer = setTimeout(() => resolve(true), STUCK_MS);
        });
        const late = await Promise.race([qc.invalidateQueries({ queryKey }, { cancelRefetch: false }).then(() => false), stuck]);
        clearTimeout(timer);
        if (late) await qc.cancelQueries({ queryKey });
    };
    // Si ya venía una de antes (la consulta de cada rato), pudo salir antes del cambio: al terminar se pide otra.
    const older = qc.isFetching({ queryKey }) > 0;
    await ask();
    if (older) await ask();
}

/** Las listas a la vista con más de una página cargada. */
function pagedLists(qc: QueryClient, ws: string) {
    return qc
        .getQueryCache()
        .findAll({ queryKey: inboxKeys.lists(ws), type: 'active' })
        .filter((q) => ((q.state.data as Partial<ListPages> | undefined)?.pages?.length ?? 0) > 1);
}

/** Las listas a la vista. Con varias páginas cargadas se pide solo la primera y, si no alcanza (`withFirstPage`), todas. */
async function refreshLists(qc: QueryClient, ws: string, changed: ReadonlySet<string>): Promise<void> {
    const lists = inboxKeys.lists(ws);
    const paged = changed.has(ANYTHING) ? [] : pagedLists(qc, ws);
    if (paged.length > 0 && !(await Promise.all(paged.map((q) => refreshFirstPage(qc, ws, q.queryKey, changed)))).includes(false)) {
        // Las que no se ven (otro filtro) quedan por pedir para cuando se abran.
        void qc.invalidateQueries({ queryKey: lists, type: 'inactive', refetchType: 'none' });
        return;
    }
    await refetchLive(qc, lists);
}

async function refreshFirstPage(qc: QueryClient, ws: string, queryKey: QueryKey, changed: ReadonlySet<string>): Promise<boolean> {
    const filters = queryKey[4] as ListFilters;
    // Estas no van en el orden del último mensaje.
    if (filters.sort === 'waiting' || filters.view === 'needs_person') return false;
    const signal = typeof AbortSignal.timeout === 'function' ? AbortSignal.timeout(STUCK_MS) : undefined;
    const fresh = await api.get<ConversationList>(`${wsPath(ws)}/inbox/conversations${listQuery(filters)}`, signal).catch(() => null);
    const busy = () => qc.getQueryState(queryKey)?.fetchStatus === 'fetching';
    // «Ver más» en camino: al llegar dejaría la primera página de antes. Se espera un momento.
    for (let i = 0; busy() && i < 50; i++) await new Promise((resolve) => setTimeout(resolve, 100));
    const list = qc.getQueryData<ListPages>(queryKey);
    const next = fresh && list && !busy() ? withFirstPage(list, fresh, changed) : null;
    if (next !== null) qc.setQueryData<ListPages>(queryKey, next);
    return next !== null;
}

/** Pide de nuevo lo que dice el lote: las listas a la vista y los chats que cambiaron. */
export function applyInboxBatch(qc: QueryClient, ws: string, batch: InboxEventBatch): void {
    if (batch.lists) void refreshLive(qc, inboxKeys.lists(ws), batch.allChats ? [ANYTHING] : batch.chats, (changed) => refreshLists(qc, ws, changed));
    if (batch.allChats) {
        void refreshLive(qc, inboxKeys.details(ws));
        return;
    }
    batch.chats.forEach((id) => void refreshLive(qc, inboxKeys.detail(ws, id)));
    batch.later?.forEach((id) => void refreshLive(qc, inboxKeys.later(ws, id)));
}

/**
 * Freno de los eventos de la bandeja en tiempo real (0.42.0, docs/rendimiento.md): con muchos chats activos llegan
 * varios por segundo y cada uno volvía a pedir la lista (todas sus páginas) y todos los chats guardados. El primero sale
 * enseguida; los que llegan durante `waitMs` se juntan en un solo lote al final de la ventana, así nada se pierde y el
 * hub recibe como mucho una lista por ventana.
 */
export function createEventBatcher(flush: (batch: InboxEventBatch) => void, waitMs = REALTIME_THROTTLE_MS, now: () => number = () => Date.now()) {
    let pending: InboxEventBatch | null = null;
    let timer: ReturnType<typeof setTimeout> | null = null;
    let last = Number.NEGATIVE_INFINITY;
    const run = () => {
        timer = null;
        last = now();
        const batch = pending;
        pending = null;
        if (batch) flush(batch);
    };
    return {
        push(event: { conversation?: string | null; reason?: string | null }): void {
            pending ??= emptyBatch();
            addToBatch(pending, event);
            if (timer !== null) return;
            const elapsed = now() - last;
            if (elapsed >= waitMs) run();
            else timer = setTimeout(run, waitMs - elapsed);
        },
        cancel(): void {
            if (timer !== null) clearTimeout(timer);
            timer = null;
            pending = null;
        },
    };
}

/**
 * Acciones sobre una conversación. La que devuelve el chat lo deja en la caché tal cual (sin volver a pedirlo) y
 * refresca la lista; enviar un mensaje o una nota pide de nuevo solo ese chat.
 */
/** Chats por petición de «Devolver varios a la IA» (el tope del hub). */
const GIVE_BACK_MAX = 50;

/** «Devolver a la IA» varios chats a la vez (0.77.0): cuántos volvieron y cuántos se quedaron como estaban. */
export function useGiveBackMany(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (ids: string[]) => {
            const total = { returned: 0, skipped: 0 };
            for (let i = 0; i < ids.length; i += GIVE_BACK_MAX) {
                const done = await api.post<{ returned: number; skipped: number }>(`${wsPath(ws)}/inbox/conversations/give-back`, { conversations: ids.slice(i, i + GIVE_BACK_MAX) });
                total.returned += done.returned;
                total.skipped += done.skipped;
            }
            return total;
        },
        onSettled: () => void qc.invalidateQueries({ queryKey: inboxKeys.all(ws) }),
    });
}

export function useConversationActions(ws: string, id: string) {
    const qc = useQueryClient();
    const base = `${wsPath(ws)}/inbox/conversations/${id}`;
    const lists = () => void qc.invalidateQueries({ queryKey: inboxKeys.lists(ws) });
    const chat = () => void qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, id) });
    const replaced = (data: ConversationDetail) => {
        qc.setQueryData(inboxKeys.detail(ws, id), data);
        lists();
    };
    return {
        /**
         * Un texto se ve en el chat apenas se envía («Enviando…», 0.10.3, `sending.ts`) y se cambia por el del servidor al
         * confirmarlo; si falla, se queda como «No salió». Los de un chat van de a uno y en orden (0.85.0): dos seguidos no mezclan
         * sus mensajes cuando uno es largo y sale en varios.
         */
        send: useMutation({
            scope: { id: `inbox-send:${id}` },
            mutationFn: (body: SendBody) => api.post<SendResult>(`${base}/messages`, body),
            onMutate: (body: SendBody) => {
                if (body.type === 'text' && body.text) startSending(id, { clientId: body.client_id, text: body.text, replyTo: body.reply_to ?? null });
            },
            onError: (_e, body) => endSending(id, body.client_id),
            onSuccess: (_r, body) => confirmSending(id, body.client_id, qc.getQueryData<ConversationDetail>(inboxKeys.detail(ws, id))?.messages ?? []),
            onSettled: () => {
                chat();
                lists();
            },
        }),
        /** «Volver a enviar» un mensaje que no salió (0.84.0): es el mismo mensaje, que baja al final del chat. */
        retry: useMutation({
            mutationFn: (messageId: string) => api.post<SendResult>(`${base}/messages/${messageId}/retry`),
            onSettled: () => {
                chat();
                lists();
            },
        }),
        assign: useMutation({
            /** `seen`: al asignárselo uno mismo, a quién se veía asignado (0.81.0, como en «Tomar»). */
            mutationFn: ({ userId, seen }: { userId: string | null; seen?: string | null }) => api.post<ConversationDetail>(`${base}/assign`, { user_id: userId, ...(seen !== undefined ? { seen } : {}) }),
            onSuccess: replaced,
            onError: () => {
                chat();
                lists();
            },
        }),
        update: useMutation({
            mutationFn: (body: { status?: ConversationStatus; labels?: string[]; ai_mode?: AiMode }) => api.patch<ConversationDetail>(base, body),
            onSuccess: replaced,
        }),
        handoff: useMutation({
            mutationFn: (reason: string) => api.post<ConversationDetail>(`${base}/handoff`, { reason }),
            onSuccess: replaced,
        }),
        /** Poner y quitar etiquetas (0.81.0): solo las que cambian, sin tocar las que puso otra persona. */
        labels: useMutation({
            mutationFn: ({ add = [], remove = [] }: { add?: string[]; remove?: string[] }) =>
                api.patch<ConversationDetail>(base, { ...(add.length > 0 ? { labels_add: add } : {}), ...(remove.length > 0 ? { labels_remove: remove } : {}) }),
            onSuccess: (data) => {
                replaced(data);
                void qc.invalidateQueries({ queryKey: inboxKeys.labels(ws) });
            },
        }),
        /**
         * «Tomar el chat»: queda asignado a quien lo toma y la IA se pausa mientras atiende (0.8.0). Dice a quién se veía
         * asignado (0.81.0): si otra persona lo tomó un momento antes, el hub lo avisa y el chat se pone al día.
         */
        take: useMutation({
            mutationFn: () => api.post<ConversationDetail>(`${base}/take`, seenAssignee(qc.getQueryData<ConversationDetail>(inboxKeys.detail(ws, id)))),
            onSuccess: replaced,
            onError: () => {
                chat();
                lists();
            },
        }),
        /** Nota interna o, con `for_ai`, instrucción para la IA en este chat (0.16.0, hasta 500 caracteres). `mentions` (0.88.0): a quién se eligió con «@». */
        note: useMutation({
            mutationFn: (note: string | { body: string; for_ai?: boolean; mentions?: string[] }) => api.post<SavedNote>(`${base}/notes`, typeof note === 'string' ? { body: note } : note),
            onSuccess: chat,
        }),
        /** «Quitar» una instrucción para la IA: deja de regir en este chat (la nota queda en la historia). */
        clearInstruction: useMutation({
            mutationFn: (noteId: string) => api.delete<{ ok: boolean }>(`${base}/ai-instructions/${noteId}`),
            onSuccess: chat,
        }),
        /** Sube un archivo para enviarlo (imagen, PDF, video o audio; 0.9.0) o una nota de voz grabada (`voice`, 0.37.0). */
        upload: useMutation({
            mutationFn: ({ file, voice = false }: { file: File; voice?: boolean }) => {
                const form = new FormData();
                form.append('file', file);
                if (voice) form.append('voice', '1');
                return api.post<InboxUpload>(`${base}/attachments`, form);
            },
        }),
        /** Le pone nombre al contacto desde el chat. */
        rename: useMutation({
            mutationFn: (body: { first_name: string; last_name: string | null }) => api.patch<ConversationDetail>(`${base}/contact`, body),
            onSuccess: (data) => {
                replaced(data);
                void qc.invalidateQueries({ queryKey: inboxKeys.panel(ws, id) });
            },
        }),
        read: useMutation({
            // Lo decide el hub: si el chat es de otra persona, sigue sin leer para ella (0.78.0).
            mutationFn: () => api.post<{ ok: boolean; read?: boolean }>(`${base}/read`),
            onSuccess: (r) => (r.read === false ? undefined : lists()),
        }),
        /** A quien nombraron en una nota (0.88.0) ya tiene el chat a la vista: deja de contar en «Te nombraron» y su aviso de la campana queda leído. */
        named: useMutation({
            mutationFn: () => api.post<{ ok: boolean }>(`${base}/mentions/seen`),
            onSuccess: () => {
                qc.setQueryData<ConversationDetail>(inboxKeys.detail(ws, id), (now) => (now?.mention ? { ...now, mention: { ...now.mention, seen: true } } : now));
                lists();
                void qc.invalidateQueries({ queryKey: noticeKeys.list(ws) });
                void qc.invalidateQueries({ queryKey: noticeKeys.unread(ws) });
            },
        }),
        /** «Marcar como no leído» (0.78.0). */
        unread: useMutation({
            mutationFn: () => api.post<{ ok: boolean }>(`${base}/unread`),
            onSuccess: lists,
        }),
        /** Sugerencia de la IA para el último mensaje o, con su id, para uno del cliente (0.16.0), con lo que leyó. */
        suggest: useMutation({
            mutationFn: (messageId?: string) =>
                api.post<{ suggestion: string | null; sources?: SuggestionSource[]; files?: SuggestedFile[]; asks?: string[] }>(`${base}/suggest`, messageId ? { message_id: messageId } : {}),
        }),
        /**
         * «Cambiar de agente» (0.23.0, `main` = el principal). Si la respuesta es el chat, queda en la caché; si no, se
         * vuelve a pedir.
         */
        changeAgent: useMutation({
            mutationFn: (agent: string) => api.put<unknown>(`${base}/ai-agent`, { agent }),
            onSuccess: (data) => {
                if (isConversationDetail(data, id)) {
                    replaced(data);
                    return;
                }
                chat();
                lists();
            },
        }),
        /** «Transcribir» o «Volver a mirar» lo que mandó el cliente (0.16.0): el chat se actualiza al terminar. */
        understand: useMutation({
            mutationFn: (attachmentId: string) => api.post<{ ok: boolean; key: string }>(`${wsPath(ws)}/inbox/attachments/${attachmentId}/understand`),
            onSuccess: chat,
        }),
    };
}

export function useQuickReplies(ws: string) {
    return useQuery({
        queryKey: inboxKeys.replies(ws),
        queryFn: ({ signal }) => api.get<{ data: QuickReply[]; meta?: QuickRepliesMeta }>(`${wsPath(ws)}/inbox/quick-replies`, signal),
        staleTime: 5 * 60_000,
    });
}

/** Lo que se guarda de una respuesta rápida; el archivo va aparte (`attach`). */
export type QuickReplyInput = Pick<QuickReply, 'shortcut' | 'title' | 'body'> & { location: QuickReplyPlace | null };

export function useQuickReplyActions(ws: string) {
    const qc = useQueryClient();
    const done = () => void qc.invalidateQueries({ queryKey: inboxKeys.replies(ws) });
    const base = `${wsPath(ws)}/inbox/quick-replies`;
    return {
        /** Con `file`, la respuesta nace con su archivo (así una que solo lleva el PDF se guarda de una vez). */
        create: useMutation({
            mutationFn: ({ file, ...r }: QuickReplyInput & { file?: File | null }) => {
                if (!file) return api.post<QuickReply>(base, r);
                const form = new FormData();
                form.append('shortcut', r.shortcut);
                form.append('title', r.title);
                form.append('body', r.body);
                if (r.location) {
                    for (const [key, value] of Object.entries(r.location)) {
                        if (value !== null && value !== undefined) form.append(`location[${key}]`, String(value));
                    }
                }
                form.append('file', file);
                return api.post<QuickReply>(base, form);
            },
            onSuccess: done,
        }),
        update: useMutation({
            mutationFn: ({ id, ...r }: QuickReplyInput & { id: string }) => api.put<QuickReply>(`${base}/${id}`, r),
            onSuccess: done,
        }),
        remove: useMutation({
            mutationFn: (id: string) => api.delete<{ ok: boolean }>(`${base}/${id}`),
            onSuccess: done,
        }),
        /** El PDF del catálogo, la imagen del QR de pago… (0.32.0): queda guardado con la respuesta. */
        attach: useMutation({
            mutationFn: ({ id, file }: { id: string; file: File }) => {
                const form = new FormData();
                form.append('file', file);
                return api.post<QuickReply>(`${base}/${id}/file`, form);
            },
            onSuccess: done,
        }),
        detach: useMutation({
            mutationFn: (id: string) => api.delete<QuickReply>(`${base}/${id}/file`),
            onSuccess: done,
        }),
    };
}

/** Prepara una respuesta rápida para este chat: el texto con los datos de esta persona y su archivo listo (0.32.0). */
export function useQuickReplyUse(ws: string, conversationId: string) {
    return useMutation({
        mutationFn: (replyId: string) =>
            api.post<{ data: QuickReplyUse }>(`${wsPath(ws)}/inbox/conversations/${conversationId}/quick-replies/${replyId}/use`).then((r) => r.data),
    });
}

/** Los archivos de la biblioteca que se pueden mandar («@», 0.87.0). Llegan con el chat: la lista abre al instante. */
export function useLibraryFiles(ws: string, enabled: boolean) {
    return useQuery({
        queryKey: inboxKeys.libraryFiles(ws),
        queryFn: ({ signal }) => api.get<{ data: LibraryFile[] }>(`${wsPath(ws)}/inbox/library-files`, signal),
        staleTime: 5 * 60_000,
        enabled,
    });
}

/** Deja uno listo en este chat: el adjunto o, con `link` y donde el canal no recibe archivos, el texto con su enlace. */
export function useLibraryFileUse(ws: string, conversationId: string) {
    return useMutation({
        mutationFn: ({ id, link }: { id: string; link: boolean }) =>
            api.post<{ data: LibraryFileUse }>(`${wsPath(ws)}/inbox/conversations/${conversationId}/library-files/${id}/use`, link ? { link: true } : {}).then((r) => r.data),
    });
}

/**
 * Plantillas aprobadas de WhatsApp: solo cuando hacen falta (ventana cerrada o al abrir «Plantilla»). Con el chat, solo las
 * que se pueden enviar por su número (0.77.0): cada cuenta de Meta tiene las suyas.
 */
export function useInboxTemplates(ws: string, enabled = true, conversationId?: string) {
    return useQuery({
        queryKey: inboxKeys.templates(ws, conversationId),
        queryFn: ({ signal }) =>
            api.get<{ data: InboxTemplate[] }>(`${wsPath(ws)}/inbox/templates${conversationId ? `?conversation=${encodeURIComponent(conversationId)}` : ''}`, signal),
        staleTime: 5 * 60_000,
        enabled,
    });
}

export function useInboxProducts(ws: string, q: string, enabled: boolean) {
    return useQuery({
        queryKey: inboxKeys.products(ws, q),
        queryFn: ({ signal }) => api.get<{ data: InboxProduct[] }>(`${wsPath(ws)}/inbox/products?q=${encodeURIComponent(q)}`, signal),
        enabled,
        placeholderData: keepPreviousData,
    });
}

/** Las opciones de un producto variable, en vivo de la tienda del chat (0.24.2). */
export function useProductOptions(ws: string, conversationId: string, productId: string, enabled: boolean) {
    return useQuery({
        queryKey: inboxKeys.productOptions(ws, conversationId, productId),
        queryFn: ({ signal }) =>
            api.get<{ data: InboxProductOption[] }>(`${wsPath(ws)}/inbox/conversations/${conversationId}/products/${productId}/options`, signal),
        enabled,
        staleTime: 30_000,
        retry: false,
    });
}

/**
 * ¿El carrito se puede cobrar con un enlace directo? (0.75.0) Lo dice la tienda en vivo: solo si nada se envía. `items`:
 * `sellCart.directItems` («» sin productos, que no pregunta).
 */
export function useDirectPayment(ws: string, conversationId: string, items: string) {
    return useQuery({
        queryKey: inboxKeys.directPayment(ws, conversationId, items),
        queryFn: ({ signal }) => api.get<{ direct: boolean; shipping?: boolean }>(`${wsPath(ws)}/inbox/conversations/${conversationId}/direct-payment?items=${encodeURIComponent(items)}`, signal),
        enabled: items !== '',
        staleTime: 60_000,
        retry: false,
    });
}

/** Las formas de envío de la tienda para unos productos y una dirección, con el total de cada una (0.80.0). */
export function useShippingQuote(ws: string, conversationId: string) {
    return useMutation({
        mutationFn: (body: { items: SendBody['items']; address?: ShippingAddress }) => api.post<ShippingQuote>(`${wsPath(ws)}/inbox/conversations/${conversationId}/shipping-quote`, body),
    });
}

/**
 * Las personas que atienden la bandeja, con quién está disponible. `poll` (0.42.0): se vuelven a pedir cada minuto solo
 * mientras se miran (Ajustes o el menú de asignar abierto); el menú cerrado no consulta cada minuto.
 */
export function useInboxAgents(ws: string, poll = true) {
    return useQuery({
        queryKey: inboxKeys.agents(ws),
        queryFn: ({ signal }) => api.get<{ data: InboxAgent[] }>(`${wsPath(ws)}/inbox/agents`, signal),
        refetchInterval: poll ? 60_000 : false,
    });
}

export function useInboxSettings(ws: string) {
    return useQuery({
        queryKey: inboxKeys.settings(ws),
        queryFn: ({ signal }) => api.get<InboxSettings>(`${wsPath(ws)}/inbox/settings`, signal),
    });
}

export function useSaveInboxSettings(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (s: Pick<InboxSettings, 'auto_assign' | 'rules' | 'routing'>) => api.put<InboxSettings>(`${wsPath(ws)}/inbox/settings`, s),
        onSuccess: (data) => qc.setQueryData(inboxKeys.settings(ws), data),
    });
}

/** PUT inbox/auto-reply: la bienvenida y la ausencia sin IA (0.32.0, C10). */
export function useSaveAutoReply(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: AutoReplyBody) => api.put<{ auto_reply: AutoReplySettings }>(`${wsPath(ws)}/inbox/auto-reply`, body),
        onSuccess: (data) => qc.setQueryData<InboxSettings>(inboxKeys.settings(ws), (old) => (old ? { ...old, auto_reply: data.auto_reply } : old)),
    });
}

/** Atención medible (0.47.0): tiempo máximo de respuesta, encuesta al cerrar y cierre por inactividad. */
export function useSaveService(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: ServiceSettings) => api.put<{ service: ServiceLevelData }>(`${wsPath(ws)}/inbox/service`, body),
        onSuccess: (data) => qc.setQueryData<InboxSettings>(inboxKeys.settings(ws), (old) => (old ? { ...old, service: data.service } : old)),
    });
}

/** Mostrarle al cliente que ya leyeron su mensaje (0.80.0). */
export function useSaveReadReceipts(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (enabled: boolean) => api.put<{ read_receipts: boolean }>(`${wsPath(ws)}/inbox/read-receipts`, { enabled }),
        onSuccess: (data) => qc.setQueryData<InboxSettings>(inboxKeys.settings(ws), (old) => (old ? { ...old, read_receipts: data.read_receipts } : old)),
    });
}

/** Las personas bloqueadas (0.80.0). */
export function useBlockedPeople(ws: string) {
    return useQuery({
        queryKey: inboxKeys.blocked(ws),
        queryFn: ({ signal }) => api.get<{ data: BlockedPerson[] }>(`${wsPath(ws)}/inbox/blocked`, signal),
        select: (r) => r.data,
    });
}

/** «Bloquear» y «Desbloquear» de un chat (0.80.0). */
export function useBlockChat(ws: string, id: string) {
    const qc = useQueryClient();
    const path = `${wsPath(ws)}/inbox/conversations/${id}/block`;
    const done = (data: ConversationDetail) => {
        qc.setQueryData(inboxKeys.detail(ws, id), data);
        void qc.invalidateQueries({ queryKey: inboxKeys.lists(ws) });
        void qc.invalidateQueries({ queryKey: inboxKeys.blocked(ws) });
    };
    return {
        block: useMutation({ mutationFn: () => api.post<ConversationDetail>(path), onSuccess: done }),
        unblock: useMutation({ mutationFn: () => api.delete<ConversationDetail>(path), onSuccess: done }),
    };
}

export function useInboxMetrics(ws: string, period: MetricsPeriod) {
    return useQuery({
        queryKey: inboxKeys.metrics(ws, period),
        queryFn: ({ signal }) => api.get<InboxMetrics>(`${wsPath(ws)}/inbox/metrics?${metricsQuery(period)}`, signal),
        placeholderData: keepPreviousData,
    });
}

/**
 * Lo que se puede hacer en este chat con esta persona (0.79.0): se pide al abrir el menú «Acciones», al escribir `/` o con
 * ⌘K, no con cada chat que se abre.
 */
export function useChatActions(ws: string, id: string, enabled: boolean) {
    return useQuery({
        queryKey: inboxKeys.chatActions(ws, id),
        queryFn: ({ signal }) => api.get<ChatActions>(`${wsPath(ws)}/inbox/conversations/${id}/actions`, signal),
        enabled,
        staleTime: 10_000,
    });
}

/**
 * Iniciar y detener una acción, y lo de su hora apartada (0.79.0). Al terminar, salga bien o mal, se vuelven a pedir el
 * chat, la lista y las acciones: si otra persona se adelantó, el chat ya lo dice.
 */
export function useChatTaskActions(ws: string, id: string) {
    const qc = useQueryClient();
    const base = `${wsPath(ws)}/inbox/conversations/${id}/tasks`;
    const hold = (holdId: string) => `${wsPath(ws)}/bookings/holds/${holdId}`;
    const refresh = () =>
        Promise.all([
            qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, id) }),
            qc.invalidateQueries({ queryKey: inboxKeys.lists(ws) }),
        ]);
    const onSettled = () => void refresh();
    return {
        start: useMutation({ mutationFn: (body: StartChatTask) => api.post<unknown>(base, body), onSettled }),
        // «Detener» sigue ocupado hasta que el chat llega sin la acción.
        stop: useMutation({ mutationFn: (task: string) => api.post<unknown>(`${base}/${task}/stop`), onSettled: refresh }),
        resend: useMutation({ mutationFn: (holdId: string) => api.post<{ sent_via: 'chat' | 'email' }>(`${hold(holdId)}/resend`), onSettled }),
        release: useMutation({ mutationFn: (holdId: string) => api.post<unknown>(`${hold(holdId)}/release`), onSettled }),
        /** Ponerle hora a un pago que se quedó sin ella: no se vuelve a cobrar. */
        place: useMutation({
            mutationFn: ({ holdId, ...body }: { holdId: string; start: string; staff_id: string | null; other_time?: boolean }) => api.post<unknown>(`${hold(holdId)}/place`, body),
            onSettled,
        }),
        accessLink: useMutation({
            mutationFn: (contact: string) => api.post<AccessLink>(`${wsPath(ws)}/bookings/access-links`, { contact, via: 'chat', conversation: id }),
            onSettled,
        }),
    };
}

/** Los juegos de preguntas del equipo (0.79.0), para Ajustes; en el chat llegan con `useChatActions`. */
export function useQuestionSets(ws: string) {
    return useQuery({
        queryKey: inboxKeys.questionSets(ws),
        queryFn: ({ signal }) => api.get<{ data: ChatQuestionSet[] }>(`${wsPath(ws)}/inbox/question-sets`, signal),
        select: (r) => r.data,
    });
}

export function useQuestionSetActions(ws: string) {
    const qc = useQueryClient();
    const base = `${wsPath(ws)}/inbox/question-sets`;
    const done = () => {
        void qc.invalidateQueries({ queryKey: inboxKeys.questionSets(ws) });
        // Los chats abiertos los traen con sus acciones.
        void qc.invalidateQueries({ queryKey: inboxKeys.details(ws) });
    };
    return {
        save: useMutation({
            mutationFn: ({ id, ...body }: Omit<ChatQuestionSet, 'id'> & { id: string | null }) =>
                id === null ? api.post<ChatQuestionSet>(base, body) : api.patch<ChatQuestionSet>(`${base}/${id}`, body),
            onSuccess: done,
        }),
        remove: useMutation({ mutationFn: (id: string) => api.delete<unknown>(`${base}/${id}`), onSuccess: done }),
    };
}
