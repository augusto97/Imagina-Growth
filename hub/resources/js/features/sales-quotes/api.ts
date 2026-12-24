import { keepPreviousData, type QueryClient, queryOptions, useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import type { PaymentLink, RecordedPayment } from '@/features/payments/api';
import { api } from '@/lib/api';
import { once } from '@/lib/attempts';
import type { FoundItem, ListPeriod, ListState, QuoteDetail, QuoteFor, QuoteFormData, QuoteListPage, QuoteProposal, QuoteRow, QuoteSettings, QuoteSettingsState, QuoteStart, SendRoute, SendVia } from './types';

/* Las cotizaciones en el panel (0.92.0): rutas `sales-quotes` del hub (routes/api/sales-quotes.php). */

export interface QuoteListFilters {
    state: ListState;
    period: ListPeriod;
    q: string;
    owner: string | null;
}

export const quoteKeys = {
    all: (ws: string) => ['ws', ws, 'sales-quotes'] as const,
    lists: (ws: string) => [...quoteKeys.all(ws), 'list'] as const,
    detail: (ws: string, id: string) => [...quoteKeys.all(ws), 'detail', id] as const,
    contact: (ws: string, contact: string) => [...quoteKeys.all(ws), 'contact', contact] as const,
    route: (ws: string, id: string, intent: 'send' | 'remind') => [...quoteKeys.all(ws), 'route', id, intent] as const,
    templates: (ws: string) => [...quoteKeys.all(ws), 'templates'] as const,
    settings: (ws: string) => [...quoteKeys.all(ws), 'settings'] as const,
};

export const quotesPath = (ws: string) => `${wsPath(ws)}/sales-quotes`;
const quotePath = (ws: string, id: string) => `${quotesPath(ws)}/${id}`;
const inOne = (r: { quote: QuoteDetail }) => r.quote;

/**
 * Lo que cambia al mandarla, cobrarla o borrarla: las listas, la franja de los chats, el lead, «Cobros» y los destacados. Las claves son las de
 * cada módulo, escritas aquí para no cargarlos (`api.test.ts` revisa que coincidan). Solo se piden de nuevo las que están a la vista.
 */
export function touchedKeys(ws: string): (readonly string[])[] {
    return [['sales-quotes', 'list'], ['sales-quotes', 'contact'], ['sales-quotes', 'route'], ['sales-quotes', 'templates'], ['inbox', 'conversation'], ['inbox', 'panel'], ['leads'], ['charges'], ['highlights'], ['payments', 'contact']].map((key) => ['ws', ws, ...key]);
}

export function refreshAround(qc: QueryClient, ws: string): void {
    for (const queryKey of touchedKeys(ws)) void qc.invalidateQueries({ queryKey });
}

/** Lo que devolvió el hub queda como está sin pedirlo otra vez; lo de alrededor sí. */
function settle(qc: QueryClient, ws: string, quote: QuoteDetail): QuoteDetail {
    qc.setQueryData(quoteKeys.detail(ws, quote.id), quote);
    refreshAround(qc, ws);
    return quote;
}

export const quoteQuery = (ws: string, id: string) =>
    queryOptions({ queryKey: quoteKeys.detail(ws, id), queryFn: ({ signal }) => api.get<{ quote: QuoteDetail }>(quotePath(ws, id), signal).then(inOne) });

export const targetQuery = (target: QuoteFor) => Object.entries(target).map(([k, v]) => `${k}=${encodeURIComponent(String(v))}`).join('&');

/** Con qué empieza. Siempre de nuevo: las plantillas y el borrador cambian. */
export function useQuoteStart(ws: string, target: QuoteFor) {
    return useQuery({ queryKey: [...quoteKeys.all(ws), 'start', target], queryFn: ({ signal }) => api.get<QuoteStart>(`${quotesPath(ws)}/start?${targetQuery(target)}`, signal), staleTime: Infinity, gcTime: 0, refetchOnWindowFocus: false });
}

/** Las plantillas del negocio, la última que se cambió primero. `known`: las que ya llegaron al empezar una nueva. */
export function useQuoteTemplates(ws: string, known?: QuoteRow[]) {
    return useQuery({ queryKey: quoteKeys.templates(ws), queryFn: ({ signal }) => api.get<{ data: QuoteRow[] }>(`${quotesPath(ws)}/templates`, signal).then((r) => r.data), staleTime: 30_000, initialData: known });
}

export const proposeQuote = (ws: string, target: QuoteFor, currency: string, signal?: AbortSignal) => api.post<QuoteProposal>(`${quotesPath(ws)}/propose`, { ...target, currency }, { signal });

/** Sin escribir nada, los servicios de la agenda y lo que más se vende. */
export function useFoundItems(ws: string, q: string, currency: string, enabled: boolean) {
    return useQuery<FoundItem[]>({
        queryKey: [...quoteKeys.all(ws), 'items', currency, q.toLowerCase()],
        queryFn: ({ signal }) => api.get<{ data: FoundItem[] }>(`${quotesPath(ws)}/items?q=${encodeURIComponent(q)}&currency=${currency}`, signal).then((r) => r.data),
        enabled,
        staleTime: 60_000,
        placeholderData: keepPreviousData,
    });
}

export function useItemOptions(ws: string, product: string | null, currency: string) {
    return useQuery({
        queryKey: [...quoteKeys.all(ws), 'options', currency, product],
        queryFn: ({ signal }) => api.get<{ data: FoundItem[] }>(`${quotesPath(ws)}/items/${product ?? ''}/options?currency=${currency}`, signal).then((r) => r.data),
        enabled: product !== null,
        staleTime: 60_000,
    });
}

export const createQuote = (ws: string, body: QuoteFor & QuoteFormData & { client_id: string }, keepalive = false) => api.post<{ quote: QuoteDetail }>(quotesPath(ws), body, { keepalive }).then(inOne);

/** Qué va a ver distinto el cliente, sin guardar nada. */
export const compareQuote = (ws: string, id: string, data: QuoteFormData) => api.post<{ changes: string[] }>(`${quotePath(ws, id)}/compare`, data).then((r) => r.changes);

/** Otra igual: para seguir desde una plantilla, para otra persona o para guardarla como plantilla. */
export function useCopyQuote(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: ({ from: string } & QuoteFor) | { from: string; template: true; title: string }) => once(quotesPath(ws), body, (data) => api.post<{ quote: QuoteDetail }>(quotesPath(ws), data).then(inOne)),
        onSuccess: (quote) => settle(qc, ws, quote),
    });
}

