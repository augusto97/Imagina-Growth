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

/**
 * El problema de la guía que explica una entrega que falló (`guides.connections.webhooks.problems`, 0.81.0), por el código
 * que respondió el otro sistema. Sin código (no se pudo conectar o tardó), el de «tarda demasiado».
 */
export function webhookProblem(d: { status_code: number | null; error: string | null }): string {
    if (['url_not_public', 'dns_unresolved', 'invalid_url', 'https_required'].includes(d.error ?? '')) return 'url_not_public';
    const code = d.status_code ?? 0;
    if (code === 401 || code === 403) return 'http_401';
    if (code === 404 || code === 405 || code === 410) return 'http_404';
    if (code >= 300 && code < 400) return 'http_redirect';
    return code >= 400 && code < 500 ? 'http_4xx' : 'http_500';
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
