import { type QueryClient, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useEffect, useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { errorMessage } from '@/features/contacts/errors';
import { api, isApiError } from '@/lib/api';
import { usePrivateChannel, useRealtimeBack } from '@/lib/realtime';
import { toast, useToasts } from '@/stores/toast';
import { inboxKeys, refreshLive } from '../api';
import { eventTouchesList } from '../lib';
import type { StatusChoice } from '../teamStatus';
import { createNowRefresher, type InboxNow, type NowPerson, type QueueWatch, type Scope, type Transfer, transferText, working } from './now';

/** Cada cuánto se piden los números con la pestaña a la vista; mientras se mueven chats, más seguido, para ver por dónde va. */
const EVERY_MS = 30_000;
const MOVING_MS = 3_000;

/**
 * Los números de «Ahora»: se piden solos con la pestaña del navegador a la vista y con cada aviso en vivo de la Bandeja. Oculta no pide
 * nada: lo que pase entre tanto queda pendiente y se pide una vez al volver.
 */
export function useInboxNow(ws: string) {
    const qc = useQueryClient();
    const query = useQuery({
        queryKey: inboxKeys.now(ws),
        queryFn: ({ signal }) => api.get<{ data: InboxNow }>(`${wsPath(ws)}/inbox/now`, signal).then((r) => r.data),
        // Lo que el hub recuerda: volver a la pestaña un momento después no vuelve a pedir lo mismo.
        staleTime: 5_000,
        refetchInterval: (q) => (q.state.data?.transfers.some(working) ? MOVING_MS : EVERY_MS),
    });
    const live = useMemo(
        () =>
            createNowRefresher(() => {
                const queryKey = inboxKeys.now(ws);
                if (document.visibilityState === 'hidden') void qc.invalidateQueries({ queryKey, refetchType: 'none' });
                else void refreshLive(qc, queryKey);
            }),
        [qc, ws],
    );
    useEffect(() => () => live.cancel(), [live]);
    usePrivateChannel(`workspace.${ws}.inbox`, 'inbox.updated', (payload) => {
        // «Entregado» o «Leído» no cambia quién espera.
        if (eventTouchesList((payload as { reason?: string } | null)?.reason)) live.push();
    });
    usePrivateChannel(`workspace.${ws}.inbox`, 'inbox.people', () => live.push());
    useRealtimeBack(() => live.push());
    return query;
}

/** Se movieron chats: el traspaso se ve ya mismo y se vuelven a pedir los números, la lista y los chats abiertos. */
function moved(qc: QueryClient, ws: string, transfer: Transfer): void {
    qc.setQueryData<InboxNow>(inboxKeys.now(ws), (now) => now && { ...now, transfers: [transfer, ...now.transfers.filter((x) => x.id !== transfer.id)].slice(0, 3) });
    for (const queryKey of [inboxKeys.now(ws), inboxKeys.lists(ws), inboxKeys.details(ws)]) void qc.invalidateQueries({ queryKey });
}

/** El aviso con «Deshacer» de cada traspaso: al deshacerlo desde la tarjeta se va, para no ofrecer lo que ya se hizo. */
const undoToasts = new Map<string, number>();

/** Pasar los chats de alguien o repartir los que esperan. El resultado se dice con «Deshacer» a la mano, también si ya se cambió de pantalla. */
function useTransferDone(ws: string) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const undo = useUndoTransfer(ws);
    return (transfer: Transfer) => {
        moved(qc, ws, transfer);
        if (working(transfer)) {
            toast.info(t('inboxNow.move.started'));
            return;
        }
        const { title, detail } = transferText(transfer, t);
        if (transfer.can_undo) undoToasts.set(transfer.id, toast.undo(title, t('inboxNow.transfer.undo'), () => undo.mutate(transfer.id), detail || undefined));
        else toast.info(title, detail || undefined);
    };
}

