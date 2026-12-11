import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { api } from '@/lib/api';

/*
 * Comentarios de Instagram y Facebook al chat (0.32.0, revisión de módulos C12): las reglas de una cuenta de Messenger o
 * Instagram. Rutas en hub/routes/api/comment-replies.php; la comparación es la misma de `Messaging\Comments\CommentReplies`
 * (sin mayúsculas, tildes ni signos y por palabras completas), así «Pruébalo» dice lo mismo que hará el hub.
 */

export interface CommentRule {
    keywords: string[];
    message: string;
}

export interface CommentLimits {
    rules: number;
    keywords: number;
    keyword: number;
    message: number;
    reply_days: number;
    per_person_hours: number;
}

export interface CommentRepliesData {
    network: 'facebook' | 'instagram';
    enabled: boolean;
    rules: CommentRule[];
    last_error: { code: string; message: string; at: string } | null;
    stats: { days: number; sent: number; replied: number };
    limits: CommentLimits;
    /** Solo al guardar las de Messenger: si Meta no dejó suscribir la página a los comentarios, el motivo. */
    subscription_error?: string | null;
}

/** Lo que se edita: las palabras de cada regla como un texto separado por comas. */
export interface CommentRuleForm {
    keywords: string;
    message: string;
}

export interface CommentRepliesForm {
    enabled: boolean;
    rules: CommentRuleForm[];
}

export type RuleProblem = 'noKeywords' | 'tooManyKeywords' | 'keywordTooLong' | 'noMessage' | 'messageTooLong';

/** Sin mayúsculas, tildes ni signos: solo letras, números y un espacio entre palabras (como `CommentReplies::text`). */
export function normalizeText(value: string): string {
    return value
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, ' ')
        .trim();
}

/** Las palabras de un texto separado por comas o renglones, sin vacías ni repetidas (se queda la primera forma). */
export function parseKeywords(text: string): string[] {
    const seen = new Set<string>();
    const out: string[] = [];
    for (const raw of text.split(/[,\n]/)) {
        const word = raw.trim().replace(/\s+/g, ' ');
        const key = normalizeText(word);
        if (key === '' || seen.has(key)) continue;
        seen.add(key);
        out.push(word);
    }
    return out;
}

/** La primera regla con una palabra en el comentario, con la palabra; null si ninguna. */
export function matchKeyword(comment: string, rules: CommentRule[]): { rule: number; keyword: string } | null {
    const text = ` ${normalizeText(comment)} `;
    if (text.trim() === '') return null;
    for (const [i, rule] of rules.entries()) {
        for (const keyword of rule.keywords) {
            const key = normalizeText(keyword);
            if (key !== '' && text.includes(` ${key} `)) return { rule: i, keyword };
        }
    }
    return null;
}

export function formFrom(data: CommentRepliesData): CommentRepliesForm {
    return {
        enabled: data.enabled,
        rules: data.rules.length > 0 ? data.rules.map((r) => ({ keywords: r.keywords.join(', '), message: r.message })) : [{ keywords: '', message: '' }],
    };
}

/** Las reglas que se mandan: sin las vacías del todo. */
export function rulesFrom(form: CommentRepliesForm): CommentRule[] {
    return form.rules.map((r) => ({ keywords: parseKeywords(r.keywords), message: r.message.trim() })).filter((r) => r.keywords.length > 0 || r.message !== '');
}

export function bodyFrom(form: CommentRepliesForm): { enabled: boolean; rules: CommentRule[] } {
    return { enabled: form.enabled, rules: rulesFrom(form) };
}

/** Encendido sin ninguna regla con palabras y mensaje: no hay a qué responder. */
export function needsRule(form: CommentRepliesForm): boolean {
    return form.enabled && rulesFrom(form).length === 0;
}

/** Qué le falta a cada regla (por su posición en el formulario; las vacías del todo no cuentan); vacío si se puede guardar. */
export function ruleProblems(form: CommentRepliesForm, limits: CommentLimits): Record<number, RuleProblem> {
    const out: Record<number, RuleProblem> = {};
    form.rules.forEach((r, i) => {
        const keywords = parseKeywords(r.keywords);
        const message = r.message.trim();
        if (keywords.length === 0 && message === '') return;
        if (keywords.length === 0) out[i] = 'noKeywords';
        else if (keywords.length > limits.keywords) out[i] = 'tooManyKeywords';
        else if (keywords.some((k) => k.length > limits.keyword)) out[i] = 'keywordTooLong';
        else if (message === '') out[i] = 'noMessage';
        else if (message.length > limits.message) out[i] = 'messageTooLong';
    });
    return out;
}

const repliesKey = (ws: string, id: string) => ['ws', ws, 'channels', id, 'comment-replies'] as const;

export function useCommentReplies(ws: string, id: string | null) {
    return useQuery({
        queryKey: repliesKey(ws, id ?? ''),
        queryFn: ({ signal }) => api.get<{ data: CommentRepliesData }>(`${wsPath(ws)}/channels/${id}/comment-replies`, signal),
        enabled: id !== null,
        retry: false,
        staleTime: 0,
    });
}

export function useSaveCommentReplies(ws: string, id: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: { enabled: boolean; rules: CommentRule[] }) => api.put<{ data: CommentRepliesData }>(`${wsPath(ws)}/channels/${id}/comment-replies`, body),
        onSuccess: () => qc.invalidateQueries({ queryKey: repliesKey(ws, id) }),
    });
}
