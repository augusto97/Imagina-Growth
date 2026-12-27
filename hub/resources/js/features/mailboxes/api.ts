import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect } from 'react';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/*
 * Conexiones → Correo → «Recibir» (0.96.0, docs/diseno/correo-que-entra.md §2): las direcciones del negocio que se reenvían a la bandeja.
 */

/** Dónde está un correo (`MailHost` del hub): cada uno se reenvía distinto. */
export type MailProvider = 'gmail' | 'workspace' | 'outlook' | 'm365' | 'other';

/** Con lo que Gmail confirma la dirección a la que se reenvía. Solo llega a quien puede conectar. */
export interface GmailConfirm {
    url: string | null;
    code: string | null;
    /** La cuenta que pidió reenviar. */
    from: string | null;
    /** Esa cuenta no es la del negocio. */
    other: boolean;
    at: string;
    expires_at: string;
}

/** A quién le llega: una persona o un equipo de la bandeja (una regla del reparto). */
export type MailTarget = { user: string } | { team: string };

export interface Mailbox {
    id: string;
    /** El canal (`cha_…`): por él se quita, como cualquier otro. */
    account_id: string;
    name: string;
    /** La que da la app: a esta se reenvía. */
    address: string;
    /** La del negocio, la que conocen sus clientes. */
    public_address: string | null;
    provider: MailProvider | null;
    status: string;
    bank_notices: boolean;
    /** A quién le llega; null: lo deciden las reglas de la bandeja. */
    to: (MailTarget & { name: string }) | null;
    verified_at: string | null;
    last_received_at: string | null;
    week: { received: number; chats: number };
    confirmation: GmailConfirm | null;
    problem: { code: string; since: string | null; message: string } | null;
}

export interface Mailboxes {
    /** La plataforma puede recibir; sin eso no se ofrece. */
    ready: boolean;
    /** Quién los recibe para la plataforma: Amazon u otro servicio. */
    via: 'amazon' | 'door';
    max: number;
    auto_assign: boolean;
    data: Mailbox[];
}

/** El último correo que llegó mientras se prueba. */
export interface MailSeen {
    id: string;
    at: string;
    state: 'received' | 'chat' | 'other' | 'taken';
    reason: string | null;
    from: { name: string | null; email: string } | null;
    subject: string | null;
    /** Lo mandaron a la dirección para reenviar: así no se prueba el reenvío. */
    direct: boolean;
    conversation_id: string | null;
}

export interface MailboxLive {
    now: string;
    /** Desde cuándo se mira, con la hora del servidor. */
    since: string;
    confirmation: GmailConfirm | null;
    last: MailSeen | null;
}

export interface MailboxForm {
    public_address: string;
    name: string;
    provider: MailProvider | null;
    /** Sin esto no se toca; null se lo deja a las reglas de la bandeja. */
    to?: MailTarget | null;
    /** Aquí llegan avisos del banco: los que sean de un pago van a Cobros y no a los chats. */
    bank_notices?: boolean;
}

export const mailboxesKey = (ws: string) => ['ws', ws, 'mailboxes'] as const;

/** «Dejaron de llegar los correos de…», arriba de Conexiones y en el Inicio. */
const alertsKey = (ws: string) => ['ws', ws, 'connections', 'alerts'] as const;

export function useMailboxes(ws: string) {
    return useQuery({ queryKey: mailboxesKey(ws), queryFn: ({ signal }) => api.get<Mailboxes>(`${wsPath(ws)}/mailboxes`, signal), staleTime: 15_000 });
}

/** Las personas y los equipos de la bandeja. Se piden aquí para no traer toda la bandeja a Conexiones. */
export function useMailPeople(ws: string) {
    const people = useQuery({ queryKey: ['ws', ws, 'mail-people'], queryFn: ({ signal }) => api.get<{ data: { id: string; name: string }[] }>(`${wsPath(ws)}/inbox/agents`, signal), staleTime: 60_000 });
    const teams = useQuery({ queryKey: ['ws', ws, 'mail-teams'], queryFn: ({ signal }) => api.get<{ data: { id: string; name: string }[] }>(`${wsPath(ws)}/inbox/teams`, signal), staleTime: 60_000 });
    return { people: people.data?.data ?? [], teams: teams.data?.data ?? [] };
}