export type QuoteMove = { act: 'renew'; until: string } | { act: 'accept'; chosen?: string[] } | { act: 'decline'; reason: string | null; note: string | null } | { act: 'cancel' };

/** Renovarla, anotar lo que dijo por fuera de la página o retirarla. */
export function useMoveQuote(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ act, ...body }: QuoteMove) => api.post<{ quote: QuoteDetail }>(`${quotePath(ws, id)}/${act}`, body).then(inOne),
        onSuccess: (quote) => settle(qc, ws, quote),
    });
}

export function useDeleteQuote(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.delete<{ ok: true }>(quotePath(ws, id)),
        onSuccess: (_, id) => {
            qc.removeQueries({ queryKey: quoteKeys.detail(ws, id) });
            refreshAround(qc, ws);
        },
    });
}

/** Por dónde sale hoy. Se pide cada vez que se va a mandar: en un minuto se puede cerrar el chat. */
export function useSendRoute(ws: string, id: string, intent: 'send' | 'remind', enabled = true) {
    return useQuery({ queryKey: quoteKeys.route(ws, id, intent), queryFn: ({ signal }) => api.get<SendRoute>(`${quotePath(ws, id)}/route?for=${intent}`, signal), enabled, staleTime: 0, gcTime: 0 });
}

export function useSendQuote(ws: string, id: string, intent: 'send' | 'remind') {
    const qc = useQueryClient();
    const url = `${quotePath(ws, id)}/${intent}`;
    return useMutation({
        mutationFn: (body: { way: string; text: string | null }) => once(url, body, (data) => api.post<{ via: SendVia; quote: QuoteDetail }>(url, data)),
        onSuccess: (r) => settle(qc, ws, r.quote),
    });
}

