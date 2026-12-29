import type { TFunction } from 'i18next';
import { itemVisible, navContext } from '@/components/layout/nav';
import { conceptOf } from '@/features/payments/payments';
import { phraseText } from '@/features/says/phrase';
import { formatMoney, parseApiDate } from '@/lib/format';
import { dateTimeFormat, numberFormat } from '@/lib/intlCache';
import { recall, remember } from '@/lib/tabMemory';
import type { Workspace } from '@/api/types';
import { actionEventLine, reviewEventLine } from './aiReview';
import { approvalEventLine } from './approval';
import { chatFormLine } from './chatForms';
import { identityEventLine } from './chatIdentity';
import type {
    ConversationAccount,
    ChatEvent,
    ChatHistoryPage,
    ChatMessage,
    ConversationDetail,
    ConversationList,
    ConversationNote,
    ConversationStatus,
    ConversationSummary,
    InboxAccount,
    InboxChannel,
    InboxUpload,
    QuickReply,
    WebVisitor,
} from './types';

/* Lógica pura de la bandeja (probada con Vitest). */

/** El nombre de un canal dentro de una frase: «por correo», pero «por WhatsApp» (0.96.0). */
export function channelWord(t: TFunction, channel: string): string {
    const name = t(`inbox.channel.${channel}`, { defaultValue: channel });
    return channel === 'email' ? name.toLocaleLowerCase('es') : name;
}

/** Los canales de la bandeja en el orden de los filtros (el chat de la web desde la 0.21.0; el correo desde la 0.96.0). */
export const INBOX_CHANNELS: readonly InboxChannel[] = ['whatsapp', 'messenger', 'instagram', 'web', 'email'];

/** Tiempo que le queda a la ventana de 24 h, en milisegundos (0 si está cerrada). */
export function windowLeft(expiresAt: string | null, now: Date = new Date()): number {
    if (!expiresAt) return 0;
    return Math.max(0, new Date(expiresAt).getTime() - now.getTime());
}

/**
 * Qué se puede escribir en la conversación según el canal y la ventana (M11):
 * - `free`: texto libre, productos, cupones y sugerencia de la IA.
 * - `human`: Messenger e Instagram (desde la 0.69.9) entre 24 h y 7 días: solo una persona escribe (sin la sugerencia
 *   de la IA).
 * - `template`: WhatsApp fuera de la ventana: solo plantillas aprobadas.
 * - `none`: Messenger o Instagram pasados 7 días: nada hasta que el cliente vuelva a escribir.
 *
 * Un WhatsApp no oficial (Imagina Whats, Zender) no tiene ventana: siempre `free` (0.9.0). El chat de la web tampoco
 * (0.21.0), ni un correo (0.96.0): texto libre siempre, sin plantillas.
 */
export function composerMode(
    c: Pick<ConversationSummary, 'channel' | 'window_state' | 'window_expires_at'> & { no_window?: boolean },
    now: Date = new Date(),
): 'free' | 'human' | 'template' | 'none' {
    if (c.no_window || c.channel === 'web' || c.channel === 'email') return 'free';
    const state = c.window_state === 'open' && windowLeft(c.window_expires_at, now) <= 0 ? (c.channel === 'messenger' || c.channel === 'instagram' ? 'human_agent' : 'closed') : c.window_state;
    if (state === 'open') return 'free';
    if (state === 'human_agent') return 'human';
    return c.channel === 'whatsapp' ? 'template' : 'none';
}

/**
 * Por qué el número de este chat no deja enviar (0.75.0): `paused` y `off` cierran el editor (las notas internas siguen);
 * `reconnecting` sí deja escribir, y lo escrito sale solo cuando Meta termina de reconectarlo. `problem` (0.77.0) también deja
 * escribir: si ya lo arreglaron, ese mensaje lo prueba. Si Meta solo le prohibió iniciar conversaciones, cuenta únicamente
 * cuando toca escribir con una plantilla (`withTemplate`). Null: todo normal.
 */
export function accountBlock(account: Pick<ConversationAccount, 'status' | 'problem'> | null | undefined, withTemplate = false): 'paused' | 'reconnecting' | 'off' | 'problem' | null {
    const status = account?.status ?? 'active';
    if (status === 'active') return account?.problem && (!account.problem.templates_only || withTemplate) ? 'problem' : null;
    return status === 'paused' || status === 'reconnecting' ? status : 'off';
}

/** Dónde se arregla la conexión de un canal. */
export function connectionPath(workspaceId: string, channel: InboxChannel): string {
    return `/w/${workspaceId}/${channel === 'web' ? 'en-el-sitio' : `conexiones?tarjeta=${channel}`}`;
}

/** «23 h 05 min», «12 min», «menos de 1 min». */
export function formatLeft(ms: number): { hours: number; minutes: number } {
    const minutes = Math.floor(ms / 60_000);
    return { hours: Math.floor(minutes / 60), minutes: minutes % 60 };
}

/** Segundos a «2 min», «1 h 30 min», «45 s». */
export function formatDuration(seconds: number | null | undefined): string {
    if (seconds === null || seconds === undefined) return '—';
    if (seconds < 60) return `${seconds} s`;
    const minutes = Math.round(seconds / 60);
    if (minutes < 60) return `${minutes} min`;
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    if (h < 48) return m === 0 ? `${h} h` : `${h} h ${m} min`;
    return `${Math.round(h / 24)} d`;
}

/** Si el texto termina en `/atajo`, las respuestas rápidas que coinciden. */
export function quickReplyQuery(text: string): string | null {
    const match = /(^|\s)\/([a-z0-9_-]*)$/.exec(text);
    return match ? (match[2] ?? '') : null;
}

export function matchQuickReplies(replies: QuickReply[], query: string): QuickReply[] {
    const q = query.toLowerCase();
    return replies.filter((r) => r.shortcut.startsWith(q) || r.title.toLowerCase().includes(q));
}

const plain = (text: string) => text.normalize('NFD').replace(/\p{Mn}/gu, '').toLowerCase();

