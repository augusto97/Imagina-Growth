import { type InfiniteData, keepPreviousData, type QueryClient, useInfiniteQuery, useMutation, type UseMutationResult, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { errorMessage } from '@/features/contacts/errors';
import { api, isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { inboxKeys } from '../api';
import { metricsQuery, type MetricsPeriod } from '../metricsPeriod';
import type { ConversationDetail } from '../types';
import type { ChatsFilter, ScorePage, ScoreRow, TeamQuality } from './quality';

const qualityKeys = {
    all: (ws: string) => ['ws', ws, 'inbox', 'quality'] as const,
    team: (ws: string) => ['ws', ws, 'inbox', 'quality', 'team'] as const,
    /** Las páginas de notas: los chats de una persona o los comentarios propios. */
    pages: (ws: string) => ['ws', ws, 'inbox', 'quality', 'pages'] as const,
    score: (ws: string, id: string) => ['ws', ws, 'inbox', 'quality', 'score', id] as const,
};

/** Mientras se sabe de quién son las notas de antes, cada cuánto se mira cuántas faltan. */
const NAMING_MS = 5_000;

export function useTeamQuality(ws: string, period: MetricsPeriod, enabled = true) {
    return useQuery({
        queryKey: [...qualityKeys.team(ws), period],
        queryFn: ({ signal }) => api.get<{ data: TeamQuality }>(`${wsPath(ws)}/inbox/quality?${metricsQuery(period)}`, signal),
        select: (r) => r.data,
        enabled,
        placeholderData: keepPreviousData,
        refetchInterval: (q) => ((q.state.data?.data.pending ?? 0) > 0 ? NAMING_MS : false),
    });
}

function useScorePages(ws: string, key: readonly unknown[], path: string) {
    return useInfiniteQuery({
        queryKey: [...qualityKeys.pages(ws), ...key],
        queryFn: ({ signal, pageParam }) => api.get<ScorePage>(`${wsPath(ws)}/inbox/quality/${path}${pageParam === null ? '' : `${path.includes('?') ? '&' : '?'}before=${encodeURIComponent(pageParam)}`}`, signal),
        initialPageParam: null as string | null,
        getNextPageParam: (last) => last.next_before ?? undefined,
        select: (d) => d.pages.flatMap((p) => p.data),
        placeholderData: keepPreviousData,
    });
}

/** Los chats calificados de una persona, lo último primero. */
export function usePersonChats(ws: string, person: string, period: MetricsPeriod, { topic, low }: ChatsFilter) {
    const filter = `${topic === null ? '' : `&topic=${topic}`}${low ? '&low=1' : ''}`;
    return useScorePages(ws, ['chats', person, period, filter], `people/${person}/chats?${metricsQuery(period)}${filter}`);
}

/** Los comentarios que me dejaron. */
export const useMyComments = (ws: string) => useScorePages(ws, ['comments'], 'comments');

export function useScore(ws: string, id: string) {
    return useQuery({
        queryKey: qualityKeys.score(ws, id),
        queryFn: ({ signal }) => api.get<{ data: ScoreRow }>(`${wsPath(ws)}/inbox/quality/scores/${id}`, signal),
        select: (r) => r.data,
        // Al abrirla se mira cómo está ahora: alguien pudo contestar o quitarla.
        staleTime: 0,
    });
}

/** Lo que se puede hacer con una nota. */
export type ScoreChange = { do: 'comment'; text: string } | { do: 'uncomment' } | { do: 'reply'; text: string } | { do: 'count'; counted: boolean } | { do: 'recheck'; note: string } | { do: 'keep' };

function send(path: string, change: ScoreChange): Promise<{ data: ScoreRow }> {
    switch (change.do) {
        case 'comment':
            return api.put(`${path}/comment`, { text: change.text });
        case 'uncomment':
            return api.delete(`${path}/comment`);
        case 'reply':
            return api.put(`${path}/reply`, { text: change.text });
        case 'count':
            return api.put(`${path}/counted`, { counted: change.counted });
        case 'recheck':
            return api.post(`${path}/recheck`, change.note === '' ? {} : { note: change.note });
        case 'keep':
            return api.post(`${path}/recheck/keep`);
    }
}

/** De qué nota se habla: la fila completa o, en el chat, el comentario que espera respuesta. */
export type ScoreRef = Pick<ScoreRow, 'id'> & { comment: object | null; conversation: { id: string } };

/** La nota quedó así: se ve de una vez donde esté a la vista, y se vuelven a pedir los promedios, el chat y la lista. */
function saved(qc: QueryClient, ws: string, row: ScoreRow): void {
    const put = (rows: ScoreRow[]) => rows.map((r) => (r.id === row.id ? row : r));
    qc.setQueryData<{ data: ScoreRow }>(qualityKeys.score(ws, row.id), { data: row });
    qc.setQueriesData<InfiniteData<ScorePage>>({ queryKey: qualityKeys.pages(ws) }, (d) => d && { ...d, pages: d.pages.map((p) => ({ ...p, data: put(p.data) })) });
    // Una que ya se revisó sale de «Piden que las revises».
    qc.setQueriesData<{ data: TeamQuality }>({ queryKey: qualityKeys.team(ws) }, (d) => d && { data: { ...d.data, rechecks: put(d.data.rechecks).filter((r) => r.recheck?.status === 'asked') } });
    qc.setQueryData<ConversationDetail>(inboxKeys.detail(ws, row.conversation.id), (c) => (c?.quality_comment?.id === row.id && !row.can.reply ? { ...c, quality_comment: null } : c));
    // «Desempeño» del agente también promedia estas notas.
    for (const queryKey of [qualityKeys.team(ws), inboxKeys.detail(ws, row.conversation.id), inboxKeys.lists(ws), ['ws', ws, 'agent', 'quality']]) void qc.invalidateQueries({ queryKey });
}

export function useChangeScore(ws: string) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const change: UseMutationResult<ScoreRow, Error, { row: ScoreRef; change: ScoreChange }> = useMutation({
        mutationFn: ({ row, change: what }: { row: ScoreRef; change: ScoreChange }) => send(`${wsPath(ws)}/inbox/quality/scores/${row.id}`, what).then((r) => r.data),
        onSuccess: (now, { row, change: what }) => {
            saved(qc, ws, now);
            const name = now.person?.name ?? t('inboxQuality.someone');
            switch (what.do) {
                case 'comment':
                    return row.comment === null ? toast.success(t('inboxQuality.done.comment'), t('inboxQuality.done.commentHelp', { name })) : toast.success(t('inboxQuality.done.edited'));
                case 'count':
                    // Con «Deshacer» a la mano; al volver a contarla no hace falta: el botón sigue ahí.
                    return what.counted
                        ? toast.success(t('inboxQuality.done.counted'))
                        : toast.undo(t('inboxQuality.done.excluded'), t('inboxQuality.undo'), () => change.mutate({ row: now, change: { do: 'count', counted: true } }), t('inboxQuality.done.excludedHelp'));
                default:
                    return toast.success(t(`inboxQuality.done.${what.do}`));
            }
        },
        onError: (error, { row }) => {
            toast.error(t('inboxQuality.failed'), errorMessage(error, t));
            // Alguien la cambió entre tanto: se ve cómo quedó.
            if (isApiError(error) && (error.status === 409 || error.status === 404)) {
                void qc.invalidateQueries({ queryKey: qualityKeys.all(ws) });
                void qc.invalidateQueries({ queryKey: inboxKeys.detail(ws, row.conversation.id) });
            }
        },
    });
    return change;
}

/** «Que cada persona vea su calidad»: se guarda al tocarlo. */
export function useSavePeopleSee(ws: string) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const put = (on: boolean) => qc.setQueriesData<{ data: TeamQuality }>({ queryKey: qualityKeys.team(ws) }, (d) => d && { data: { ...d.data, people_see: on } });
    return useMutation({
        mutationFn: (on: boolean) => api.put<{ data: { people_see: boolean } }>(`${wsPath(ws)}/inbox/quality/settings`, { people_see: on }).then((r) => r.data.people_see),
        onSuccess: (on) => {
            put(on);
            toast.success(t(on ? 'inboxQuality.see.on' : 'inboxQuality.see.off'));
        },
        onError: (error) => toast.error(t('inboxQuality.see.failed'), errorMessage(error, t)),
    });
}