/** Lo que se hace con una dirección. Al terminar se pide otra vez la lista, y el reparto si cambió a quién le llega. */
function useMailboxMutation<TBody, TResult>(ws: string, fn: (body: TBody) => Promise<TResult>) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: fn,
        onSuccess: () => Promise.all([mailboxesKey(ws), alertsKey(ws), ['ws', ws, 'channels'], ['ws', ws, 'inbox', 'settings'], ['ws', ws, 'bank']].map((queryKey) => qc.invalidateQueries({ queryKey }))),
    });
}

/** Dónde está un correo, apenas se termina de escribir. */
export const useMailHost = (ws: string, email: string, enabled: boolean) =>
    useQuery({
        queryKey: ['ws', ws, 'mail-host', email],
        queryFn: () => api.post<{ email: string; provider: MailProvider | null; receives: boolean | null }>(`${wsPath(ws)}/mailboxes/check`, { email }),
        enabled,
        retry: false,
        staleTime: 60_000,
    });

export const useConnectMailbox = (ws: string) => useMailboxMutation(ws, (body: MailboxForm) => api.post<{ data: Mailbox; reconnected: boolean }>(`${wsPath(ws)}/mailboxes`, body));

export const useUpdateMailbox = (ws: string) =>
    useMailboxMutation(ws, ({ id, ...body }: { id: string } & Partial<MailboxForm>) => api.patch<{ data: Mailbox }>(`${wsPath(ws)}/mailboxes/${id}`, body));

export const useRemoveMailbox = (ws: string) => useMailboxMutation(ws, (box: Pick<Mailbox, 'account_id'>) => api.delete<{ ok: true }>(`${wsPath(ws)}/channels/${box.account_id}`));

/** «Ya lo confirmé»: el código de Gmail se borra. */
export const useMailboxConfirmed = (ws: string) => useMailboxMutation(ws, (id: string) => api.post<{ ok: true }>(`${wsPath(ws)}/mailboxes/${id}/confirmed`));

/** Ya se sabe: no hace falta seguir preguntando. */
export const settled = (last: MailSeen | null): boolean => last !== null && (last.state === 'chat' || last.state === 'taken') && !last.direct;

const POLL_MS = 3000;

/**
 * Lo que se espera con el asistente abierto: el código de Gmail y el correo de prueba. Cuenta desde que se abrió, con la hora del servidor (el
 * reloj del computador puede estar corrido), y deja de preguntar cuando ya funcionó. Al volver de la pestaña del correo mira de una vez.
 */
export function useMailboxLive(ws: string, id: string | null) {
    const qc = useQueryClient();
    const queryKey = ['ws', ws, 'mailbox-live', id];
    const live = useQuery({
        queryKey,
        queryFn: async ({ signal }): Promise<MailboxLive> => {
            const since = qc.getQueryData<MailboxLive>(queryKey)?.since;
            const now = await api.get<Omit<MailboxLive, 'since'>>(`${wsPath(ws)}/mailboxes/${id}/live${since ? `?since=${encodeURIComponent(since)}` : ''}`, signal);
            return { ...now, since: since ?? now.now };
        },
        enabled: id !== null,
        gcTime: 0,
        staleTime: 0,
        refetchOnWindowFocus: 'always',
        refetchInterval: ({ state }) => (settled(state.data?.last ?? null) ? false : POLL_MS),
    });
    // Al llegar algo, la lista de la tarjeta también cambia. Y otra vez al cerrar: el aviso de que no llegaban se quita un momento después.
    const seen = `${live.data?.last?.id ?? ''}${live.data?.last?.state ?? ''}${live.data?.confirmation?.at ?? ''}`;
    useEffect(() => {
        if (seen === '') return;
        const refresh = () => [mailboxesKey(ws), alertsKey(ws)].forEach((queryKey) => void qc.invalidateQueries({ queryKey }));
        refresh();
        return refresh;
    }, [seen, qc, ws]);
    return live;
}
