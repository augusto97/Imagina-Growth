import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/*
 * «Si el cliente dice…» (0.93.0, docs/diseno/reglas-y-ritmo.md §3): las ideas del negocio, lo que gastan y «Pruébala con tus chats».
 */

/** Dónde se usa una idea; `path`, relativo a /w/:ws. */
export interface SaysUse {
    kind: 'trigger' | 'condition' | 'routing';
    name: string | null;
    path: string;
}

export interface SaysIdea {
    phrase: string;
    uses: SaysUse[];
    /** Cuántas veces la han dicho. */
    hits: number;
    last_hit_at: string | null;
    /** Por qué no se lee: habla de algo delicado de una persona. */
    blocked: string | null;
}

/** La IA no está leyendo: qué pasa y dónde se arregla. `stops`: no lee nada; si no, falla a ratos. */
export interface SaysAi {
    reason: string;
    stops: boolean;
    message: string;
    action: { label: string; path: string };
}

export interface SaysOverview {
    max: number;
    ideas: SaysIdea[];
    ai: SaysAi | null;
    /** Con los mensajes del negocio: null si no se sabe el precio de su modelo. */
    cost: { messages: number; monthly: number | null; per_thousand: number | null; currency: string; own_key: boolean };
    trial: { left: number; days: number; seconds: number; cost: number | null };
}

export interface TrialRow {
    id: string;
    conversation: string;
    name: string;
    at: string;
    /** Lo dijo en una nota de voz o se leyó en la foto o el archivo que mandó; null si lo escribió. */
    kind: 'audio' | 'image' | null;
    before: string;
    /** La frase del cliente en la que se apoyó; vacía en los que no. */
    mark: string;
    after: string;
}

export interface Trial {
    id: string;
    phrase: string;
    status: 'running' | 'done' | 'failed' | 'replaced';
    days: number;
    /** Lo que escribieron y lo que se va a leer de eso. */
    found: number;
    total: number;
    read: number;
    yes_count: number;
    yes: TrialRow[];
    no: TrialRow[];
    error: string | null;
    left?: number;
}

export const saysKeys = {
    all: (ws: string) => ['ws', ws, 'says'] as const,
    trial: (ws: string, id: string | null) => ['ws', ws, 'says', 'trial', id] as const,
};

export function useSays(ws: string, enabled = true) {
    return useQuery({ queryKey: saysKeys.all(ws), queryFn: ({ signal }) => api.get<SaysOverview>(`${wsPath(ws)}/says`, signal), enabled, staleTime: 60_000 });
}

export function useStartTrial(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (phrase: string) => api.post<Trial>(`${wsPath(ws)}/says/trials`, { phrase }),
        onSuccess: (trial) => {
            qc.setQueryData(saysKeys.trial(ws, trial.id), trial);
            void qc.invalidateQueries({ queryKey: saysKeys.all(ws), exact: true });
        },
    });
}

/** Mientras lee, pregunta por dónde va cada segundo y medio. */
export function useTrial(ws: string, id: string | null) {
    return useQuery({
        queryKey: saysKeys.trial(ws, id),
        queryFn: ({ signal }) => api.get<Trial>(`${wsPath(ws)}/says/trials/${id}`, signal),
        enabled: id !== null,
        refetchInterval: (query) => (query.state.data === undefined || query.state.data.status === 'running' ? 1500 : false),
        refetchOnMount: (query) => query.state.data?.status === 'running',
        staleTime: 1000,
    });
}

/** La misma idea escrita con otras mayúsculas o espacios es una sola, como la cuenta el hub (`Phrase::key`). */
export function samePhrase(a: string, b: string): boolean {
    return foldPhrase(a) === foldPhrase(b);
}

function foldPhrase(text: string): string {
    return text
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^\p{L}\p{N}]+/gu, ' ')
        .trim();
}
