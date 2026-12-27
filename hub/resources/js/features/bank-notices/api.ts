import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { salesKeys } from '@/features/payments/api';
import { api } from '@/lib/api';
import type { BankCandidate, BankPayment, BankPaymentState, BankSender, BankSettings, BankTargetKind, ConfirmAs, Marks, NoticeWords, TeachCheck } from './types';

/*
 * Avisos del banco (0.96.0, docs/diseno/correo-que-entra.md §5). Rutas en hub/routes/api/bank-notices.php.
 */

export const bankKeys = {
    all: (ws: string) => ['ws', ws, 'bank'] as const,
    settings: (ws: string) => ['ws', ws, 'bank', 'settings'] as const,
    payments: (ws: string, state: BankPaymentState) => ['ws', ws, 'bank', 'payments', state] as const,
    one: (ws: string, id: string) => ['ws', ws, 'bank', 'one', id] as const,
    chat: (ws: string, conversation: string) => ['ws', ws, 'bank', 'chat', conversation] as const,
};

const payments = (ws: string) => `${wsPath(ws)}/bank-payments`;
const notices = (ws: string) => `${wsPath(ws)}/bank-notices`;

export const useBankSettings = (ws: string, enabled = true, refetchInterval: number | false = false) =>
    useQuery({ queryKey: bankKeys.settings(ws), queryFn: ({ signal }) => api.get<BankSettings>(notices(ws), signal), enabled, staleTime: 15_000, refetchInterval });

export const useBankPayments = (ws: string, state: BankPaymentState, enabled: boolean) =>
    useInfiniteQuery({
        queryKey: bankKeys.payments(ws, state),
        queryFn: ({ pageParam, signal }) => api.get<{ data: BankPayment[]; next: string | null }>(`${payments(ws)}?state=${state}${pageParam !== '' ? `&before=${pageParam}` : ''}`, signal),
        initialPageParam: '',
        getNextPageParam: (last) => last.next ?? undefined,
        enabled,
        staleTime: 15_000,
        // Con la pantalla abierta, el que llega aparece solo.
        refetchInterval: state === 'open' ? 30_000 : false,
    });

/** Uno solo: el que se abrió desde un aviso de la app o desde «Para hoy». */
export const useBankPayment = (ws: string, id: string | null) =>
    useQuery({ queryKey: bankKeys.one(ws, id ?? ''), queryFn: ({ signal }) => api.get<{ data: BankPayment }>(`${payments(ws)}/${id}`, signal), enabled: id !== null, retry: false });

/** Los que parecen ser de quien escribe en un chat. */
export const useChatBankPayments = (ws: string, conversation: string, enabled: boolean) =>
    useQuery({ queryKey: bankKeys.chat(ws, conversation), queryFn: ({ signal }) => api.get<{ data: BankPayment[] }>(`${wsPath(ws)}/inbox/conversations/${conversation}/bank-payments`, signal), enabled, staleTime: 15_000, refetchInterval: 60_000 });

export const useBankSearch = (ws: string, id: string, q: string) =>
    useQuery({
        queryKey: [...bankKeys.one(ws, id), 'search', q],
        queryFn: ({ signal }) => api.get<{ data: BankCandidate[] }>(`${payments(ws)}/${id}/search?q=${encodeURIComponent(q)}`, signal),
        enabled: q.length >= 2,
        staleTime: 15_000,
    });

export interface ConfirmBody {
    kind: BankTargetKind;
    id: string;
    as?: ConfirmAs;
    notify?: boolean;
    message?: string;
}
export interface ConfirmResult {
    data: BankPayment | null;
    notice: { status: string; message: string | null } | null;
}

/** Lo que se hace con un pago. También si falla se pide todo otra vez: otra persona pudo resolverlo mientras tanto. */
function usePaymentStep<TBody extends { payment: string }, TResult>(ws: string, run: (body: TBody) => Promise<TResult>) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: run,
        onSettled: () => Promise.all([bankKeys.all(ws), ['ws', ws, 'brief'], ...salesKeys(ws)].map((queryKey) => qc.invalidateQueries({ queryKey }))),
    });
}

export const useConfirmBankPayment = (ws: string) => usePaymentStep(ws, ({ payment, ...body }: ConfirmBody & { payment: string }) => api.post<ConfirmResult>(`${payments(ws)}/${payment}/confirm`, body));

export const useUndoBankPayment = (ws: string) =>
    usePaymentStep(ws, ({ payment }: { payment: string }) => api.post<{ data: BankPayment; stays: BankPayment['stays']; was_auto: boolean }>(`${payments(ws)}/${payment}/undo`, {}));

export const useDismissBankPayment = (ws: string) =>
    usePaymentStep(ws, ({ payment, reason }: { payment: string; reason: 'not_sale' | 'repeated' }) => api.post<{ data: BankPayment }>(`${payments(ws)}/${payment}/dismiss`, { reason }));

export const useReopenBankPayment = (ws: string) => usePaymentStep(ws, ({ payment }: { payment: string }) => api.post<{ data: BankPayment }>(`${payments(ws)}/${payment}/reopen`, {}));

/** El correo, palabra por palabra, para señalar qué es cada cosa. No se guarda en el navegador más de lo que dura la ventana. */
export const useNoticeWords = (ws: string, id: string) =>
    useQuery({ queryKey: [...bankKeys.all(ws), 'words', id], queryFn: ({ signal }) => api.get<{ data: NoticeWords }>(`${notices(ws)}/payments/${id}/words`, signal), staleTime: Infinity, gcTime: 0, retry: false });

/** Qué se entiende de lo señalado, sin guardar nada. */
export const useTeachCheck = (ws: string, id: string, fields: Marks, value: string | null) =>
    useQuery({
        queryKey: [...bankKeys.all(ws), 'check', id, fields, value],
        queryFn: () => api.post<{ data: TeachCheck }>(`${notices(ws)}/payments/${id}/check`, { fields, ...(value !== null ? { value } : {}) }),
        enabled: fields.amount !== undefined,
        placeholderData: (previous) => previous,
        gcTime: 0,
        retry: false,
    });

function useNoticeStep<TBody, TResult>(ws: string, run: (body: TBody) => Promise<TResult>) {
    const qc = useQueryClient();
    return useMutation({ mutationFn: run, onSuccess: () => Promise.all([bankKeys.all(ws), ['ws', ws, 'brief']].map((queryKey) => qc.invalidateQueries({ queryKey }))) });
}

export const useTeach = (ws: string, id: string) =>
    useNoticeStep(ws, (body: { fields: Marks; value?: string; name?: string }) => api.post<{ read: number }>(`${notices(ws)}/payments/${id}/teach`, body));

/** «No es plata que entra»: los que se parezcan se ignoran y no se guarda nada de ellos. */
export const useIgnoreNotice = (ws: string) => useNoticeStep(ws, (id: string) => api.post<{ read: number }>(`${notices(ws)}/payments/${id}/ignore`, {}));

export const useForgetNotice = (ws: string) => useNoticeStep(ws, (id: string) => api.delete<{ ok: true }>(`${notices(ws)}/payments/${id}`));

export const useUpdateSender = (ws: string) =>
    useNoticeStep(ws, ({ id, ...body }: { id: string; name?: string; auto_confirm?: boolean; auto_cap?: string }) => api.patch<{ data: BankSender }>(`${notices(ws)}/senders/${id}`, body));

export const useRemoveSender = (ws: string) => useNoticeStep(ws, (id: string) => api.delete<{ ok: true }>(`${notices(ws)}/senders/${id}`));
