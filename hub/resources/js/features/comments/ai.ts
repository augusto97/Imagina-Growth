import { useMutation, useQueries, useQuery, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { parseKeywords } from '@/features/channels/commentReplies';
import { api } from '@/lib/api';
import { commentKeys, type SocialComment } from './api';
import type { CommentNetwork } from './logic';

/*
 * La IA responde los comentarios (0.65.0, modulos.md M11): los ajustes de cada página o cuenta
 * (`GET|PUT channels/{id}/comment-ai`, `CommentAiController`) y lo que la IA dejó en cada comentario (`ai` de la fila).
 * La lógica pura repite la del hub (`CommentAi`): los modos, a quién se le escribe por privado y los topes.
 */

export type AiMode = 'off' | 'auto' | 'review';

export type AiScope = 'interest' | 'some';

export type AiIntent = 'price' | 'buy' | 'info' | 'availability';

export const AI_MODES: readonly AiMode[] = ['off', 'auto', 'review'];

export const AI_INTENTS: readonly AiIntent[] = ['price', 'buy', 'info', 'availability'];

export interface CommentAiSettings {
    enabled: boolean;
    public: AiMode;
    private: AiMode;
    private_scope: AiScope;
    private_intents: AiIntent[];
    private_keywords: string[];
    hide_spam: boolean;
    instructions: string;
}

export interface CommentAiLimits {
    keywords: number;
    keyword: number;
    instructions: number;
    per_hour: number;
    reply_days: number;
}

export interface CommentAiData {
    network: CommentNetwork;
    settings: CommentAiSettings;
    /** Por qué la IA no está disponible (`AiAvailability`): `disabled`, `plan` o `budget`; null = disponible. */
    ai_unavailable: 'disabled' | 'plan' | 'budget' | 'own_key' | 'own_models' | 'own_error' | 'own_budget' | null;
    stats: { days: number; public: number; private: number; review: number; team: number; hidden: number };
    limits: CommentAiLimits;
    intents: AiIntent[];
    /** Lo que deja la red (0.66.0): LinkedIn no tiene mensaje privado ni deja ocultar comentarios ajenos. */
    supports?: { private: boolean; hide: boolean };
    subscription_error?: string | null;
}

export const commentAiKeys = {
    one: (ws: string, account: string) => ['ws', ws, 'comment-ai', account] as const,
};

const commentAiQuery = (ws: string, account: string | null, enabled = true) => ({
    queryKey: commentAiKeys.one(ws, account ?? '-'),
    enabled: enabled && account !== null,
    queryFn: ({ signal }: { signal: AbortSignal }) => api.get<{ data: CommentAiData }>(`${wsPath(ws)}/channels/${account}/comment-ai`, signal),
});

export function useCommentAi(ws: string, account: string | null) {
    return useQuery(commentAiQuery(ws, account));
}

/** Los ajustes de varias cuentas a la vez, en el mismo orden. */
export function useCommentAis(ws: string, accounts: string[], enabled: boolean) {
    return useQueries({ queries: accounts.map((id) => commentAiQuery(ws, id, enabled)) });
}

export function useSaveCommentAi(ws: string, account: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: (body: CommentAiSettings) => api.put<{ data: CommentAiData }>(`${wsPath(ws)}/channels/${account}/comment-ai`, body),
        onSuccess: (res) => {
            qc.setQueryData(commentAiKeys.one(ws, account), { data: res.data });
            // La lista dice qué cuentas tienen la IA encendida.
            void qc.invalidateQueries({ queryKey: commentKeys.all(ws) });
        },
    });
}

/** «Descartar» lo que propuso la IA: una de las dos propuestas o las dos. */
export function useDismissAi(ws: string) {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: ({ id, which }: { id: string; which: 'public' | 'private' | 'all' }) =>
            api.post<{ data: SocialComment }>(`${wsPath(ws)}/inbox/comments/${id}/ai/dismiss`, { which }),
        onSuccess: () => void qc.invalidateQueries({ queryKey: commentKeys.all(ws) }),
    });
}

/** El formulario: las palabras se escriben separadas por comas. */
export interface CommentAiForm {
    enabled: boolean;
    public: AiMode;
    private: AiMode;
    private_scope: AiScope;
    private_intents: AiIntent[];
    keywords: string;
    hide_spam: boolean;
    instructions: string;
}

