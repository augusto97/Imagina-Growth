import { useMutation, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { chargesKey } from '@/features/charges/charges';
import { api, isApiError } from '@/lib/api';
import { once } from '@/lib/attempts';
import { agendaKeys } from './api';
import type { Appointment, AppointmentCancelled, AppointmentRefunded, BalanceLinkResult, BalanceMethod, BalanceResult } from './types';

/*
 * Lo que falta por cobrar de una cita que se reservó con un anticipo (0.82.0, docs/diseno/anticipos-citas.md §4 y §7). El servidor
 * hace todas las cuentas; aquí solo se pide y se vuelve a leer, también cuando falla: casi siempre es que algo cambió.
 */

export interface PaidHere {
    amount: string;
    method: BalanceMethod;
    note: string | null;
}

const appointmentUrl = (ws: string, id: string) => `${wsPath(ws)}/bookings/appointments/${encodeURIComponent(id)}`;

/** La agenda y «Cobros» dicen lo mismo: se vuelven a leer juntas. */
function useRefreshMoney(ws: string): () => void {
    const qc = useQueryClient();
    return () => {
        void qc.invalidateQueries({ queryKey: agendaKeys.all(ws) });
        void qc.invalidateQueries({ queryKey: chargesKey(ws) });
    };
}

export function useBalanceActions(ws: string, id: string) {
    const url = appointmentUrl(ws, id);
    const done = useRefreshMoney(ws);
    /** Repetir lo mismo, o tocar dos veces, no lo registra ni lo manda dos veces (`once`). */
    const attempt = <T,>(body: Record<string, unknown>, path: string): Promise<T> => once(id, body, (data) => api.post<T>(`${url}/${path}`, data));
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

/** Cancelarla, con lo que se respondió a «¿Le devuelves el pago?» (0.79.0; una parte, 0.85.0). Si falla se vuelve a leer: casi siempre cambió. */
export function useAppointmentCancel(ws: string, id: string) {
    const done = useRefreshMoney(ws);
    return useMutation({ mutationFn: (data: AppointmentCancelled) => api.post<Appointment>(`${appointmentUrl(ws, id)}/cancel`, data), onSettled: done });
}

/**
 * «Ya la devolví» de una cita que no se va a atender (0.85.0): solo se anota, nadie le pide el dinero a la pasarela. Repetirlo no descuenta
 * dos veces: va con lo que quedaba al abrirla (`expected`).
 */
export function useAppointmentRefund(ws: string, id: string) {
    const done = useRefreshMoney(ws);
    return useMutation({ mutationFn: (data: AppointmentRefunded) => api.post<Appointment>(`${appointmentUrl(ws, id)}/refunded`, data), onSettled: done });
}

/** No hay un chat que quien cobra pueda abrir: no se vuelve a ofrecer mandarlo por ahí. */
export function hasNoChat(error: unknown): boolean {
    return isApiError(error) && (error.body as { reason?: string } | null)?.reason === 'no_chat';
}
