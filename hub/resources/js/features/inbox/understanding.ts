import { formatMoney } from '@/lib/format';
import type { ChatAttachment, ChatMessage, ContactPanelData, MediaProblem, MediaReason, MediaTranscript, MediaVision, NoReplyReason, SellInfo, SuggestionSource } from './types';

/*
 * Escucha, ve y cobra en la bandeja (0.16.0, modulos.md M11). Lógica pura con pruebas, sin React: qué se muestra de una
 * nota de voz y de una foto o un PDF (transcripción, lo que ve la IA, el comprobante sin verificar), cuándo se ofrece
 * volver a intentarlo, el estado de un enlace de pago, por qué la IA no respondió y qué se puede hacer, las fuentes de
 * una sugerencia y el carrito del encabezado. Los textos van en `inbox.understanding`, `inbox.sell` e `inbox.noReply`.
 */

/** Lo que el hub nunca volverá a intentar con el mismo archivo (`MediaUnderstanding::FINAL_REASONS`). */
export const FINAL_REASONS: readonly MediaReason[] = ['too_long', 'too_large', 'unsupported'];

/** Lo más que se escribe en una instrucción para la IA (lo mismo que valida el hub). */
export const INSTRUCTION_MAX = 500;

export type UnderstandingView =
    | { state: 'pending' }
    | { state: 'done'; text: string }
    | { state: 'failed'; reason: MediaReason; retry: boolean }
    | null;

/** Un motivo que se puede volver a intentar desde el chat: no los definitivos ni «apagado en la plataforma». */
export function canRetry(reason: MediaReason | undefined): boolean {
    return reason !== undefined && reason !== 'off' && !FINAL_REASONS.includes(reason);
}

/** La nota de voz: transcribiéndose, con su texto o sin transcribir con el motivo (y si se ofrece «Transcribir»). */
export function transcriptView(t: MediaTranscript | null | undefined): UnderstandingView {
    if (!t) return null;
    if (t.status === 'pending') return { state: 'pending' };
    if (t.status === 'done' && (t.text ?? '').trim() !== '') return { state: 'done', text: (t.text ?? '').trim() };
    const reason = t.reason ?? 'provider';
    return { state: 'failed', reason, retry: canRetry(reason) };
}

/** La foto o el PDF: mirándolo, lo que ve la IA o el motivo por el que no pudo. */
export function visionView(v: MediaVision | null | undefined): UnderstandingView {
    if (!v) return null;
    if (v.status === 'pending') return { state: 'pending' };
    if (v.status === 'done' && (v.description ?? '').trim() !== '') return { state: 'done', text: (v.description ?? '').trim() };
    const reason = v.reason ?? 'provider';
    return { state: 'failed', reason, retry: canRetry(reason) };
}

/**
 * Lo que tarda en guardarse un archivo que mandó el cliente antes de darlo por perdido sin motivo. El hub reintenta unos
 * 8 minutos y, si no puede, dice por qué (`problem`, 0.23.4); esto queda para cuando no llegó ni eso (un archivo de
 * antes de la 0.23.4 o un trabajo que se perdió).
 */
export const MEDIA_PENDING_MS = 12 * 60_000;

/** El archivo no se guardó y ya no se está guardando: tiene motivo o pasó `MEDIA_PENDING_MS` desde que llegó. */
export function attachmentLost(a: Pick<ChatAttachment, 'id' | 'ready' | 'problem'>, at: string | null, now: number): boolean {
    if (a.id === undefined || a.ready === true) return false;
    if (a.problem) return true;
    return at !== null && now - new Date(at).getTime() > MEDIA_PENDING_MS;
}

/** Si algún archivo del mensaje se perdió, lo que se iba a entender de él no sigue «en proceso» (la burbuja dice por qué). */
export function mediaLost(m: Pick<ChatMessage, 'attachments' | 'at'>, now: number): boolean {
    return m.attachments.some((a) => attachmentLost(a, m.at, now));
}

/** Los motivos de un archivo que no se pudo bajar que tienen texto propio (`inbox.attachment.problems`). */
export const MEDIA_PROBLEMS = [
    'not_ready', 'not_found', 'expired', 'locked', 'key_permission', 'key_invalid', 'login_page', 'unsafe_url', 'connection', 'http', 'empty', 'too_large', 'unsupported', 'crashed', 'download', 'unsafe',
] as const;

/** Lo que no sirve volver a intentar con el mismo archivo: pesa demasiado, no es un tipo que se guarde o WhatsApp ya no lo tiene. */
const FINAL_PROBLEMS = ['too_large', 'unsupported', 'expired', 'unsafe'];

/** Los motivos que nombran al servidor que respondió («whats.imagina.cloud respondió 403»), si se sabe cuál. */
const WITH_HOST = ['not_found', 'login_page', 'unsafe_url', 'connection', 'http'];

export interface ProblemText {
    /** La llave del texto en `inbox.attachment.problems`, con `_host` si nombra al servidor. */
    key: string;
    values: { status?: number; host?: string };
    retry: boolean;
}

/**
 * Por qué no se guardó un archivo, en palabras (0.23.4): la llave del texto con el código HTTP y el servidor, y si se
 * ofrece «Volver a intentar». Un código que la SPA no conoce se dice como «no se pudo bajar».
 */