export function aiFormFrom(settings: CommentAiSettings): CommentAiForm {
    return {
        enabled: settings.enabled,
        public: settings.public,
        private: settings.private,
        private_scope: settings.private_scope,
        private_intents: [...settings.private_intents],
        keywords: settings.private_keywords.join(', '),
        hide_spam: settings.hide_spam,
        instructions: settings.instructions,
    };
}

export function aiBodyFrom(form: CommentAiForm): CommentAiSettings {
    return {
        enabled: form.enabled,
        public: form.public,
        private: form.private,
        private_scope: form.private_scope,
        private_intents: AI_INTENTS.filter((i) => form.private_intents.includes(i)),
        private_keywords: parseKeywords(form.keywords),
        hide_spam: form.hide_spam,
        instructions: form.instructions.trim(),
    };
}

export function toggleIntent(list: readonly AiIntent[], intent: AiIntent): AiIntent[] {
    return list.includes(intent) ? list.filter((i) => i !== intent) : [...list, intent];
}

/** ¿Hace algo? La misma regla de `CommentAi::hasWork`: en público, por privado (a alguien) u ocultar el spam. */
export function aiHasWork(form: CommentAiForm): boolean {
    const privateWork = form.private !== 'off' && (form.private_scope === 'interest' || form.private_intents.length > 0 || parseKeywords(form.keywords).length > 0);
    return form.public !== 'off' || privateWork || form.hide_spam;
}

export type AiFormProblem = 'nothing' | 'noCases' | 'tooManyKeywords' | 'keywordTooLong' | 'instructionsTooLong';

export function aiFormProblems(form: CommentAiForm, limits: CommentAiLimits): AiFormProblem[] {
    const out: AiFormProblem[] = [];
    const words = parseKeywords(form.keywords);
    if (form.private !== 'off' && form.private_scope === 'some' && form.private_intents.length === 0 && words.length === 0) out.push('noCases');
    if (form.enabled && !aiHasWork(form) && !out.includes('noCases')) out.push('nothing');
    if (words.length > limits.keywords) out.push('tooManyKeywords');
    if (words.some((w) => w.length > limits.keyword)) out.push('keywordTooLong');
    if (form.instructions.trim().length > limits.instructions) out.push('instructionsTooLong');
    return out;
}

/** Las frases del resumen de la tarjeta: qué hace en público, por privado y con el spam (llaves de `comments.ai.summary`). */
export function aiSummary(settings: CommentAiSettings): string[] {
    if (!settings.enabled) return [];
    const out: string[] = [];
    if (settings.public !== 'off') out.push(`public.${settings.public}`);
    if (settings.private !== 'off') out.push(`private.${settings.private}.${settings.private_scope}`);
    if (settings.hide_spam) out.push('spam');
    return out;
}

/** Lo que la IA dejó en el comentario para una persona: propuestas para aprobar o un motivo para el equipo. */
export interface AiProposal {
    status: 'review' | 'team';
    reason: string | null;
    public: string | null;
    private: string | null;
}

export function aiProposal(comment: Pick<SocialComment, 'ai' | 'status' | 'reply' | 'private'>): AiProposal | null {
    const ai = comment.ai;
    if (ai === null || comment.status === 'removed' || (ai.status !== 'review' && ai.status !== 'team')) return null;
    const publicDraft = comment.reply === null ? ai.public_draft : null;
    const privateDraft = comment.private === null ? ai.private_draft : null;
    if (ai.status === 'review' && publicDraft === null && privateDraft === null) return null;
    if (ai.status === 'team' && comment.status === 'done' && publicDraft === null && privateDraft === null) return null;
    return { status: ai.status, reason: ai.reason, public: publicDraft, private: privateDraft };
}

/** La insignia de la IA en la tarjeta: respondió sola, ocultó el spam o se lo pasó al equipo. */
export function aiBadge(comment: Pick<SocialComment, 'ai' | 'reply' | 'private' | 'status'>): 'answered' | 'hidden' | 'team' | null {
    if (comment.reply?.by_ai || comment.private?.by_ai) return 'answered';
    if (comment.ai?.status === 'hidden') return 'hidden';
    if (comment.ai?.status === 'team' && comment.status === 'open') return 'team';
    return null;
}
