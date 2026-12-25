import { keepPreviousData, type QueryClient, useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';
import { inboxKeys } from '../api';

/*
 * «Otros correos» (0.96.0, docs/diseno/correo-que-entra.md §3): los que llegaron y no son un chat. Rutas en hub/routes/api/inbox.php.
 */

/** Por qué no fue un chat (`InboundEmail::REASONS` del hub). */
export type MailReason = 'automatic' | 'bulk' | 'bounce' | 'spam' | 'virus' | 'own' | 'forwarded' | 'duplicate' | 'no_sender' | 'unreadable' | 'too_large' | 'too_many' | 'not_chat';

export interface MailPerson {
    email: string;
    name: string | null;
}

export interface OtherMailRow {
    id: string;
    from: MailPerson | null;
    subject: string;
    /** El nombre de la dirección a la que llegó («Ventas»). */
    mailbox: string | null;
    at: string;
    reason: MailReason;
}

export interface OtherMailDetail extends OtherMailRow {
    /** Quién lo escribió de verdad, si no es quien lo mandó (el formulario de una web): el chat queda con esa persona. */
    reply_to: MailPerson | null;
    /** Lo firmó el dominio de quien dice que lo mandó. */
    signed: boolean;
    /** Sin los enlaces: en su lugar va el nombre del sitio. */
    text: string | null;
    links: { host: string; url: string }[];
    files: number;
    /** Por qué no se muestra lo que dice. */
    hidden: 'spam' | 'virus' | 'too_large' | 'access' | null;
    /** De quién era, si alguien del negocio lo reenvió a mano. */
    forwarded: MailPerson | null;
    /** El chat donde ya está. */
    chat: string | null;
    can: { chat: boolean; /** La dirección que se puede recordar. */ remember: string | null; /** Pide confirmarlo antes. */ confirm: boolean };
    deletes_at: string;
}

interface OtherMailPage {
    data: OtherMailRow[];
    next: string | null;
    /** Los motivos que hay, solo en la primera página. */
    reasons?: MailReason[];
}

/** Lo que el equipo dijo de los correos de una dirección. */
export interface MailSender {
    id: string;
    address: string;
    goes_to: 'chat' | 'other';
    by: string | null;
    at: string;
}

export interface OtherMailFilters {
    reason: MailReason | null;
    q: string;
}

const mailKeys = {
    all: (ws: string) => ['ws', ws, 'other-mail'] as const,
    list: (ws: string, filters: OtherMailFilters) => ['ws', ws, 'other-mail', 'list', filters] as const,
    one: (ws: string, id: string) => ['ws', ws, 'other-mail', 'one', id] as const,
    senders: (ws: string) => ['ws', ws, 'mail-senders'] as const,
};

const path = (ws: string) => `${wsPath(ws)}/inbox/other-mail`;

export function useOtherMail(ws: string, filters: OtherMailFilters, enabled: boolean) {
    return useInfiniteQuery({
        queryKey: mailKeys.list(ws, filters),
        enabled,
        initialPageParam: null as string | null,
        queryFn: ({ pageParam, signal }) => {
            const p = new URLSearchParams();
            if (filters.reason !== null) p.set('reason', filters.reason);
            if (filters.q !== '') p.set('q', filters.q);
            if (pageParam !== null) p.set('cursor', pageParam);
            const query = p.toString();
            return api.get<OtherMailPage>(`${path(ws)}${query === '' ? '' : `?${query}`}`, signal);
        },
        getNextPageParam: (last) => last.next,
        placeholderData: keepPreviousData,
        // Quien espera un correo mira esta lista: lo nuevo sale sin recargar.
        refetchInterval: 60_000,
    });
}

export const useOtherMailOne = (ws: string, id: string) =>
    useQuery({ queryKey: mailKeys.one(ws, id), queryFn: ({ signal }) => api.get<{ data: OtherMailDetail }>(`${path(ws)}/${id}`, signal).then((r) => r.data), retry: false, staleTime: 60_000 });

function refresh(qc: QueryClient, ws: string): void {
    for (const queryKey of [mailKeys.all(ws), mailKeys.senders(ws), inboxKeys.lists(ws)]) void qc.invalidateQueries({ queryKey });
}

export interface NowChat {
    /** El chat, si quien lo dijo lo puede ver. */
    conversation_id: string | null;
    /** Con quién quedó, si es de alguien más. */
    with: string | null;
    remembered: string | null;
}

/** «Este sí es un chat». */
export function useMakeChat(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, ...body }: { id: string; remember: boolean; confirm: boolean }) => api.post<NowChat>(`${path(ws)}/${id}/chat`, body),
        onSuccess: () => refresh(qc, ws),
    });
}

/** «No es un chat: que no vuelva a entrar». */
export function useNotAChat(ws: string, chat: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: () => api.post<{ address: string }>(`${wsPath(ws)}/inbox/conversations/${chat}/not-chat`),
        onSuccess: () => {
            refresh(qc, ws);
            void qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, chat) });
        },
    });
}

export const useMailSenders = (ws: string, enabled = true) =>
    useQuery({ queryKey: mailKeys.senders(ws), queryFn: ({ signal }) => api.get<{ data: MailSender[] }>(`${wsPath(ws)}/inbox/mail-senders`, signal).then((r) => r.data), enabled });

export function useForgetSender(ws: string) {
    const qc = useQueryClient();
    return useMutation({ mutationFn: (id: string) => api.delete(`${wsPath(ws)}/inbox/mail-senders/${id}`), onSuccess: () => qc.invalidateQueries({ queryKey: mailKeys.senders(ws) }) });
}