export function problemText(problem: MediaProblem): ProblemText {
    const code = (MEDIA_PROBLEMS as readonly string[]).includes(problem.code) ? problem.code : 'download';
    const host = problem.host?.trim() || undefined;
    const named = host !== undefined && WITH_HOST.includes(code);
    const key = code === 'http' && problem.status === undefined ? 'download' : code;
    return { key: named && key !== 'download' ? `${key}_host` : key, values: { status: problem.status, host }, retry: !FINAL_PROBLEMS.includes(code) };
}

/** El archivo del mensaje que se vuelve a transcribir o a mirar (el primero que ya tiene id). */
export function retryTarget(m: Pick<ChatMessage, 'attachments'>): string | null {
    return m.attachments.find((a) => a.id !== undefined)?.id ?? null;
}

/** La duración de una nota de voz como «0:42». */
export function durationLabel(seconds: number | undefined): string | null {
    if (seconds === undefined || !Number.isFinite(seconds) || seconds <= 0) return null;
    const total = Math.round(seconds);
    return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, '0')}`;
}

/** Las primeras palabras de la transcripción para la línea plegada (hasta `max` caracteres, sin cortar una palabra). */
export function transcriptPreview(text: string, max = 90): string {
    const clean = text.replace(/\s+/g, ' ').trim();
    if (clean.length <= max) return clean;
    const cut = clean.slice(0, max);
    const space = cut.lastIndexOf(' ');
    return `${(space > max * 0.6 ? cut.slice(0, space) : cut).trimEnd()}…`;
}

export interface ReceiptChip {
    /** El monto en la moneda del comprobante (o del espacio de trabajo), o null si no se leyó. */
    amount: string | null;
    reference: string | null;
    bank: string | null;
}

/**
 * El chip de un comprobante: «Comprobante · $85.000 · sin verificar». El monto llega normalizado del hub («85000.00»); se
 * muestra con la moneda que se leyó o la del espacio de trabajo. Nunca dice que el pago está confirmado.
 */
export function receiptChip(v: MediaVision | null | undefined, fallbackCurrency: string, locale: string): ReceiptChip | null {
    if (!v || v.status !== 'done' || v.kind !== 'payment_receipt') return null;
    const r = v.receipt ?? {};
    const value = r.amount !== undefined ? Number(r.amount) : Number.NaN;
    const amount = Number.isFinite(value) && value > 0 ? formatMoney(value, (r.currency ?? fallbackCurrency).toUpperCase(), locale) : null;
    return { amount, reference: r.reference ?? null, bank: r.bank ?? null };
}

/** Los pasos de un enlace, para la barrita de la burbuja: enviado, abierto y pagado; una cotización (0.92.0), además, se acepta. */
export function sellSteps(sell: Pick<SellInfo, 'kind'>): readonly SellInfo['status'][] {
    return sell.kind === 'quote' ? ['sent', 'opened', 'accepted', 'paid'] : ['sent', 'opened', 'paid'];
}

/** En cuál va. */
export function sellStep(sell: SellInfo): number {
    return sellSteps(sell).indexOf(sell.status);
}

const NO_REPLY_FIX: Partial<Record<NoReplyReason, 'agent' | 'billing' | 'connections' | 'ai'>> = { no_balance: 'billing', own_budget: 'ai', ai_disabled: 'agent', blocked: 'agent', channel_off: 'connections' };

/**
 * Además de «Tomar el chat» (siempre), dónde se arregla que la IA no respondiera: el plan si se acabó el saldo de IA del
 * mes, el estudio del agente si está apagada o sus reglas la frenaron, Conexiones si el número está en pausa o desconectado
 * (0.75.0); null si no hay nada que cambiar.
 */
export function noReplyFix(reason: NoReplyReason): 'agent' | 'billing' | 'connections' | 'ai' | null {
    return NO_REPLY_FIX[reason] ?? null;
}

/** Cuántos minutos lleva esperando el cliente (para «hace 4 min»); 0 si la hora no se entiende. */
export function waitingMinutes(since: string, now: Date = new Date()): number {
    const at = new Date(since).getTime();
    if (!Number.isFinite(at)) return 0;
    return Math.max(0, Math.floor((now.getTime() - at) / 60_000));
}

/** «Según: Envíos, Garantía y 2 más»: hasta `max` títulos sin repetir. */
export function sourcesLine(sources: SuggestionSource[] | undefined, max = 2): { titles: string[]; more: number } | null {
    const titles = [...new Set((sources ?? []).map((s) => s.title.trim()).filter((s) => s !== ''))];
    if (titles.length === 0) return null;
    return { titles: titles.slice(0, max), more: Math.max(0, titles.length - max) };
}

/** Lo que queda para escribir en una instrucción para la IA; negativo si se pasó. */
export function instructionLeft(text: string): number {
    return INSTRUCTION_MAX - text.trim().length;
}

/** El carrito del encabezado del chat: solo si está activo o abandonado y tiene productos. */
export function headerCart(panel: ContactPanelData | undefined): ContactPanelData['cart'] {
    const cart = panel?.cart ?? null;
    if (!cart || cart.items_count <= 0 || !['active', 'abandoned'].includes(cart.status)) return null;
    return cart;
}

/** Los pedidos pendientes de pago a los que se les puede mandar el enlace de pago de la tienda. */
export function payableOrders(panel: ContactPanelData | undefined): ContactPanelData['orders'] {
    return (panel?.orders ?? []).filter((o) => o.can_pay === true);
}