/** Copiar el enlace para mandarlo por otro lado: la primera vez, la cotización queda mandada. */
export function useQuoteLink(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({ mutationFn: () => api.post<{ url: string; quote: QuoteDetail }>(`${quotePath(ws, id)}/link`, {}), onSuccess: (r) => settle(qc, ws, r.quote) });
}

export interface ChargedQuote {
    link: PaymentLink;
    /** El enlace quedó, pero no salió por el chat: por qué. */
    message?: string;
    quote: QuoteDetail;
}

export function useChargeQuote(ws: string, id: string) {
    const qc = useQueryClient();
    const url = `${quotePath(ws, id)}/charge`;
    return useMutation({
        mutationFn: (body: { send: boolean; chat?: string }) => once(url, body, (data) => api.post<ChargedQuote>(url, data)),
        onSuccess: (r) => settle(qc, ws, r.quote),
    });
}

export function usePayQuote(ws: string, id: string) {
    const qc = useQueryClient();
    const url = `${quotePath(ws, id)}/payments`;
    return useMutation({ mutationFn: (body: RecordedPayment) => once(url, body, (data) => api.post<ChargedQuote>(url, data)), onSuccess: (r) => settle(qc, ws, r.quote) });
}

/** La página del cliente con lo que está guardado. No cuenta como abrirla. */
export function useQuotePreview(ws: string, quote: Pick<QuoteDetail, 'id' | 'revision' | 'state'>) {
    return useQuery({
        queryKey: [...quoteKeys.all(ws), 'preview', quote.id, quote.revision, quote.state],
        queryFn: ({ signal }) => api.post<{ html: string }>(`${quotePath(ws, quote.id)}/preview`, {}, { signal }).then((r) => r.html),
        staleTime: 60_000,
    });
}

export const quotePdfUrl = (ws: string, id: string) => `${quotePath(ws, id)}/pdf`;

/** Embudo → Cotizaciones, por páginas. Las cifras vienen en cada una, con los mismos filtros. */
export function useQuoteList(ws: string, f: QuoteListFilters) {
    return useInfiniteQuery({
        queryKey: [...quoteKeys.lists(ws), f],
        initialPageParam: 1,
        queryFn: ({ pageParam, signal }) => {
            const query = new URLSearchParams({ state: f.state, period: f.period, page: String(pageParam), ...(f.q !== '' ? { q: f.q } : {}), ...(f.owner !== null ? { owner: f.owner } : {}) });
            return api.get<QuoteListPage>(`${quotesPath(ws)}?${query.toString()}`, signal);
        },
        getNextPageParam: (last) => last.next_page,
        placeholderData: keepPreviousData,
    });
}

/** Las de una persona: `live`, las que todavía piden algo; `data`, las últimas. */
export function useContactQuotes(ws: string, contact: string | null) {
    return useQuery({
        queryKey: quoteKeys.contact(ws, contact ?? ''),
        queryFn: ({ signal }) => api.get<{ live: QuoteRow[]; data: QuoteRow[] }>(`${wsPath(ws)}/contacts/${contact ?? ''}/sales-quotes`, signal),
        enabled: contact !== null,
        staleTime: 30_000,
    });
}

export function useQuoteSettings(ws: string) {
    return useQuery({ queryKey: quoteKeys.settings(ws), queryFn: ({ signal }) => api.get<QuoteSettingsState>(`${quotesPath(ws)}/settings`, signal) });
}

export function useSaveQuoteSettings(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: Partial<QuoteSettings>) => api.put<QuoteSettingsState>(`${quotesPath(ws)}/settings`, body),
        onSuccess: (state) => qc.setQueryData(quoteKeys.settings(ws), state),
    });
}

/** Crea «Tu cotización está lista» y la manda a que Meta la apruebe. No le manda nada a ningún cliente. */
export function useRequestQuoteTemplate(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<QuoteSettingsState>(`${quotesPath(ws)}/settings/template`, {}),
        onSuccess: (state) => {
            qc.setQueryData(quoteKeys.settings(ws), state);
            void qc.invalidateQueries({ queryKey: [...quoteKeys.all(ws), 'route'] });
        },
    });
}