export function useHandOver(ws: string) {
    const done = useTransferDone(ws);
    return useMutation({
        mutationFn: ({ from, to, scope }: { from: string; to: string | null; scope: Scope }) =>
            api
                .post<{ data: Transfer }>(`${wsPath(ws)}/inbox/now/people/${from}/hand-over`, { ...(to === null ? {} : { to }), ...(scope === 'waiting' ? { only: 'waiting' } : {}) })
                .then((r) => r.data),
        onSuccess: done,
    });
}

/** Los que esperan sin dueño, todos o los de la cola de un equipo. */
export function useShare(ws: string) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const done = useTransferDone(ws);
    return useMutation({
        mutationFn: (team: string | null) => api.post<{ data: Transfer }>(`${wsPath(ws)}/inbox/now/share`, team === null ? {} : { team }).then((r) => r.data),
        onSuccess: done,
        onError: (error) => {
            // Casi siempre es que ya no espera nadie o que todos se llenaron: se dice y se ve cómo quedó.
            toast.info(errorMessage(error, t));
            void qc.invalidateQueries({ queryKey: inboxKeys.now(ws) });
        },
    });
}

export function useUndoTransfer(ws: string) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (transfer: string) => api.post<{ data: Transfer }>(`${wsPath(ws)}/inbox/now/transfers/${transfer}/undo`).then((r) => r.data),
        onMutate: (transfer) => {
            const shown = undoToasts.get(transfer);
            undoToasts.delete(transfer);
            if (shown !== undefined) useToasts.getState().dismiss(shown);
        },
        onSuccess: (transfer) => {
            moved(qc, ws, transfer);
            if (working(transfer)) return;
            const { title, detail } = transferText(transfer, t);
            toast.success(title, detail || undefined);
        },
        onError: (error) => {
            toast.error(t('inboxNow.transfer.undoFailed'), errorMessage(error, t));
            void qc.invalidateQueries({ queryKey: inboxKeys.now(ws) });
        },
    });
}

/** Quien administra cambia el estado de otra persona; si ella lo cambió entre tanto, gana ella y se dice cómo quedó. */
export function useSetPersonStatus(ws: string) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ person, status }: { person: NowPerson; status: StatusChoice }) =>
            api.put<{ ok: boolean }>(`${wsPath(ws)}/inbox/people/${person.id}/status`, { status, ...(person.version === null ? {} : { seen: person.version }) }),
        onSuccess: (_, { person, status }) => toast.success(t('inboxNow.people.changed', { name: person.name, status: t(`inboxNow.status.${status}`) }), t('inboxNow.people.changedHelp')),
        onError: (error) => {
            if (isApiError(error) && error.status === 409) toast.info(errorMessage(error, t));
            else toast.error(t('inboxNow.people.failed'), errorMessage(error, t));
        },
        onSettled: () => {
            for (const queryKey of [inboxKeys.now(ws), inboxKeys.agents(ws)]) void qc.invalidateQueries({ queryKey });
        },
    });
}

/** «Avísame», de cada quien: se guarda al tocarlo. */
export function useSaveWatch(ws: string) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const put = (watch: QueueWatch) => qc.setQueryData<InboxNow>(inboxKeys.now(ws), (now) => now && { ...now, watch });
    const mutationKey = ['inbox-watch', ws];
    return useMutation({
        mutationKey,
        scope: { id: mutationKey.join(':') },
        mutationFn: (watch: QueueWatch) => api.put<{ data: QueueWatch }>(`${wsPath(ws)}/inbox/now/watch`, watch).then((r) => r.data),
        onMutate: async (watch) => {
            await qc.cancelQueries({ queryKey: inboxKeys.now(ws) });
            const before = qc.getQueryData<InboxNow>(inboxKeys.now(ws))?.watch;
            put(watch);
            return before;
        },
        onError: (error, _, before) => {
            if (before !== undefined) put(before);
            toast.error(t('inboxNow.watch.failed'), errorMessage(error, t));
        },
        // Con dos cambios seguidos se pide al terminar el último: lo de en medio mostraría un momento lo anterior.
        onSettled: () => (qc.isMutating({ mutationKey }) === 1 ? void qc.invalidateQueries({ queryKey: inboxKeys.now(ws) }) : undefined),
    });
}
