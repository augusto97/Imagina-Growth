import { useMutation, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { chargesKey } from '@/features/charges/charges';
import { api, isApiError } from '@/lib/api';
import { clientIdFor, settleAttempt } from '@/lib/attempts';
import { agendaKeys } from './api';
import type { BalanceLinkResult, BalanceMethod, BalanceResult } from './types';

/*
 * Lo que falta por cobrar de una cita que se reservó con un anticipo (0.82.0, docs/diseno/anticipos-citas.md §4 y §7). El servidor
 * hace todas las cuentas; aquí solo se pide y se vuelve a leer, también cuando falla: casi siempre es que algo cambió.
 */

export interface PaidHere {
    amount: string;
    method: BalanceMethod;
    note: string | null;
}

export function useBalanceActions(ws: string, id: string) {
    const qc = useQueryClient();
    const url = `${wsPath(ws)}/bookings/appointments/${encodeURIComponent(id)}`;
    const done = () => {
        void qc.invalidateQueries({ queryKey: agendaKeys.all(ws) });
        void qc.invalidateQueries({ queryKey: chargesKey(ws) });
    };
    /**
     * El identificador de cada intento: si la respuesta no llegó, repetir lo mismo usa el mismo y el servidor no lo cuenta dos
     * veces; si lo rechazó, el siguiente es otro.
     */
    const attempt = async <T,>(body: Record<string, unknown>, path: string): Promise<T> => {
        const client_id = clientIdFor(id, body);
        try {
            const result = await api.post<T>(`${url}/${path}`, { ...body, client_id });
            settleAttempt(id, body, client_id, null);
            return result;
        } catch (error) {
            settleAttempt(id, body, client_id, error);
            throw error;
        }
    };
    return {
        /** El enlace vigente o uno nuevo, para copiarlo. */
        link: useMutation({ mutationFn: () => api.post<BalanceLinkResult>(`${url}/balance-link`, {}), onSettled: done }),
        /** El mismo enlace, por el chat de la persona. */
        send: useMutation({ mutationFn: () => attempt<BalanceLinkResult>({ send: true }, 'balance-link'), onSettled: done }),
        paid: useMutation({ mutationFn: (data: PaidHere) => attempt<BalanceResult>({ ...data }, 'balance-paid'), onSettled: done }),
        undo: useMutation({ mutationFn: (payment: string) => api.delete<BalanceResult>(`${url}/balance-paid/${encodeURIComponent(payment)}`), onSettled: done }),
        waive: useMutation({ mutationFn: (reason: string) => api.post<BalanceResult>(`${url}/waive-balance`, { reason }), onSettled: done }),
    };
}

/** No hay un chat que quien cobra pueda abrir: no se vuelve a ofrecer mandarlo por ahí. */
export function hasNoChat(error: unknown): boolean {
    return isApiError(error) && (error.body as { reason?: string } | null)?.reason === 'no_chat';
}