/** El buscador del rayo (0.78.0): cada palabra, en el atajo, el título o el texto, sin importar tildes ni mayúsculas. */
export function searchQuickReplies(replies: QuickReply[], query: string): QuickReply[] {
    const words = plain(query).split(/\s+/).filter((w) => w !== '' && w !== '/').map((w) => w.replace(/^\//, ''));
    if (words.length === 0) return replies;
    return replies.filter((r) => {
        const all = plain(`${r.shortcut} ${r.title} ${r.body}`);
        return words.every((w) => all.includes(w));
    });
}

/** Reemplaza el `/atajo` final por el cuerpo de la respuesta rápida. */
export function applyQuickReply(text: string, reply: QuickReply): string {
    return text.replace(/(^|\s)\/[a-z0-9_-]*$/, (_m, space: string) => `${space}${reply.body}`);
}

/** Etiquetas por chat, como mucho (el tope del hub). */
export const MAX_LABELS = 10;

export { labelChoices } from './labels';
export { clientIdFor, newClientId, settleAttempt } from '@/lib/attempts';

/** Para quién es lo que se escribe: el cliente, el equipo (nota interna) o la IA (instrucción). */
export type DraftMode = 'customer' | 'note' | 'ai';

export interface Draft {
    text: string;
    mode: DraftMode;
}

/*
 * Borradores del editor por conversación. En el celular, volver a la lista desmonta el chat: al regresar a la conversación
 * el texto sigue ahí, en el mismo modo (0.75.0): una nota interna a medias se abría como respuesta y podía salirle al cliente.
 * Desde la 0.84.0 también sobreviven a una recarga y a que venza la sesión: solo en esa pestaña y solo para quien los
 * escribió, porque pueden tener datos personales (`lib/tabMemory.ts`). Los 30 últimos.
 */
const DRAFTS = 'chat-drafts';
const MAX_DRAFTS = 30;

const savedDrafts = () => (recall(DRAFTS) ?? {}) as Partial<Record<string, Draft>>;

export function draftFor(conversationId: string): Draft {
    return savedDrafts()[conversationId] ?? { text: '', mode: 'customer' };
}

export function keepDraft(conversationId: string, text: string, mode: DraftMode): void {
    const { [conversationId]: old, ...others } = savedDrafts();
    if (text.trim() === '') {
        if (old) remember(DRAFTS, others);
    } else if (old?.text !== text || old.mode !== mode) {
        remember(DRAFTS, Object.fromEntries([...Object.entries(others), [conversationId, { text, mode }]].slice(-MAX_DRAFTS)));
    }
}

/** Clave de base64url a Uint8Array (llave pública VAPID para pushManager.subscribe). */
export function base64UrlToBytes(value: string): Uint8Array {
    const padded = (value + '='.repeat((4 - (value.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');
    const raw = atob(padded);
    return Uint8Array.from(raw, (c) => c.charCodeAt(0));
}

/** ¿Vende en línea? (tienda o tienda y servicios): solo entonces el chat ofrece productos, carritos y cupones. */
export function sellsOnline(workspace: Pick<Workspace, 'abilities' | 'modules' | 'capabilities' | 'connections' | 'upgrade_plans' | 'business_type' | 'vertical'>): boolean {
    return itemVisible({ audience: 'store' }, navContext({ ...workspace, abilities: [] }));
}

/** Las cuentas que hay que revisar (desconectadas o con error), para el aviso de arriba de la bandeja. */
export function accountsNeedingAttention(accounts: readonly InboxAccount[] | undefined): InboxAccount[] {
    return (accounts ?? []).filter((a) => a.status === 'disconnected' || a.status === 'error');
}

/** Iniciales para el avatar («Luisa Ortiz» → «LO»; sin nombre, «?»). */
export function initials(name: string | null | undefined): string {
    const words = (name ?? '').trim().split(/\s+/).filter((w) => w !== '');
    if (words.length === 0) return '?';
    const first = words[0]?.[0] ?? '';
    const last = words.length > 1 ? (words[words.length - 1]?.[0] ?? '') : '';
    return (first + last).toUpperCase();
}

/** Día de un mensaje en la zona del negocio (AAAA-MM-DD), para separar el chat por días. */
export function dayKey(iso: string | null, timeZone?: string): string {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    return dateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(d);
}

/** La hora de un mensaje en la zona del negocio («3:05 p. m.»), con el formateador reutilizado (0.42.0). */
export function chatTime(iso: string | null, locale: string, timeZone?: string): string {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    return dateTimeFormat(locale, { hour: 'numeric', minute: '2-digit', timeZone }).format(d);
}

/**
 * El día de un tramo del chat (0.84.0): «Hoy», «Ayer», «lunes» en la última semana y «21 de diciembre» antes (con el año si
 * es otro). Una fecha completa obliga a hacer la cuenta.
 */
export function chatDay(iso: string | null, locale: string, timeZone: string | undefined, now: Date, t: TFunction): string {
    const day = dayKey(iso, timeZone);
    if (iso === null || day === '') return '';
    const ago = (days: number) => dayKey(new Date(now.getTime() - days * 86_400_000).toISOString(), timeZone);
    if (day === ago(0)) return t('inbox.when.dayToday');
    if (day === ago(1)) return t('inbox.when.dayYesterday');
    const date = new Date(iso);
    if (day > ago(7) && day < ago(0)) return dateTimeFormat(locale, { weekday: 'long', timeZone }).format(date);
    const sameYear = day.slice(0, 4) === ago(0).slice(0, 4);
    return dateTimeFormat(locale, { day: 'numeric', month: 'long', ...(sameYear ? {} : { year: 'numeric' }), timeZone }).format(date);
}

/**
 * Un momento próximo con su día (0.79.0): «a las 2:17 p. m.» si es hoy, «mañana a las 2:17 p. m.» o «el jue 24 dic a las
 * 2:17 p. m.». Solo la hora confunde cuando ya pasó y es la de mañana.
 */
export function chatWhen(iso: string, locale: string, timeZone: string | undefined, now: Date, t: TFunction): string {
    const time = chatTime(iso, locale, timeZone);
    const day = dayKey(iso, timeZone);
    if (day === dayKey(now.toISOString(), timeZone)) return t('inbox.when.today', { time });
    if (day === dayKey(new Date(now.getTime() + 86_400_000).toISOString(), timeZone)) return t('inbox.when.tomorrow', { time });
    const date = dateTimeFormat(locale, { weekday: 'short', day: 'numeric', month: 'short', timeZone }).format(new Date(iso));
    return t('inbox.when.date', { date, time });
}

/**
 * Qué hace la IA en este chat, para la barra de arriba del chat (0.8.0):
 * - `handoff`: la IA lo pasó a una persona; `team`: tu equipo lo atiende y la IA está en pausa.
 * - `auto`: la IA responde; `assist`: te sugiere respuestas; `off`: no lo atiende; `agent_off`: el agente está apagado.
 * - `closed` (0.81.0): el chat está cerrado, nadie lo atiende hasta que el cliente vuelva a escribir.
 * - `other` (0.87.0): lo contesta otro asistente conectado al mismo número; la IA no responde (`OtherAssistantNotice`).
 */
export type AiChatState = 'handoff' | 'team' | 'auto' | 'assist' | 'off' | 'agent_off' | 'closed' | 'other';

export function aiChatState(c: Pick<ConversationSummary, 'ai_mode' | 'ai_hold' | 'other_assistant'> & { status?: ConversationStatus }, agentOn: boolean): AiChatState {
    if (c.status === 'closed') return 'closed';
    if (c.other_assistant) return 'other';
    if (c.ai_hold === 'handoff') return 'handoff';
    if (c.ai_hold === 'team') return 'team';
    if (!agentOn) return 'agent_off';
    if (c.ai_mode === 'auto') return 'auto';
    if (c.ai_mode === 'assist') return 'assist';
    return 'off';
}

/** Otro asistente tiene este chat en Meta (0.87.0) y sigue abierto: ni la IA ni las automatizaciones lo contestan. */
export function heldByOther(c: Pick<ConversationSummary, 'other_assistant' | 'status'>): boolean {
    return Boolean(c.other_assistant) && c.status !== 'closed';
}

/**
 * La IA pasó el chat por una falla suya (0.24.1) y sigue respondiendo mientras nadie del equipo escribe o lo toma: el
 * traspaso con la IA todavía en automático.
 */
export function aiKeepsAfterHandoff(c: Pick<ConversationSummary, 'ai_mode' | 'ai_hold'>): boolean {
    return c.ai_hold === 'handoff' && c.ai_mode === 'auto';
}

/** Motivos del traspaso que tienen texto propio (los demás se leen como «necesita a una persona»). */
const HANDOFF_REASONS = [
    'asked_for_person',
    'upset',
    'ready_to_buy',
    'booked',
    'needs_person',
    'sensitive',
    'keyword',
    'manual',
    'unverified_numbers',
    // 0.24.1: la IA no pudo escribir una respuesta o el modelo no quiso responder (sigue atendiendo mientras tanto).
    'empty_reply',
    'refusal',
    'ai_unavailable',
    // 0.77.0: se cortó a mitad y los reintentos tampoco salieron.
    'ai_failed',
    'window_closed',
    'rate_limit',
    // 0.96.0: en el correo, del otro lado parece contestar un programa.
    'mail_loop',
    // 0.96.2: en el chat, del otro lado contesta otra IA o un bot.
    'bot_loop',
    'qualified_owner',
    'qualified_seller',
    'intent:complaint',
    // 0.22.0: venció la revisión de una persona o falló una acción propia.
    'review_timeout',
    'action_failed',
    // 0.87.0: intentó varias veces darle órdenes a la IA.
    'manipulation',
    // 0.87.0: nadie contestó lo que preguntó la IA, contestaron y ella no pudo dárselo al cliente, o quedó de avisarle algo y le toca a una persona.
    'no_team_answer',
    'answer_not_sent',
    'promise_pending',
    // 0.90.0: en el chat de la web comprobó quién es y la IA no pudo contestarle lo que había preguntado.
    'identity_answer',
] as const;

/** La clave del motivo de un traspaso (`intent:complaint` → `complaint`; uno desconocido → `other`). */
export function handoffReasonKey(reason: string | null | undefined): string {
    if (!reason) return 'other';
    if (!(HANDOFF_REASONS as readonly string[]).includes(reason)) return 'other';
    return reason.replace('intent:', '');
}

/**
 * Una línea de la historia del chat (0.8.0), como clave de traducción y sus valores: quién tomó el chat, cuándo la IA lo
 * pasó a una persona o se pausó, cuándo se cerró. null: no se muestra.
 */
/** Las caras de la calificación del chat de la web, de 1 a 5 (las mismas del navegador, `tracker/widgets/chat.ts`). */
export const RATING_FACES = ['😞', '😕', '😐', '🙂', '😍'] as const;

/** Los estados de cada pedido desde el chat que tienen su línea en la historia (0.48.0). */
const ORDER_ACTION_LINES: Record<string, readonly string[]> = {
    cancel: ['asked', 'declined', 'expired', 'withdrawn', 'done', 'failed'],
    address: ['asked', 'declined', 'expired', 'withdrawn', 'done', 'failed'],
    prepay: ['asked', 'declined', 'expired', 'withdrawn', 'link_sent', 'paid', 'reverted', 'failed'],
};

/** La línea de un pedido desde el chat: «Ana le preguntó al cliente si cancela el pedido #1234», «El cliente pagó…». */
export function orderActionLine(e: Pick<ChatEvent, 'actor' | 'data'>, who: string): { key: string; values: Record<string, string> } | null {
    const kind = e.data.kind ?? '';
    const status = e.data.status ?? '';
    if (!(ORDER_ACTION_LINES[kind] ?? []).includes(status)) return null;
    const values = { number: e.data.number ?? '', name: who };
    if (status === 'asked' && e.actor.kind === 'ai') return { key: `inbox.timeline.order.${kind}.askedAi`, values };
    if ((status === 'asked' || status === 'withdrawn') && e.actor.kind === 'user' && who !== '') return { key: `inbox.timeline.order.${kind}.${status}By`, values };
    return { key: `inbox.timeline.order.${kind}.${status}`, values };
}

/** «El cliente pagó $150.000 por Diseño del logo con Mercado Pago (PSE)»; el anticipo se dice así. */
export function paymentLinkLine(e: Pick<ChatEvent, 'data'>): { key: string; values: Record<string, string> } | null {
    if (!['paid', 'refunded', 'short'].includes(e.data.status ?? '') || !e.data.amount) return null;
    const amount = formatMoney(e.data.amount, e.data.currency ?? 'COP');
    const concept = conceptOf(e.data.kind, e.data.concept ?? '');
    // Pagó una parte (0.81.0): no cuenta como pagado hasta que llegue lo que falta.
    if (e.data.status === 'short') {
        return { key: 'inbox.timeline.charge.short', values: { amount, expected: formatMoney(e.data.expected ?? '0', e.data.currency ?? 'COP'), concept: e.data.concept ?? '', provider: e.data.provider ?? '' } };
    }
    // Devuelto, anulado o con contracargo (0.69.9): la venta se cae. Con `left` (0.84.0) devolvieron solo una parte y el resto sigue contando.
    if (e.data.status === 'refunded') {
        const values = { amount, concept: e.data.concept ?? '', provider: e.data.provider ?? '' };
        return e.data.left ? { key: 'inbox.timeline.charge.refundedPart', values: { ...values, left: formatMoney(e.data.left, e.data.currency ?? 'COP') } } : { key: 'inbox.timeline.charge.refunded', values };
    }
    const kind = e.data.kind === 'deposit' || e.data.kind === 'balance' ? e.data.kind : 'paid';
    const key = `inbox.timeline.charge.${kind}${e.data.method ? 'With' : ''}`;
    return { key, values: { amount, concept, provider: e.data.provider ?? '', method: e.data.method ?? '' } };
}

/** Un pago que avisó el banco (0.96.0): quién dijo de qué es, si se confirmó solo o si lo soltaron. */
export function bankPaymentLine(e: Pick<ChatEvent, 'data'>, who: string): { key: string; values: Record<string, string> } | null {
    const status = e.data.status ?? '';
    if (!['paid', 'part', 'already', 'noted', 'undone'].includes(status) || !e.data.amount) return null;
    const values = { name: who, amount: formatMoney(e.data.amount, e.data.currency ?? 'COP'), concept: e.data.concept ?? '' };
    return { key: `bankNotices.timeline.${status === 'paid' && who === '' ? 'paidAuto' : status}`, values };
}

const TASK_TEAM_ENDS = ['team_stopped', 'team_wrote', 'taken'];
const TASK_ENDS = ['booked', 'held', 'answered', 'asked_person', 'upset', 'not_now', 'other_topic', 'not_understood', 'chat_closed', 'opt_out', 'merged', 'no_answer', 'too_long', 'send_failed', 'channel_down', 'other_assistant'];

/** Las acciones dentro del chat (0.79.0): quién inició una (y cuál) y cómo terminó. */
function chatTaskLine(e: ChatEvent): { key: string; values: Record<string, string> } {
    const name = e.actor.name ?? '';
    const { status, reason = '' } = e.data;
    if (status === 'running') {
        if (name === '') return { key: 'inbox.timeline.task.started.team', values: {} };
        const kind = e.data.kind === 'questions' ? 'questions' : 'booking';
        const what = e.data.name ?? '';
        return { key: `inbox.timeline.task.started.${what === '' ? kind : `${kind}Of`}`, values: { name, what } };
    }
    if (TASK_TEAM_ENDS.includes(reason)) return { key: `inbox.timeline.task.ended.${name === '' ? 'team' : reason}`, values: { name } };
    return { key: `inbox.timeline.task.ended.${TASK_ENDS.includes(reason) ? reason : 'other'}`, values: {} };
}

/** «Si el cliente dice…» (0.93.0): la idea del negocio que mandó el chat a esta persona o a este equipo. */
function saidLine(text: string, says: string, to: Record<string, string>): { key: string; values: Record<string, string> } {
    const [key, values] = phraseText(text, says);
    return { key, values: { ...to, ...values } };
}

/** «La automatización «Nadie contesta» puso las etiquetas: Demorado; y quitó: VIP» (0.93.0). */
function flowLabels(e: ChatEvent, name: string): { key: string; values: Record<string, string> } | null {
    const { labels: added = '', labels_removed: removed = '' } = e.data;
    if (added === '' && removed === '') return null;
    return { key: `inbox.timeline.${added === '' ? 'flowUnlabeled' : removed === '' ? 'flowLabeled' : 'flowRelabeled'}`, values: { name, added, removed } };
}

export function eventLine(e: ChatEvent): { key: string; values: Record<string, string> } | null {
    const who = e.actor.kind === 'phone' ? 'phone' : (e.actor.name ?? '');
    switch (e.kind) {
        case 'handoff':
            return e.actor.kind === 'ai'
                ? {
                      key: !e.data.ai_keeps ? 'inbox.timeline.handoffAi' : e.data.reason === 'ai_unavailable' ? 'inbox.timeline.handoffAiOutage' : 'inbox.timeline.handoffAiKeeps',
                      values: { reason: handoffReasonKey(e.data.reason) },
                  }
                : { key: 'inbox.timeline.handoffUser', values: { name: who } };
        case 'ai_mode':
            if (e.data.reason === 'team') return { key: e.actor.kind === 'phone' ? 'inbox.timeline.pausedPhone' : 'inbox.timeline.paused', values: { name: e.actor.name ?? '' } };
            if (e.data.reason === 'resumed') return { key: 'inbox.timeline.resumed', values: {} };
            if (e.actor.kind !== 'user') return null;
            return { key: `inbox.timeline.mode_${e.data.mode === 'auto' || e.data.mode === 'assist' ? e.data.mode : 'off'}`, values: { name: who } };
        case 'assigned':
            if (!e.data.user) return null;
            if (e.actor.kind === 'user' && e.actor.name === e.data.user) return { key: 'inbox.timeline.took', values: { name: e.data.user } };
            if (e.data.says) return saidLine('inbox.timeline.saidTo', e.data.says, { name: e.data.user });
            // Se lo pasó una automatización (0.93.0): cuál fue dice más que por qué turno le tocó.
            if (e.actor.flow) return { key: 'inbox.timeline.flowAssigned', values: { name: who, user: e.data.user } };
            // Reparto (0.39.0): por qué le llegó.
            if (e.data.via === 'team' && e.data.team) return { key: 'inbox.timeline.assignedTeam', values: { name: e.data.user, team: e.data.team } };
            if (e.data.via === 'rule' || e.data.via === 'sticky' || e.data.via === 'turns' || e.data.via === 'least_busy' || e.data.via === 'late') {
                return { key: `inbox.timeline.assignedVia.${e.data.via}`, values: { name: e.data.user } };
            }
            // «Ahora» (0.88.0): alguien repartió los chats de otra persona o los que nadie tenía.
            if (e.data.via === 'shared') return { key: 'inboxNow.event.shared', values: { name: e.data.user } };
            return { key: 'inbox.timeline.assigned', values: { name: e.data.user } };
        case 'team':
            if (!e.data.team) return { key: 'inbox.timeline.teamLeft', values: {} };
            if (e.data.says) return saidLine('inbox.timeline.saidToTeam', e.data.says, { team: e.data.team });
            return e.actor.kind === 'user' && e.actor.name
                ? { key: 'inbox.timeline.teamPassed', values: { name: e.actor.name, team: e.data.team } }
                : { key: 'inbox.timeline.teamRouted', values: { team: e.data.team } };
        case 'unassigned':
            return { key: 'inbox.timeline.unassigned', values: {} };
        case 'team_notified':
            return { key: `inbox.timeline.notified_${e.data.what === 'sale' || e.data.what === 'order_details' || e.data.what === 'callback' ? e.data.what : 'other'}`, values: {} };
        case 'status':
            // 0.88.0: con cómo terminó, si se dijo.
            if (e.data.to === 'closed' && e.data.result) {
                const why = (e.data.reason ?? '').trim();
                if (e.actor.kind === 'ai') return { key: why !== '' ? 'closeChat.history.aiWhy' : 'closeChat.history.ai', values: { result: e.data.result, why } };
                return { key: why === 'idle' ? 'closeChat.history.idle' : 'closeChat.history.closed', values: { name: who, result: e.data.result } };
            }
            if (e.data.to === 'closed' && e.actor.kind === 'ai') {
                // 0.24.0: la IA cierra el chat cuando cumplió su objetivo, con el motivo en sus palabras.
                const why = (e.data.reason ?? '').trim();
                return why !== '' ? { key: 'inbox.timeline.closedAiWhy', values: { why } } : { key: 'inbox.timeline.closedAi', values: {} };
            }
            // 0.47.0: el cierre por inactividad (`CloseIdleChats`): el cliente no respondió después del recordatorio.
            if (e.data.to === 'closed' && e.data.reason === 'idle') return { key: 'inbox.timeline.closedIdle', values: {} };
            // 0.80.0: bloquear también cierra el chat; la línea de «bloqueó» ya lo dice.
            if (e.data.to === 'closed' && e.data.reason === 'blocked') return null;
            // Lo mismo con «No es un chat» (0.96.0).
            if (e.data.to === 'closed' && e.data.reason === 'not_chat') return null;
            if (e.data.to === 'closed') return { key: 'inbox.timeline.closed', values: { name: who } };
            // Pospuesto (0.88.0): con la hora a la que vuelve.
            if (e.data.to === 'pending' && e.data.until) return { key: 'inboxBulk.event.snoozed', values: { name: who, when: e.data.until } };
            if (e.data.to === 'pending') return { key: 'inbox.timeline.pending', values: { name: who } };
            // 0.81.0: el recordatorio de alguien del equipo lo devolvió a «Abiertas».
            if (e.data.to === 'open' && e.data.reason === 'reminder') return { key: 'inbox.timeline.reopenedReminder', values: {} };
            // 0.84.0: sin esto, cerrar, «Deshacer» y cerrar otra vez decía «cerró el chat» dos veces seguidas.
            if (e.data.to === 'open' && e.actor.kind === 'user' && e.data.from) {
                return { key: e.data.from === 'closed' ? 'inbox.timeline.reopened' : 'inbox.timeline.backToOpen', values: { name: who } };
            }
            return null;
        // 0.88.0: alguien cambió cómo terminó un chat cerrado, o le quitó el resultado.
        case 'outcome':
            return e.data.result ? { key: 'closeChat.history.changed', values: { name: who, result: e.data.result } } : { key: 'closeChat.history.cleared', values: { name: who } };
        // Ordenar el chat (0.24.0): solo llegan las de la IA y, desde la 0.93.0, las de una automatización.
        case 'label':
            if (e.actor.kind === 'user') return flowLabels(e, who);
            return e.data.labels ? { key: 'inbox.timeline.aiLabels', values: { list: e.data.labels } } : null;
        case 'contact_field':
            return e.data.fields ? { key: 'inbox.timeline.aiFields', values: { list: e.data.fields } } : null;
        // Chat de la web (0.26.0): la calificación del visitante, con la cara que eligió.
        case 'optin_asked':
            // 0.32.0, K12: alguien del equipo pidió permiso de promociones y la respuesta de la persona.
            return { key: 'inbox.timeline.optinAsked', values: { name: who } };
        case 'optin_answered':
            return { key: e.data.answer === 'yes' ? 'inbox.timeline.optinYes' : 'inbox.timeline.optinNo', values: {} };
        case 'visitor_rating': {
            const score = e.data.score;
            if (typeof score !== 'number' || score < 1 || score > 5) return null;
            // 0.47.0: también la encuesta de WhatsApp, Messenger e Instagram; con quién atendió si fue una persona.
            const values = { score: String(score), face: RATING_FACES[score - 1] ?? '' };
            return e.data.user ? { key: 'inbox.timeline.visitorRatingFor', values: { ...values, name: e.data.user } } : { key: 'inbox.timeline.visitorRating', values };
        }
        // Atención medible (0.47.0): la espera pasó el tiempo máximo (y a quién estaba asignado) y salió la encuesta.
        case 'response_late': {
            const minutes = e.data.minutes ?? 0;
            if (minutes <= 0) return null;
            // El de un correo son horas (0.96.0).
            const time = minutes % 60 === 0 ? `${minutes / 60} h` : `${minutes} min`;
            return e.data.user ? { key: 'inbox.timeline.responseLateFor', values: { time, name: e.data.user } } : { key: 'inbox.timeline.responseLate', values: { time } };
        }
        case 'rating_asked':
            return { key: 'inbox.timeline.ratingAsked', values: {} };
        // Pedidos desde el chat (0.48.0): quién le preguntó al cliente y cómo terminó.
        case 'order_action':
            return orderActionLine(e, who);
        // Cobros (0.51.0): el cliente pagó el enlace de Mercado Pago o Wompi.
        case 'payment_link':
            return paymentLinkLine(e);
        // Formularios de WhatsApp (0.52.0): quién lo mandó o en qué quedó la respuesta.
        case 'chat_form':
            return chatFormLine(e);
        // Acciones dentro del chat (0.79.0): quién la inició y cómo terminó.
        case 'chat_task':
            return chatTaskLine(e);
        // Bloquear a quien molesta (0.80.0).
        case 'blocked':
        case 'unblocked':
            return { key: `inbox.timeline.${e.kind}`, values: { name: who } };
        // Otro asistente en el número (0.87.0): se quedó con el chat, volvió a llegar aquí o nos lo pasó.
        case 'other_assistant':
            return e.data.state === 'taken' || e.data.state === 'returned' || e.data.state === 'passed' ? { key: `otherAssistant.timeline.${e.data.state}`, values: {} } : null;
        // Comprobar quién es en el chat de la web (0.90.0).
        case 'identity_check':
            return identityEventLine(e);
        // Lo de «Otros correos» (0.96.0): quién lo trajo, quién dijo que no es un chat o que llegaron demasiados.
        case 'other_mail':
            return e.data.state === 'in' || e.data.state === 'out' || e.data.state === 'held' ? { key: `otherMail.event.${e.data.state}`, values: { name: who, limit: String(e.data.limit ?? '') } } : null;
        // Seguimiento automático (0.73.0): cuál salió (y por dónde, si no fue por este chat) y quién lo detuvo.
        case 'follow_up':
            return {
                key: e.data.channel ? 'inbox.timeline.followUpVia' : 'inbox.timeline.followUp',
                values: { n: String(e.data.step ?? 1), total: String(e.data.total ?? 1), channel: e.data.channel ?? '' },
            };
        case 'follow_up_off':
            if (e.actor.kind === 'user') return { key: 'inbox.timeline.followUpOff', values: { name: who } };
            return { key: e.data.reason === 'finished' ? 'inbox.timeline.followUpFinished' : 'inbox.timeline.followUpStopped', values: {} };
        // Saber cuándo parar (0.96.2): la IA leyó el mensaje y no lo contestó. Sin la IA (0.96.3), un «gracias» no pone a nadie a esperar.
        case 'ai_quiet':
            if (e.data.reason === 'settled') return { key: 'inbox.timeline.aiQuietSettled', values: {} };
            return { key: e.data.reason === 'auto_message' ? 'inbox.timeline.aiQuietAuto' : 'inbox.timeline.aiQuiet', values: {} };
        case 'follow_up_on':
            return { key: 'inbox.timeline.followUpOn', values: { name: who } };
        // Confirmar pago (0.32.0, C4): quién lo dio por pagado y de qué pedido.
        case 'payment_confirmed':
            if (!e.data.number) return null;
            if (e.data.bank) return { key: `bankNotices.timeline.order${who === '' ? 'Auto' : ''}`, values: { name: who, number: e.data.number } };
            return { key: 'inbox.timeline.paymentConfirmed', values: { name: who, number: e.data.number } };
        // Un pago que avisó el banco (0.96.0): de qué es, o que se soltó.
        case 'bank_payment':
            return bankPaymentLine(e, who);
        // «Enviar más tarde» (0.32.0, C7): quién lo programó y para cuándo (`EventLine` pone la fecha en la hora del negocio).
        case 'scheduled':
            return e.data.send_at ? { key: 'inbox.timeline.scheduled', values: { name: who, when: e.data.send_at } } : null;
        case 'scheduled_failed':
            return { key: 'inbox.timeline.scheduledFailed', values: {} };
        // No salió porque el cliente escribió antes y así se había pedido (0.84.0); `user` es quien lo programó.
        case 'scheduled_cancelled':
            return e.data.user ? { key: 'inbox.timeline.scheduledCancelled', values: { name: e.data.user } } : { key: 'inbox.timeline.scheduledCancelledPlain', values: {} };
        // Acciones propias y revisor (0.22.0, aiReview.ts).
        case 'action':
            return actionEventLine(e);
        case 'review_requested':
            return reviewEventLine(e);
        // Varios agentes (0.23.0): los valores son claves; `EventLine` pone los nombres con `agentNames`.
        case 'agent_routed':
        case 'agent_transferred':
        case 'agent_changed':
            return agentEventLine(e);
        // Comentarios al chat (0.32.0, C12): la palabra que comentó y la red; el mensaje privado va como burbuja.
        case 'comment_reply':
            return e.data.keyword ? { key: 'inbox.timeline.commentReply', values: { keyword: e.data.keyword, network: e.data.network === 'instagram' ? 'Instagram' : 'Facebook' } } : null;
        // Llamadas de WhatsApp (0.35.0): «Llamada de 4 min · la atendió Ana» o «Llamada perdida» con el motivo.
        case 'call':
            return callEventLine(e);
        // «¿Te podemos llamar?» (0.36.0): el pedido, la respuesta del cliente y el permiso que quitó Meta.
        case 'call_permission':
            return callPermissionLine(e, who);
        // El agente por etapa (0.46.0): la IA pasó el lead a otra etapa del embudo, con el porqué.
        case 'lead_stage':
            if (!e.data.stage) return null;
            return (e.data.reason ?? '').trim() !== ''
                ? { key: 'inbox.timeline.leadStageAi', values: { stage: e.data.stage, reason: (e.data.reason ?? '').trim() } }
                : { key: 'inbox.timeline.leadStageAiNoReason', values: { stage: e.data.stage } };
        // La IA le pregunta al equipo (0.87.0) o le pide permiso para hacer algo (0.90.0, approval.ts). Sin el texto (se borró por
        // antiguo) la historia sigue diciendo qué pasó.
        case 'team_question':
            if (e.data.kind === 'approval') return approvalEventLine(e, who);
            return e.data.question ? { key: 'inbox.timeline.asked', values: { question: e.data.question } } : { key: 'inbox.timeline.askedPlain', values: {} };
        case 'team_answered':
            if (e.data.kind === 'approval') return approvalEventLine(e, who);
            return { key: `inbox.timeline.askedAnswer${who === '' ? 'Team' : ''}${e.data.reply ? '' : 'Plain'}`, values: { name: who, reply: e.data.reply ?? '' } };
        case 'team_question_withdrawn':
            return approvalEventLine(e, who);
        case 'team_question_expired':
            if (e.data.kind === 'approval') return approvalEventLine(e, who);
            return e.data.question ? { key: 'inbox.timeline.askedExpired', values: { question: e.data.question } } : { key: 'inbox.timeline.askedExpiredPlain', values: {} };
        // «Te confirmo y vuelvo» (0.87.0): de qué pedido quedó de avisarle y qué espera.
        case 'order_check': {
            const what = e.data.waiting_for === 'shipment' || e.data.waiting_for === 'payment' ? e.data.waiting_for : 'status';
            return e.data.number ? { key: `inbox.timeline.orderCheck.${what}`, values: { number: e.data.number } } : null;
        }
        // Tableros (0.43.0): quién movió a la persona de columna desde el chat, o la quitó del tablero.
        case 'board':
            if (!e.data.board) return null;
            if (e.data.removed) return { key: 'inbox.timeline.boardRemoved', values: { name: who, board: e.data.board } };
            return e.data.column ? { key: 'inbox.timeline.boardMoved', values: { name: who, board: e.data.board, column: e.data.column } } : null;
        default:
            return null;
    }
}

/** Los motivos de una llamada perdida que se dicen en la historia del chat (los demás, solo «Llamada perdida»). */
const MISSED_REASONS = ['out_of_hours', 'no_one_available', 'timeout', 'blocked'];

/** La duración de una llamada en palabras cortas: «45 s», «4 min», «1 h 5 min». */
export function callDurationWords(seconds: number): string {
    const s = Math.max(0, Math.round(seconds));
    if (s < 60) return `${s} s`;
    const minutes = Math.round(s / 60);
    if (minutes < 60) return `${minutes} min`;
    const h = Math.floor(minutes / 60);
    const m = minutes % 60;
    return m === 0 ? `${h} h` : `${h} h ${m} min`;
}

function callEventLine(e: ChatEvent): { key: string; values: Record<string, string> } | null {
    const name = e.data.user ?? '';
    // Las que hace el negocio (0.36.0): «Llamada de 4 min · la hizo Ana», «No contestó», «No aceptó la llamada».
    if (e.data.direction === 'out') {
        switch (e.data.call_status) {
            case 'completed':
            case 'answered': {
                const time = callDurationWords(e.data.seconds ?? 0);
                return name !== '' ? { key: 'inbox.timeline.callOutCompleted', values: { time, name } } : { key: 'inbox.timeline.callCompletedNoName', values: { time } };
            }
            case 'rejected':
                return { key: 'inbox.timeline.callOutRejected', values: {} };
            case 'missed':
                return name !== '' ? { key: 'inbox.timeline.callOutMissed', values: { name } } : { key: 'inbox.timeline.callOutMissedNoName', values: {} };
            case 'failed':
                return { key: 'inbox.timeline.callFailed', values: {} };
            default:
                return null;
        }
    }
    switch (e.data.call_status) {
        case 'completed':
        case 'answered': {
            const time = callDurationWords(e.data.seconds ?? 0);
            return name !== '' ? { key: 'inbox.timeline.callCompleted', values: { time, name } } : { key: 'inbox.timeline.callCompletedNoName', values: { time } };
        }
        case 'rejected':
            return name !== '' ? { key: 'inbox.timeline.callRejected', values: { name } } : { key: 'inbox.timeline.callMissed', values: {} };
        case 'missed':
            return MISSED_REASONS.includes(e.data.reason ?? '') ? { key: `inbox.timeline.callMissed_${e.data.reason}`, values: {} } : { key: 'inbox.timeline.callMissed', values: {} };
        case 'failed':
            return { key: 'inbox.timeline.callFailed', values: {} };
        default:
            return null;
    }
}

/** El permiso para llamar en la historia del chat (0.36.0): pedido, dado (hasta cuándo o permanente), negado o quitado. */
export function callPermissionLine(e: ChatEvent, who = e.actor.name ?? ''): { key: string; values: Record<string, string> } | null {
    switch (e.data.state) {
        case 'requested':
            return who !== '' && who !== 'phone' ? { key: 'inbox.timeline.callPermissionRequested', values: { name: who } } : { key: 'inbox.timeline.callPermissionRequestedNoName', values: {} };
        case 'granted':
            if (e.data.permission === 'permanent') return { key: 'inbox.timeline.callPermissionPermanent', values: {} };
            return e.data.until ? { key: 'inbox.timeline.callPermissionUntil', values: { when: e.data.until } } : { key: 'inbox.timeline.callPermissionGranted', values: {} };
        case 'denied':
            return { key: 'inbox.timeline.callPermissionDenied', values: {} };
        case 'revoked':
            return e.data.reason === 'unanswered' ? { key: 'inbox.timeline.callPermissionUnanswered', values: {} } : { key: 'inbox.timeline.callPermissionRevoked', values: {} };
        default:
            return null;
    }
}

/**
 * Las líneas de los agentes en el chat (0.23.0): a quién le tocó por las reglas, el traspaso entre agentes con su motivo
 * (`why`, texto de la IA) y el cambio a mano. `to` y `from` son claves (`main` = el principal).
 */
function agentEventLine(e: ChatEvent): { key: string; values: Record<string, string> } | null {
    const to = e.data.to ?? '';
    if (to === '') return null;
    const from = e.data.from ?? 'main';
    if (e.kind === 'agent_routed') {
        return typeof e.data.rule === 'number'
            ? { key: 'inbox.timeline.agentRoutedRule', values: { to, rule: String(e.data.rule + 1) } }
            : { key: 'inbox.timeline.agentRouted', values: { to } };
    }
    if (e.kind === 'agent_transferred') {
        const why = (e.data.reason ?? '').trim();
        return why !== '' ? { key: 'inbox.timeline.agentTransferredWhy', values: { from, to, why } } : { key: 'inbox.timeline.agentTransferred', values: { from, to } };
    }
    return { key: 'inbox.timeline.agentChanged', values: { from, to, name: e.actor.name ?? '' } };
}

export type TimelineItem =
    | { type: 'message'; at: string; message: ChatMessage }
    | { type: 'event'; at: string; event: ChatEvent }
    | { type: 'note'; at: string; note: ConversationNote };

/** Lo que todavía no sale. */
const ON_ITS_WAY: ReadonlySet<string> = new Set(['queued', 'sending']);

/**
 * A qué hora se ve cada mensaje: la suya, salvo en dos casos (0.85.0). Lo que sigue en la fila tiene la hora en que se escribió y
 * lo que ya salió, la de salida, unos segundos más tarde: va después de lo que tenía antes, no encima. Y los mensajes de un mismo
 * envío (un texto largo, varias fotos) van seguidos, también si uno falló.
 */
function shownAt(messages: readonly ChatMessage[]): string[] {
    const sends = new Map<string, number>();
    let latest = 0;
    return messages.map((m) => {
        const own = m.at ? new Date(m.at).getTime() : 0;
        const send = m.client_id?.replace(/:\d+$/, '') ?? null;
        const time = Math.max(own, ON_ITS_WAY.has(m.status) ? latest : 0, send !== null ? (sends.get(send) ?? 0) : 0);
        if (send !== null) sends.set(send, time);
        latest = Math.max(latest, time);
        return time > own ? new Date(time).toISOString() : (m.at ?? '');
    });
}

/**
 * Los mensajes, la historia del chat y las notas internas (0.9.0: en su lugar, entre los mensajes) en orden. Con mensajes
 * más viejos sin cargar, los eventos y las notas anteriores al primer mensaje cargado no se muestran (quedarían fuera de
 * lugar).
 */
export function timeline(
    messages: readonly ChatMessage[],
    events: readonly ChatEvent[] | undefined,
    hasMore = false,
    notes: readonly ConversationNote[] = [],
): TimelineItem[] {
    const first = messages[0]?.at ?? null;
    const before = (at: string) => hasMore && first !== null && new Date(at).getTime() < new Date(first).getTime();
    const at = shownAt(messages);
    const items: TimelineItem[] = messages.map((m, i) => ({ type: 'message', at: at[i] ?? '', message: m }));
    for (const e of events ?? []) {
        if (before(e.at)) continue;
        if (eventLine(e) === null) continue;
        items.push({ type: 'event', at: e.at, event: e });
    }
    for (const n of notes) {
        if (!n.at || before(n.at)) continue;
        items.push({ type: 'note', at: n.at, note: n });
    }
    return items
        .map((item, index) => ({ item, index, time: item.at ? new Date(item.at).getTime() : 0 }))
        .sort((a, b) => a.time - b.time || a.index - b.index)
        .map((x) => x.item);
}

/** Cuántos mensajes del cliente llegaron después de ese momento: lo nuevo mientras se leía más arriba (0.84.0). */
export function arrivedAfter(messages: readonly Pick<ChatMessage, 'direction' | 'at'>[], since: string): number {
    const from = since === '' ? Number.NaN : new Date(since).getTime();
    if (Number.isNaN(from)) return 0;
    return messages.filter((m) => m.direction === 'in' && m.at !== null && new Date(m.at).getTime() > from).length;
}

/** Minutos que lleva el cliente esperando a una persona, o null. Quién espera lo dice el hub, con la regla de «Esperan» y de «Ahora» (`WaitingChats`, 0.88.0). */
export function waitingMinutes(c: Pick<ConversationSummary, 'waiting_since'>, now: Date = new Date()): number | null {
    if (!c.waiting_since) return null;
    return Math.max(0, Math.floor((now.getTime() - new Date(c.waiting_since).getTime()) / 60_000));
}

/* ---- Archivos del chat (0.9.0) ---- */

/** Tipos de archivo que se pueden enviar, por tipo de mensaje (los mismos que acepta el hub, `InboxMedia::SENDABLE`). */
export const SENDABLE_MIME: Record<InboxUpload['kind'], readonly string[]> = {
    image: ['image/jpeg', 'image/png', 'image/webp'],
    document: ['application/pdf'],
    video: ['video/mp4'],
    audio: ['audio/mpeg', 'audio/ogg', 'audio/aac', 'audio/mp4'],
};

/** Lo que además se manda por correo, por su extensión (`InboxMedia::BY_MAIL`, 0.96.0): el navegador no siempre sabe qué tipo es. */
const MAIL_FILES = /\.(?:docx?|xlsx?|pptx?|odt|ods|csv|txt|zip)$/iu;
const MAIL_ACCEPT = '.doc,.docx,.xls,.xlsx,.ppt,.pptx,.odt,.ods,.csv,.txt,.zip';

/** El `accept` del selector de archivos según lo que manda el número. */
export function acceptFor(types: readonly InboxUpload['kind'][] | undefined, mail = false): string {
    return [...(types ?? []).flatMap((t) => SENDABLE_MIME[t]), ...(mail ? [MAIL_ACCEPT] : [])].join(',');
}

/** El tipo de mensaje de un archivo que se quiere enviar (null si el número no lo manda o no se puede enviar). */
export function uploadKind(mime: string, types: readonly InboxUpload['kind'][] | undefined, mailName: string | null = null): InboxUpload['kind'] | null {
    const bare = mime.split(';')[0]?.trim().toLowerCase() ?? '';
    for (const kind of types ?? []) {
        if (SENDABLE_MIME[kind].includes(bare)) return kind;
    }
    return mailName !== null && MAIL_FILES.test(mailName) ? 'document' : null;
}

/** Tope de un archivo (16 MB, como el hub). */
export const MAX_UPLOAD_BYTES = 16 * 1024 * 1024;

/** «820 KB», «3,4 MB». */
export function formatBytes(bytes: number | null | undefined, locale = 'es-CO'): string {
    if (bytes === null || bytes === undefined || bytes < 0) return '';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} KB`;
    return `${numberFormat(locale, { maximumFractionDigits: 1 }).format(bytes / (1024 * 1024))} MB`;
}

/**
 * Lo que se compartió en Instagram o Messenger (0.71.1, `StoreInboundMedia::SHARED` en el hub): una publicación, un reel,
 * una historia o un tipo nuevo de Meta. El hub solo lo guarda si es una foto o un video; si no, queda el enlace.
 */
export const SHARED_KINDS = ['share', 'story_mention', 'story_reply', 'other'] as const;

/** Qué es lo compartido, para nombrarlo mientras se guarda y en su enlace: una publicación, una historia u otra cosa. */
export function sharedKind(kind: string): 'post' | 'story' | 'other' | null {
    if (kind === 'share') return 'post';
    if (kind === 'story_reply' || kind === 'story_mention') return 'story';
    return kind === 'other' ? 'other' : null;
}

/** El texto del enlace de un mensaje cuyo archivo no se ve en el chat: «Ver publicación», «Ver historia» o «Ver adjunto». */
export function openLinkKey(type: string): 'openPost' | 'openStory' | 'openAttachment' {
    const shared = sharedKind(type);
    if (shared === 'post') return 'openPost';
    return shared === 'story' ? 'openStory' : 'openAttachment';
}

/** Los tipos de mensaje que llevan una línea en cursiva con lo que pasó («Respondió a tu historia», «Foto o video temporal»…). */
export const NOTED_TYPES = ['story_reply', 'story_mention', 'share', 'ephemeral'] as const;

/** Cómo se muestra un adjunto en el chat: foto, sticker, audio, video o documento (por el tipo o el MIME). */
export function attachmentView(kind: string, mime: string | null): 'image' | 'sticker' | 'audio' | 'video' | 'document' {
    if (kind === 'sticker') return 'sticker';
    const m = (mime ?? '').toLowerCase();
    if (kind === 'image' || m.startsWith('image/')) return 'image';
    if (kind === 'audio' || m.startsWith('audio/')) return 'audio';
    if (kind === 'video' || m.startsWith('video/')) return 'video';
    return 'document';
}

/* ---- Personalización del chat (0.9.0): se guarda en este navegador, sin datos de clientes ---- */

export const WALLPAPERS = ['plain', 'dots', 'grid', 'lines', 'warm'] as const;
export const BUBBLES = ['brand', 'green', 'blue', 'neutral'] as const;
/** Tamaño de la letra de los mensajes en px (0.25.1: de 12 a 18, de a 1; antes solo tres tamaños). */
export const FONT_SIZE = { min: 12, max: 18, default: 14 } as const;
/** Interlineado de los mensajes. */
export const LINE_HEIGHTS = ['tight', 'normal', 'relaxed'] as const;
/** Espacio entre un mensaje y el siguiente. */
export const MESSAGE_SPACINGS = ['compact', 'normal', 'roomy'] as const;
/** Los tres tamaños de antes (hasta la 0.25.0), para no perder lo que cada quien eligió. */
const LEGACY_SIZES: Record<string, number> = { sm: 13, md: 14, lg: 16 };

export interface ChatPrefs {
    wallpaper: (typeof WALLPAPERS)[number];
    bubble: (typeof BUBBLES)[number];
    /** Tamaño de la letra de los mensajes, en px. */
    fontSize: number;
    lineHeight: (typeof LINE_HEIGHTS)[number];
    spacing: (typeof MESSAGE_SPACINGS)[number];
    /** Enter envía (Shift+Enter, nueva línea); si no, Ctrl/⌘+Enter envía. */
    enterSends: boolean;
    /** Cuántos segundos se puede deshacer un envío (0.88.0); 0: sale de una vez. */
    undoSeconds: (typeof UNDO_SECONDS)[number];
    /** Sonido al llegar un mensaje o un chat que la IA pasa a una persona. */
    sound: boolean;
    /** Aviso del sistema (escritorio o celular) con la pestaña en segundo plano. */
    desktop: boolean;
    /** El número de chats sin leer en la pestaña del navegador. */
    titleCount: boolean;
}

/** Lo que puede esperar un envío (`HeldSends::SECONDS` del hub). */
export const UNDO_SECONDS = [0, 5, 10] as const;

export const DEFAULT_CHAT_PREFS: ChatPrefs = {
    wallpaper: 'dots',
    bubble: 'brand',
    fontSize: FONT_SIZE.default,
    lineHeight: 'normal',
    spacing: 'normal',
    enterSends: true,
    undoSeconds: 5,
    sound: true,
    desktop: true,
    titleCount: true,
};

/** Un tamaño de letra válido: entero entre el mínimo y el máximo. */
export function clampFontSize(value: unknown, fallback: number = FONT_SIZE.default): number {
    if (typeof value !== 'number' || !Number.isFinite(value)) return fallback;
    return Math.min(FONT_SIZE.max, Math.max(FONT_SIZE.min, Math.round(value)));
}

/**
 * Las preferencias guardadas, con lo que falte o no valga en su valor de fábrica. Lo guardado antes de la 0.25.1 se
 * traduce: `size` (sm, md, lg) a su tamaño en px y `compact` a la separación «Juntos».
 */
export function parseChatPrefs(raw: string | null): ChatPrefs {
    let data: Record<string, unknown> = {};
    try {
        const parsed: unknown = raw ? JSON.parse(raw) : {};
        if (parsed !== null && typeof parsed === 'object' && !Array.isArray(parsed)) data = parsed as Record<string, unknown>;
    } catch {
        data = {};
    }
    const pick = <T extends string>(value: unknown, allowed: readonly T[], fallback: T): T => (typeof value === 'string' && (allowed as readonly string[]).includes(value) ? (value as T) : fallback);
    const bool = (value: unknown, fallback: boolean) => (typeof value === 'boolean' ? value : fallback);
    const d = DEFAULT_CHAT_PREFS;
    const legacySize = typeof data.size === 'string' ? LEGACY_SIZES[data.size] : undefined;
    const legacySpacing = data.compact === true ? 'compact' : undefined;
    return {
        wallpaper: pick(data.wallpaper, WALLPAPERS, d.wallpaper),
        bubble: pick(data.bubble, BUBBLES, d.bubble),
        fontSize: clampFontSize(data.fontSize, legacySize ?? d.fontSize),
        lineHeight: pick(data.lineHeight, LINE_HEIGHTS, d.lineHeight),
        spacing: pick(data.spacing, MESSAGE_SPACINGS, legacySpacing ?? d.spacing),
        enterSends: bool(data.enterSends, d.enterSends),
        undoSeconds: UNDO_SECONDS.find((s) => s === data.undoSeconds) ?? d.undoSeconds,
        sound: bool(data.sound, d.sound),
        desktop: bool(data.desktop, d.desktop),
        titleCount: bool(data.titleCount, d.titleCount),
    };
}

/** Interlineado de cada opción (relativo al tamaño de la letra). */
export const LINE_HEIGHT_VALUE: Record<ChatPrefs['lineHeight'], number> = { tight: 1.3, normal: 1.45, relaxed: 1.65 };

/** El estilo del texto de una burbuja: tamaño e interlineado elegidos. */
export function messageTextStyle(prefs: Pick<ChatPrefs, 'fontSize' | 'lineHeight'>): { fontSize: string; lineHeight: number } {
    return { fontSize: `${clampFontSize(prefs.fontSize)}px`, lineHeight: LINE_HEIGHT_VALUE[prefs.lineHeight] };
}

/** Clases del fondo del chat y de las burbujas del equipo según la preferencia (app.css, «Bandeja 0.9.0»). Aquí y no en `PrefsDialog`
 * (0.42.0): el chat las usa siempre y el diálogo se baja solo al abrirse. */
export const WALLPAPER_CLASS: Record<ChatPrefs['wallpaper'], string> = {
    plain: 'igr-chat-bg-plain',
    dots: 'igr-chat-bg-dots',
    grid: 'igr-chat-bg-grid',
    lines: 'igr-chat-bg-lines',
    warm: 'igr-chat-bg-warm',
};
export const BUBBLE_CLASS: Record<ChatPrefs['bubble'], string> = {
    brand: 'igr-bubble-brand',
    green: 'igr-bubble-green',
    blue: 'igr-bubble-blue',
    neutral: 'igr-bubble-neutral',
};

/**
 * Las clases de la separación entre mensajes: el espacio entre burbujas, el aire antes de un mensaje con autor (cambia
 * quién escribe) y el relleno de la burbuja.
 */
export const SPACING_CLASS: Record<ChatPrefs['spacing'], { list: string; author: string; bubble: string }> = {
    compact: { list: 'igr:gap-0.5', author: 'igr:mt-1', bubble: 'igr:px-3 igr:py-1.5' },
    normal: { list: 'igr:gap-1.5', author: 'igr:mt-2.5', bubble: 'igr:px-3.5 igr:py-2' },
    roomy: { list: 'igr:gap-3', author: 'igr:mt-4', bubble: 'igr:px-4 igr:py-2.5' },
};

/** ¿Esa tecla envía el mensaje? (Enter o Ctrl/⌘+Enter según la preferencia; nunca con Shift ni mientras se compone un acento). */
export function sendsOnKey(e: { key: string; shiftKey: boolean; ctrlKey: boolean; metaKey: boolean; isComposing?: boolean }, enterSends: boolean): boolean {
    if (e.key !== 'Enter' || e.shiftKey || e.isComposing) return false;
    return enterSends ? true : e.ctrlKey || e.metaKey;
}

/* ---- Avisos con la app abierta (0.9.0) ---- */

/** Un cambio de la bandeja en tiempo real (`inbox.updated`): solo IDs. */
export interface InboxRealtimeEvent {
    conversation?: string;
    reason?: string;
    assignee?: string | null;
    /** El equipo en cuya cola espera, si no tiene dueño (0.78.0). */
    team?: string;
}

/** Lo que avisa con la app abierta: un mensaje, un chat que la IA pasó a una persona o algo que la IA le pregunta al equipo (0.87.0). */
export type AlertKind = 'message' | 'handoff' | 'question';

const ALERTS: Record<string, AlertKind> = { inbound: 'message', handoff: 'handoff', question: 'question' };

/**
 * ¿Hay que avisarle a esta persona? Un mensaje nuevo (`inbound`), un chat que la IA pasó a una persona (`handoff`) o una pregunta de
 * la IA (`question`, 0.87.0), si es suyo o, sin dueño, si ve todos los chats o está en el equipo donde espera (`teams`, 0.78.0). Nada si lo está mirando (la pestaña al frente con ese chat abierto).
 */
export function alertFor(e: InboxRealtimeEvent, me: string, seesAll: boolean, viewing: string | null, teams: readonly string[] = []): AlertKind | null {
    const kind = ALERTS[e.reason ?? ''];
    if (!e.conversation || kind === undefined) return null;
    const mine = e.assignee === me || ((e.assignee === null || e.assignee === undefined) && (seesAll || (e.team !== undefined && teams.includes(e.team))));
    if (!mine) return null;
    return viewing === e.conversation ? null : kind;
}

/** El título de la pestaña con los chats sin leer adelante: «(3) Imagina Growth». */
export function titleWithCount(title: string, count: number): string {
    const base = title.replace(/^\(\d+\+?\)\s+/, '');
    if (count <= 0) return base;
    return `(${count > 99 ? '99+' : count}) ${base}`;
}

/** El chat abierto en la ruta (`/w/…/bandeja/cnv_…`), o null; vive con el menú, que también lo necesita (0.25.1). */
export { conversationInPath } from '@/components/layout/inboxBadge';

/**
 * El nombre que se muestra, partido en nombre y apellido para editarlo («Ana María Restrepo» → «Ana María», «Restrepo»).
 * Un número de teléfono o «Sin nombre» no es un nombre: vacío.
 */
export function splitName(name: string | null | undefined): { first: string; last: string } {
    const clean = (name ?? '').trim();
    if (clean === '' || /^[+\d][\d\s().-]*$/.test(clean) || /[*•]{2,}/.test(clean)) return { first: '', last: '' };
    const words = clean.split(/\s+/);
    if (words.length <= 1) return { first: clean, last: '' };
    if (words.length === 2) return { first: words[0] ?? '', last: words[1] ?? '' };
    return { first: words.slice(0, words.length - 1).join(' '), last: words[words.length - 1] ?? '' };
}

/** Lo que la lista nombra cuando el último mensaje no trae texto (0.71.1: también lo compartido en Instagram y Messenger). */
const PREVIEW_KINDS = ['image', 'audio', 'video', 'document', 'sticker', 'location', 'contacts', 'share', 'story_reply', 'story_mention', 'ephemeral', 'order', 'erased', 'other'] as const;
export type PreviewKind = 'text' | (typeof PREVIEW_KINDS)[number] | 'none';

/** Quién escribió el último mensaje de la fila (0.81.0): «IA», «Tú», el nombre de la persona, «Automático», «Celular» u «Otro asistente». */
export function previewAuthor(preview: ConversationSummary['preview']): { key: string } | { name: string } | null {
    if (preview?.direction !== 'out') return null;
    if (preview.by === 'ai') return { key: 'inbox.list.byAi' };
    const author = preview.author;
    if (!author) return null;
    if (author.kind === 'other') return { key: 'otherAssistant.author' };
    if (author.kind === 'user') return author.name ? { name: author.name.split(' ')[0] ?? author.name } : { key: 'inbox.list.byTeam' };
    return { key: author.kind === 'me' ? 'inbox.list.you' : author.kind === 'phone' ? 'inbox.list.byPhone' : 'inbox.list.byAuto' };
}

/** El texto de la última línea en la lista: el mensaje o, si es un archivo, una ubicación o un contacto sin texto, qué es. */
export function previewKind(preview: { text: string | null; type?: string } | null | undefined): PreviewKind {
    if (!preview) return 'none';
    if (preview.text !== null && preview.text !== '') return 'text';
    const type = preview.type ?? 'text';
    return (PREVIEW_KINDS as readonly string[]).includes(type) ? (type as PreviewKind) : 'none';
}

/* ---- Lo que el cliente comparte sin ser texto ni archivo (0.10.2) ---- */

/** Abre la ubicación en Google Maps (sin clave de API; en el celular abre la app de mapas). */
export function mapsUrl(loc: { lat: number; lng: number }): string {
    return `https://www.google.com/maps/search/?api=1&query=${loc.lat},${loc.lng}`;
}

/** Abre un chat de WhatsApp con ese número (wa.me), o null si no parece un teléfono. */
export function waMeUrl(phone: string): string | null {
    const digits = phone.replace(/\D/g, '');
    return digits.length >= 8 && digits.length <= 15 ? `https://wa.me/${digits}` : null;
}

/**
 * Qué decir de un mensaje que no trae nada que mostrar (ni texto, ni archivo, ni tarjeta): una ubicación o un contacto
 * guardados antes de la 0.10.2, una reacción vieja o un tipo que la bandeja no muestra (encuesta, evento…). Así nunca
 * queda una burbuja vacía; el detalle se ve en la app del canal.
 */
export function emptyBubbleLabel(m: Pick<ChatMessage, 'type' | 'text' | 'attachments' | 'template' | 'media_url' | 'location' | 'contacts' | 'order'>): 'location' | 'contacts' | 'reaction' | 'unsupported' | null {
    if ((m.text ?? '') !== '' || m.attachments.length > 0 || m.template || m.media_url || m.location || (m.contacts ?? []).length > 0 || m.order) return null;
    if (['revoked', 'erased', 'media_placeholder', ...NOTED_TYPES].includes(m.type)) return null;
    if (m.type === 'location' || m.type === 'contacts' || m.type === 'reaction') return m.type;
    return 'unsupported';
}

/* ---- Envío al instante (0.10.3) ---- */

/** El ID de un mensaje que todavía no confirmó el servidor (se ve en el chat mientras sale). */
export const OPTIMISTIC_PREFIX = 'tmp_';

/** El mensaje que se ve en el chat apenas se envía, antes de que el servidor responda: «Enviando…». */
export function optimisticMessage(clientId: string, text: string, now: Date = new Date()): ChatMessage {
    return {
        id: `${OPTIMISTIC_PREFIX}${clientId}`,
        client_id: clientId,
        direction: 'out',
        kind: 'service',
        source: 'inbox',
        type: 'text',
        text,
        edited: false,
        template: null,
        status: 'sending',
        author: null,
        attachments: [],
        failed_reason: null,
        media_url: null,
        at: now.toISOString(),
        delivered_at: null,
        read_at: null,
    };
}

/* ---- Por páginas (0.26.1, E1 y E2) ---- */

/**
 * Las páginas de la lista en una (E1): cada chat una vez (el de la página más nueva manda: al volver a pedirlas, un chat
 * que subió puede quedar todavía en una página de abajo), los conteos, las cuentas y los agentes de la primera página y el
 * cursor de la última.
 */
export function mergeListPages(data: { pages: readonly ConversationList[] }): ConversationList {
    const [first] = data.pages;
    const last = data.pages[data.pages.length - 1];
    const seen = new Set<string>();
    const rows: ConversationSummary[] = [];
    for (const page of data.pages) {
        for (const c of page.data) {
            if (seen.has(c.id)) continue;
            seen.add(c.id);
            rows.push(c);
        }
    }
    return {
        ...(first ?? { counts: { mine: 0, unassigned: 0, unread: 0 } }),
        data: rows,
        next_before: last?.next_before ?? null,
    };
}

/** Las páginas de la lista como las guarda TanStack. */
export interface ListPages {
    pages: ConversationList[];
    pageParams: unknown[];
}

/**
 * La lista con su primera página recién pedida, sin volver a pedir las demás (0.84.0). Un mensaje nuevo sube su chat a la
 * primera página y empuja a otros: los que ya no caben pasan a la siguiente. `changed` son los chats que cambiaron.
 *
 * null cuando con la primera página no alcanza y hay que pedirlas todas: cambió un chat de más abajo (se cerró, lo tomó
 * alguien) o entraron tantos que ya no se sabe si falta alguno en el medio.
 */
export function withFirstPage(list: ListPages, fresh: ConversationList, changed: ReadonlySet<string>): ListPages | null {
    const [first, second, ...rest] = list.pages;
    if (!first || !second) return null;
    if (fresh.next_before === null) return { pages: [fresh], pageParams: list.pageParams.slice(0, 1) };
    const tail = fresh.data[fresh.data.length - 1];
    const before = new Map(first.data.map((c) => [c.id, c.last_message_at]));
    // Uno que no se ha movido asegura que lo que subió está todo en la página nueva.
    if (!tail || !fresh.data.some((c) => before.has(c.id) && before.get(c.id) === c.last_message_at)) return null;
    const here = new Set(fresh.data.map((c) => c.id));
    const order = (c: ConversationSummary) => `${c.last_message_at ?? ''}|${c.id}`;
    // Lo que falta y es más nuevo que el último de la página ya no va en esta lista (se cerró, es de otra persona).
    const pushed = first.data.filter((c) => !here.has(c.id) && order(c) < order(tail));
    const next = { ...second, data: [...pushed, ...second.data] };
    if ([next, ...rest].some((page) => page.data.some((c) => changed.has(c.id) && !here.has(c.id)))) return null;
    return { pages: [fresh, next, ...rest], pageParams: list.pageParams };
}

/** Lo que se cargó con «Ver mensajes anteriores» en un chat abierto (E2). */
export interface ChatHistory {
    messages: ChatMessage[];
    notes: ConversationNote[];
    events: ChatEvent[];
    hasMore: boolean;
    next: string | null;
}

type ChatWindow = Pick<ConversationDetail, 'messages' | 'notes' | 'events' | 'has_more'>;

/** Suma los de `add` que no están en `base` (por id), conservando el orden. */
function unionById<T extends { id: string | number }>(base: readonly T[], add: readonly T[]): T[] {
    const ids = new Set(base.map((x) => x.id));
    return [...base, ...add.filter((x) => !ids.has(x.id))];
}

/**
 * Suma una página de mensajes anteriores. La primera vez guarda también lo que el chat tenía a la vista: si después llegan
 * mensajes nuevos, el chat corre su ventana y eso que salió de ella sigue a la vista, sin un hueco entre lo cargado y lo nuevo.
 */
export function addHistoryPage(prev: ChatHistory | null, chat: ChatWindow, page: ChatHistoryPage): ChatHistory {
    const base: ChatHistory = prev ?? {
        messages: chat.messages,
        notes: chat.notes,
        events: chat.events ?? [],
        hasMore: chat.has_more,
        next: null,
    };
    return {
        messages: unionById(page.messages, base.messages),
        notes: unionById(base.notes, page.notes),
        events: unionById(page.events, base.events),
        hasMore: page.has_more,
        next: page.next_before,
    };
}

/** Lo que sigue de un tramo hacia lo más nuevo (0.88.0): se suma al final, sin repetir. */
export function joinPages(older: ChatHistory, newer: Pick<ChatHistoryPage, 'messages' | 'notes' | 'events'>): ChatHistory {
    return { ...older, messages: unionById(older.messages, newer.messages), notes: unionById(older.notes, newer.notes), events: unionById(older.events, newer.events) };
}

/** Los mensajes, las notas y lo que pasó que se ven en el chat, y si hay más de antes. */
export type ChatView = Pick<ChatHistory, 'messages' | 'notes' | 'events' | 'hasMore'>;

/**
 * El chat con lo anterior ya cargado: cada mensaje, nota y evento una vez (lo del chat manda: es lo más nuevo, con sus
 * estados al día) y si queda más por cargar.
 */
export function withHistory(chat: ChatWindow, history: ChatHistory | null): ChatView {
    if (history === null) return { messages: chat.messages, notes: chat.notes, events: chat.events ?? [], hasMore: chat.has_more };
    const ids = new Set(chat.messages.map((m) => m.id));
    return {
        messages: [...history.messages.filter((m) => !ids.has(m.id)), ...chat.messages],
        notes: unionById(chat.notes, history.notes),
        events: unionById(chat.events ?? [], history.events),
        hasMore: history.hasMore,
    };
}

/** Un cambio de estado de un mensaje (enviado, entregado, leído) solo cambia ese chat, no la lista (0.10.3). */
export function eventTouchesList(reason: string | null | undefined): boolean {
    return reason !== 'delivery';
}

/**
 * Dónde está el visitante de un chat de la web (0.21.0): «En la web ahora» si consultó hace menos de 30 s (lo dice el
 * hub con `online`), «Salió hace 12 min» o «Salió hace 3 h» con la última consulta, y `unknown` si no hay datos.
 */
export function visitorPresence(
    v: Pick<WebVisitor, 'online' | 'last_seen_at'> | null | undefined,
    now: Date = new Date(),
): { state: 'online' } | { state: 'left'; minutes: number; hours: number; days: number } | { state: 'unknown' } {
    if (!v) return { state: 'unknown' };
    if (v.online) return { state: 'online' };
    const at = v.last_seen_at ? parseApiDate(v.last_seen_at).getTime() : Number.NaN;
    if (Number.isNaN(at)) return { state: 'unknown' };
    const minutes = Math.max(1, Math.floor((now.getTime() - at) / 60_000));
    return { state: 'left', minutes, hours: Math.floor(minutes / 60), days: Math.floor(minutes / 1440) };
}
