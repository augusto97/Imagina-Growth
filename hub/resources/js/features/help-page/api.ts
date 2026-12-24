import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { knowledgeKeys } from '@/features/agent/knowledgeApi';
import { errorMessage } from '@/features/contacts/errors';
import { api } from '@/lib/api';
import { toast } from '@/stores/toast';
import { helpChanged, helpKeys } from './keys';
import type { HelpChange, HelpCounts, HelpItem, HelpPage, HelpSearch, HelpSettings } from './types';

/* La página de ayuda en el panel (0.91.0): GET/PUT agent/help-page… del hub. */

const path = (ws: string, rest = '') => `${wsPath(ws)}/agent/help-page${rest}`;

export function useHelpPage(ws: string, enabled = true) {
    return useQuery({ queryKey: helpKeys.page(ws), enabled, queryFn: ({ signal }) => api.get<HelpPage>(path(ws), signal) });
}

/** Todo lo que se puede mostrar, con el comienzo de cada cosa. */
export function useHelpItems(ws: string) {
    return useQuery({ queryKey: helpKeys.items(ws), queryFn: ({ signal }) => api.get<{ items: HelpItem[]; counts: HelpCounts }>(path(ws, '/items'), signal) });
}

/** Una, con todo su texto. */
export function useHelpItem(ws: string, id: string | null) {
    return useQuery({
        queryKey: helpKeys.item(ws, id ?? ''),
        enabled: id !== null,
        // Se lee para decidir si se muestra: siempre como está ahora.
        staleTime: 0,
        queryFn: ({ signal }) => api.get<{ item: HelpItem & { body: string } }>(path(ws, `/items/${id ?? ''}`), signal).then((r) => r.item),
    });
}

export function useHelpSearches(ws: string) {
    return useQuery({ queryKey: helpKeys.searches(ws), queryFn: ({ signal }) => api.get<{ data: HelpSearch[] }>(path(ws, '/searches'), signal).then((r) => r.data) });
}

/** Lo que se manda: un tema nuevo va sin clave y el hub se la pone. */
export type HelpSettingsPatch = Partial<Omit<HelpSettings, 'topics'> & { topics: { key: string | null; name: string }[] }>;

/**
 * Publicarla, salir en Google, el título y los temas: cada cosa se guarda al tocarla. En fila (`scope`), porque los temas van siempre
 * completos; mientras responde ya se ve como va a quedar, y si falla vuelve a como estaba.
 */
export function useSaveHelp(ws: string) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    const mutationKey = ['help-page', ws, 'settings'];
    return useMutation({
        mutationKey,
        scope: { id: mutationKey.join(':') },
        mutationFn: (patch: HelpSettingsPatch) => api.put<HelpPage>(path(ws), patch),
        onMutate: async (patch) => {
            await qc.cancelQueries({ queryKey: helpKeys.page(ws) });
            // Un tema nuevo se ve cuando el hub le pone su clave, y «Publicada», cuando quedó: su enlace no abre antes.
            const topics = patch.topics?.every((topic) => topic.key !== null) ? patch.topics.map((topic) => ({ key: topic.key ?? '', name: topic.name })) : null;
            qc.setQueryData<HelpPage>(helpKeys.page(ws), (page) => page && { ...page, settings: { ...page.settings, ...patch, on: page.settings.on, topics: topics ?? page.settings.topics } });
        },
        onSuccess: (page) => {
            if (qc.isMutating({ mutationKey }) === 1) qc.setQueryData(helpKeys.page(ws), page);
        },
        onError: (error) => toast.error(errorMessage(error, t)),
        // Con dos toques seguidos se pide al terminar el último: lo de en medio mostraría un momento lo anterior.
        onSettled: () => (qc.isMutating({ mutationKey }) === 1 ? helpChanged(qc, ws) : undefined),
    });
}

export type ItemChange = { id: string; show?: boolean; topic?: string; reviewed?: string[] };

/** Mostrar, quitar o cambiar de tema, una o mil. Lo que falta leer vuelve en `pending`. */
export function useChooseHelp(ws: string) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (items: ItemChange[]) => api.put<{ pending: HelpItem[]; items: HelpItem[]; counts: HelpCounts }>(path(ws, '/items'), { items }),
        onSuccess: ({ items, counts }) => {
            const changed = new Map(items.map((item) => [item.id, item]));
            qc.setQueryData<{ items: HelpItem[]; counts: HelpCounts }>(helpKeys.items(ws), (now) => now && { items: now.items.map((item) => changed.get(item.id) ?? item), counts });
            qc.setQueryData<HelpPage>(helpKeys.page(ws), (page) => page && { ...page, counts });
        },
        onError: (error) => toast.error(errorMessage(error, t)),
        onSettled: () => {
            helpChanged(qc, ws);
            // La biblioteca y la ficha dicen cuáles están en la página.
            void qc.invalidateQueries({ queryKey: knowledgeKeys.overview(ws) });
        },
    });
}

export function useDismissSearch(ws: string) {
    const { t } = useTranslation();
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (id: string) => api.post(path(ws, `/searches/${id}/dismiss`)),
        onSuccess: (_, id) => qc.setQueryData<HelpSearch[]>(helpKeys.searches(ws), (rows) => rows?.filter((row) => row.id !== id)),
        onError: (error) => toast.error(errorMessage(error, t)),
    });
}

/** Queda en lo que sabe el agente y, si se elige, en la página. */
export function useAnswerSearch(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, ...body }: { id: string; question: string; answer: string; help?: HelpChange; replaces?: string[] }) => api.post(path(ws, `/searches/${id}/answer`), body),
        onSuccess: () => {
            void qc.invalidateQueries({ queryKey: knowledgeKeys.all(ws) });
            helpChanged(qc, ws);
        },
    });
}

/** La dirección de la vista previa vale media hora en el hub: se renueva antes. */
const PREVIEW_MS = 20 * 60_000;

/**
 * La página como se ve ahora, publicada o no. Van los ajustes de la pantalla: un tema que se acaba de mover se ve en su lugar aunque
 * todavía se esté guardando. `sign` cambia con las respuestas que se ven.
 */
export function useHelpPreview(ws: string, { title, intro, topics }: HelpSettings, sign: string) {
    const body = JSON.stringify({ title, intro, topics });
    return useQuery({
        queryKey: helpKeys.preview(ws, `${body}|${sign}`),
        staleTime: PREVIEW_MS,
        refetchInterval: PREVIEW_MS,
        refetchOnWindowFocus: false,
        placeholderData: keepPreviousData,
        queryFn: () => api.post<{ url: string }>(path(ws, '/preview'), JSON.parse(body)).then((r) => r.url),
    });
}
