import type { WebhookRow } from './api';

/* El estado de un webhook en palabras del dueño (0.80.0): un corte no lo apaga, lo que falta espera y sale solo. */

export type WebhookNotice = 'holding' | 'sending' | 'autoPaused' | null;

type Health = Pick<WebhookRow, 'status' | 'holding' | 'waiting' | 'paused_reason'>;

/** Qué avisar: esperando a que el sistema vuelva, enviando lo guardado, o pausado porque estuvo días sin responder. */
export function webhookNotice(h: Health): WebhookNotice {
    if (h.status === 'paused') return h.paused_reason === 'failing' ? 'autoPaused' : null;
    if (h.holding) return 'holding';
    return (h.waiting ?? 0) > 0 ? 'sending' : null;
}

/** Los registros de entregas se guardan 30 días. */
const KEPT_DAYS = 30;

/**
 * Desde cuándo reenviar si la persona no lo cambia: el inicio de la falla o el último envío que sí llegó, y al menos las
 * últimas 24 horas. Como lo pide `<input type="datetime-local">`, en la hora de quien mira.
 */
export function replaySince(h: Pick<WebhookRow, 'failing_since' | 'last_success_at'>, now: Date = new Date()): string {
    const day = 24 * 60 * 60 * 1000;
    const from = [h.failing_since, h.last_success_at].map((at) => (at ? new Date(at).getTime() : NaN)).filter((ms) => !Number.isNaN(ms));
    const start = Math.max(now.getTime() - KEPT_DAYS * day, Math.min(now.getTime() - day, ...from));
    const local = new Date(start - new Date(start).getTimezoneOffset() * 60 * 1000);
    return local.toISOString().slice(0, 16);
}
