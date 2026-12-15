import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/**
 * Preguntas sugeridas de Messenger e Instagram (0.53.0, «ice breakers»): hasta `max` preguntas que la persona ve al
 * abrir el chat por primera vez (`GET|PUT channels/{id}/ice-breakers`). Tocar una llega a la bandeja como un mensaje.
 */

export interface IceBreakersData {
    questions: string[];
    max: number;
    question_max: number;
}

const breakersKey = (ws: string, account: string) => ['ws', ws, 'channels', 'ice-breakers', account] as const;

export function useIceBreakers(ws: string, account: string, enabled = true) {
    return useQuery({
        queryKey: breakersKey(ws, account),
        enabled,
        retry: false,
        queryFn: async ({ signal }) => (await api.get<{ data: IceBreakersData }>(`${wsPath(ws)}/channels/${account}/ice-breakers`, signal)).data,
    });
}

export function useSaveIceBreakers(ws: string, account: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (questions: string[]) => (await api.put<{ data: IceBreakersData }>(`${wsPath(ws)}/channels/${account}/ice-breakers`, { questions })).data,
        onSuccess: (data) => qc.setQueryData(breakersKey(ws, account), data),
    });
}

/** Las preguntas en el formulario: siempre `max` casillas (las guardadas primero). */
export function breakersForm(questions: string[], max: number): string[] {
    return Array.from({ length: max }, (_, i) => questions[i] ?? '');
}

/** Lo que se manda al guardar: sin vacías ni repetidas (sin importar mayúsculas), en el orden escrito. */
export function breakersBody(form: string[]): string[] {
    const seen = new Set<string>();
    const out: string[] = [];
    for (const raw of form) {
        const q = raw.trim().replace(/\s+/g, ' ');
        const key = q.toLocaleLowerCase('es');
        if (q === '' || seen.has(key)) continue;
        seen.add(key);
        out.push(q);
    }
    return out;
}

/** Los índices de las preguntas que pasan del tope. */
export function breakersTooLong(form: string[], questionMax: number): number[] {
    return form.flatMap((q, i) => (q.trim().length > questionMax ? [i] : []));
}
