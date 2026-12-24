import { useMutation, useQueryClient } from '@tanstack/react-query';
import { wsPath } from '@/api/queries';
import { parseKeywords } from '@/features/channels/commentReplies';
import { api } from '@/lib/api';
import { commentKeys, type SocialComment } from './api';

/*
 * La IA responde los comentarios (0.65.0, modulos.md M11): lo que hace en cada página o cuenta y lo que dejó en cada comentario
 * (`ai` de la fila). La lógica pura repite la del hub (`CommentAi`): los modos, a quién se le escribe por privado y los topes. Desde la
 * 0.86.0 los ajustes se leen y se guardan todos juntos, con la forma de hablar en redes (`aiPage.ts`).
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
    // Apagada no hace nada: ahí no falta elegir.
    if (form.enabled && form.private !== 'off' && form.private_scope === 'some' && form.private_intents.length === 0 && words.length === 0) out.push('noCases');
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
    /** El tema que el negocio prefiere no tratar en público, si fue por eso. */
    topic: string | null;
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
    return { status: ai.status, reason: ai.reason, topic: ai.topic, public: publicDraft, private: privateDraft };
}

/** La insignia de la IA en la tarjeta: respondió sola, ocultó el spam o se lo pasó al equipo. */
export function aiBadge(comment: Pick<SocialComment, 'ai' | 'reply' | 'private' | 'status'>): 'answered' | 'hidden' | 'team' | null {
    if (comment.reply?.by_ai || comment.private?.by_ai) return 'answered';
    if (comment.ai?.status === 'hidden') return 'hidden';
    if (comment.ai?.status === 'team' && comment.status === 'open') return 'team';
    return null;
}
