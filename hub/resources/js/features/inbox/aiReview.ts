import type { AiReview, AiSuggestion, ChatEvent, ConversationDetail } from './types';

/*
 * La respuesta de la IA que espera la aprobación de una persona en un tema delicado (0.22.0,
 * docs/diseno/acciones-revisor.md §3.3) y las acciones propias en la línea de tiempo del chat. Lógica pura con pruebas
 * (aiReview.test.ts); la tarjeta, la marca de la lista y el filtro están en `AiReview.tsx`.
 */

/** Los temas de fábrica; los propios llegan con su clave y su título. */
export const BUILT_IN_TOPICS = ['complaint', 'refund', 'legal', 'health'] as const;

/** La clave del texto de un tema (`inbox.review.topics.<clave>`) o `custom` para los propios. */
export function topicKey(topic: string): string {
    return (BUILT_IN_TOPICS as readonly string[]).includes(topic) ? topic : 'custom';
}

/** El nombre de un tema propio: su título o, si no llegó, la clave legible («envios_exterior» → «envios exterior»). */
export function customTopicName(review: Pick<AiReview, 'topic' | 'topic_title'>): string {
    return review.topic_title?.trim() || review.topic.replace(/_/g, ' ');
}

/** Los minutos que faltan para que venza (redondeados hacia arriba; negativos si ya venció), o null sin fecha. */
export function minutesLeft(dueAt: string | null | undefined, now: Date = new Date()): number | null {
    if (!dueAt) return null;
    const due = new Date(dueAt).getTime();
    if (Number.isNaN(due)) return null;
    const ms = due - now.getTime();
    return ms > 0 ? Math.ceil(ms / 60_000) : Math.floor(ms / 60_000);
}

/** Cuándo vence, en palabras: la clave del texto y los minutos. */
export function dueLabel(dueAt: string | null | undefined, now: Date = new Date()): { key: 'due' | 'dueSoon' | 'overdue' | 'noDue'; count: number } {
    const left = minutesLeft(dueAt, now);
    if (left === null) return { key: 'noDue', count: 0 };
    if (left <= 0) return { key: 'overdue', count: 0 };
    if (left <= 1) return { key: 'dueSoon', count: 1 };
    return { key: 'due', count: left };
}

/** El texto que preparó la IA: el de la revisión o, si es el mismo turno, el de la sugerencia. */
export function reviewText(c: Pick<ConversationDetail, 'ai_review' | 'ai_suggestion'>): string | null {
    const review = c.ai_review;
    if (!review) return null;
    if (review.text && review.text.trim() !== '') return review.text;
    if (c.ai_suggestion && c.ai_suggestion.id === review.turn && c.ai_suggestion.text.trim() !== '') return c.ai_suggestion.text;
    return null;
}

/** La sugerencia de siempre es la misma respuesta que espera aprobación: no se muestra dos veces. */
export function isReviewSuggestion(c: Pick<ConversationDetail, 'ai_review'>, suggestion: Pick<AiSuggestion, 'id'> | null | undefined): boolean {
    return Boolean(c.ai_review && suggestion && suggestion.id === c.ai_review.turn);
}

/* ---- La línea de tiempo ---- */

type Line = { key: string; values: Record<string, string> };

const ACTION_ERRORS = ['timeout', 'unsafe_url', 'http_4xx', 'http_5xx', 'not_json', 'too_large', 'connection', 'auth', 'gone', 'changed', 'busy', 'refused', 'no_result'] as const;

/**
 * Una ejecución de una acción en el chat, en palabras: «La IA consultó «Consultar mi envío»: correcto», «El cliente
 * confirmó «Crear garantía»», «Crear garantía falló: tu sistema no respondió a tiempo». Las simuladas (pruebas) no se
 * muestran.
 */
export function actionEventLine(e: ChatEvent): Line | null {
    // Lo que autorizó o negó alguien del equipo (0.90.0) ya lo dice lo que la IA pidió permiso para hacer (`approvalEventLine`).
    if (e.actor.kind === 'user') return null;
    const name = e.data.name ?? '';
    switch (e.data.status) {
        case 'succeeded':
            return { key: `inbox.timeline.action_succeeded${e.data.kind === 'read' || e.data.kind === 'write' ? `_${e.data.kind}` : ''}`, values: { name } };
        case 'failed': {
            const error = (ACTION_ERRORS as readonly string[]).includes(e.data.error ?? '') ? (e.data.error as string) : 'other';
            return { key: `inbox.timeline.action_failed_${error}`, values: { name } };
        }
        case 'awaiting_confirmation':
            return { key: 'inbox.timeline.action_awaiting', values: { name } };
        case 'confirmed':
            return { key: 'inbox.timeline.action_confirmed', values: { name } };
        case 'declined':
            return { key: 'inbox.timeline.action_declined', values: { name } };
        case 'expired':
            return { key: 'inbox.timeline.action_expired', values: { name } };
        case 'rejected':
            return { key: 'inbox.timeline.action_rejected', values: { name } };
        default:
            return null;
    }
}

/** «La IA preparó una respuesta y espera tu aprobación: Reembolso» (los temas propios, por su título). */
export function reviewEventLine(e: ChatEvent): Line {
    const topic = e.data.topic ?? '';
    const key = topicKey(topic);
    return key === 'custom' ? { key: 'inbox.timeline.review_custom', values: { topic: customTopicName({ topic, topic_title: e.data.title ?? null }) } } : { key: `inbox.timeline.review_${key}`, values: {} };
}

/** Lo que dice el aviso de un tema en la tarjeta: la clave del texto y, si es propio, su nombre. */
export function topicLabel(review: Pick<AiReview, 'topic' | 'topic_title'>): { key: string; name: string } {
    const key = topicKey(review.topic);
    return { key: `inbox.review.topics.${key}`, name: key === 'custom' ? customTopicName(review) : '' };
}

/** El aviso del celular «Revisar» (`?accion=revisar`) trae esta tarjeta a la vista y le da el foco (ChatPremiumBridge). */
export const AI_REVIEW_ID = 'igr-ai-review';

/** Trae a la vista la tarjeta de la respuesta que espera aprobación y le da el foco (después de pintar el chat). */
export function focusReview(): void {
    requestAnimationFrame(() => {
        const card = document.getElementById(AI_REVIEW_ID);
        if (!card) return;
        card.scrollIntoView({ block: 'nearest' });
        card.focus({ preventScroll: true });
    });
}
