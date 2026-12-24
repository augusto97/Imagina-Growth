import { dateTimeFormat } from '@/lib/intlCache';
import { formatMoney, parseApiDate } from '@/lib/format';
import type { BookingDecision, BookingHold } from '@/features/agenda/types';
import type { ContactField } from '@/features/contacts/fields';
import type { ChatAction, ChatActionBlock, ChatActionKey, ChatActions, ChatQuestion, ChatQuestionSet, ChatQuestionType, ChatTask, QuickReply } from './types';

/*
 * Las acciones del chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §4): lógica pura del menú, de `/`, de la barra, de
 * la hora apartada y de los juegos de preguntas. Si se puede o no, y qué paga cada persona, lo decide el hub.
 */

export const CHAT_ACTIONS: readonly ChatActionKey[] = ['booking', 'questions', 'charge', 'quote', 'package', 'access_link', 'form', 'identity', 'case'];

/** El comando de cada acción (sin `/`). */
export const ACTION_COMMAND: Record<ChatActionKey, string> = {
    booking: 'agendar',
    questions: 'pedir-datos',
    charge: 'cobrar',
    quote: 'cotizar',
    package: 'paquete',
    access_link: 'enlace-agenda',
    form: 'formulario',
    identity: 'comprobar',
    case: 'caso',
};

/** Una fila del menú: la acción o, con `set`, un juego de preguntas por su propio atajo. */
export interface ActionItem {
    key: ChatActionKey;
    command: string;
    available: boolean;
    reason: ChatActionBlock | null;
    by: string | null;
    set: { id: string; name: string } | null;
    /** Lo que falta se arregla en otra pantalla y esta persona puede hacerlo: elegirla la abre (0.84.0). */
    fix?: string | null;
}

/**
 * Las acciones del menú. Sin la respuesta del hub (todavía cargando) salen igual las que se saben posibles aquí: así
 * `/agendar` y Enter funcionan enseguida, y el diálogo dice si no se puede. Con una acción en curso, las dos que conversan
 * salen en gris aunque la respuesta guardada sea de antes.
 */
export function actionItems(data: ChatActions | undefined, local: { charges: boolean; forms: boolean; quotes?: boolean; task: ChatTask | null | undefined }): ActionItem[] {
    const known: ChatAction[] = (
        data?.actions ??
        // Si vende paquetes (0.83.0) o si le puede pedir que compruebe quién es (0.90.0) solo lo sabe el hub: esas salen cuando responde.
        CHAT_ACTIONS.filter((key) => (key === 'charge' ? local.charges : key === 'form' ? local.forms : key !== 'package' && key !== 'identity')).map((key) => ({ key, available: true, reason: null }))
        // «Cotizar» (0.92.0): solo si se sabe con quién se habla y quien mira usa el embudo.
    ).filter((a) => a.key !== 'quote' || local.quotes === true);
    const running = local.task?.status === 'running' ? local.task : null;
    return CHAT_ACTIONS.flatMap((key) => {
        const action = known.find((a) => a.key === key);
        if (!action) return [];
        const busy = running !== null && (key === 'booking' || key === 'questions');
        return [
            {
                key,
                command: ACTION_COMMAND[key],
                available: action.available && !busy,
                reason: busy ? 'running' : action.reason,
                by: busy ? running.started_by : (action.by ?? null),
                set: null,
            },
        ];
    });
}

/** Los juegos de preguntas encendidos, cada uno con su atajo; se pueden cuando se puede «Pedir datos». */
export function setItems(sets: readonly ChatQuestionSet[], items: readonly ActionItem[]): ActionItem[] {
    const base = items.find((i) => i.key === 'questions');
    if (!base) return [];
    return sets.filter((s) => s.active).map((s) => ({ ...base, command: s.shortcut, set: { id: s.id, name: s.name } }));
}

const plain = (text: string) => text.normalize('NFD').replace(/\p{Mn}/gu, '').toLowerCase();

/** `/` al principio del editor, y nada más escrito: ahí salen también las acciones. null en medio de una frase. */
export function actionQuery(text: string): string | null {
    return /^\/([a-z0-9_-]*)$/.exec(text)?.[1] ?? null;
}

/** Las acciones que coinciden por su comando o su nombre. Los juegos de preguntas salen al empezar a escribir. */
export function matchActions(items: readonly ActionItem[], sets: readonly ActionItem[], query: string, label: (item: ActionItem) => string): ActionItem[] {
    if (query === '') return [...items];
    const hit = (item: ActionItem) => item.command.startsWith(query) || plain(label(item)).includes(query);
    return [...items.filter(hit), ...sets.filter(hit)];
}

export type SlashEntry = { type: 'action'; item: ActionItem } | { type: 'reply'; reply: QuickReply };

export function slashEntries(actions: readonly ActionItem[], replies: readonly QuickReply[]): SlashEntry[] {
    return [...actions.map((item) => ({ type: 'action' as const, item })), ...replies.map((reply) => ({ type: 'reply' as const, reply }))];
}

export function entryId(entry: SlashEntry): string {
    return entry.type === 'reply' ? `reply:${entry.reply.id}` : `action:${entry.item.set?.id ?? entry.item.key}`;
}

const canPick = (entry: SlashEntry | undefined): boolean => entry !== undefined && (entry.type === 'reply' || entry.item.available || !!entry.item.fix);

/**
 * La que queda resaltada al escribir: la respuesta rápida del negocio con ese atajo exacto (nada de lo que ya usan cambia),
 * la acción con ese comando exacto o la primera que se puede. -1 si ninguna se puede.
 */
export function firstPick(entries: readonly SlashEntry[], query: string): number {
    const reply = entries.findIndex((e) => e.type === 'reply' && e.reply.shortcut === query);
    if (reply >= 0) return reply;
    const action = entries.findIndex((e) => e.type === 'action' && e.item.command === query && canPick(e));
    return action >= 0 ? action : entries.findIndex(canPick);
}

/** La siguiente con las flechas, saltando las que están en gris. */
export function nextPick(entries: readonly SlashEntry[], from: number, delta: 1 | -1): number {
    for (let step = 1; step <= entries.length; step++) {
        const at = (((from + delta * step) % entries.length) + entries.length) % entries.length;
        if (canPick(entries[at])) return at;
    }
    return from;
}

/** El texto de por qué no se puede (y quién inició la que está en curso). */
export function blockKey(item: Pick<ActionItem, 'reason' | 'by'> & { key?: ChatActionKey }): string {
    if (item.key === 'quote' && item.reason === 'plan') return 'chatActions.reasons.planQuotes';
    return item.reason === 'running' && item.by ? 'chatActions.reasons.runningBy' : `chatActions.reasons.${item.reason ?? 'unsupported'}`;
}

/** El primer nombre para hablar de la persona («Carlos»); null si no hay nombre o es un número. */
export function shortName(name: string | null | undefined): string | null {
    const first = (name ?? '').trim().split(/\s+/)[0] ?? '';
    return first === '' || /^[+\d]/.test(first) ? null : first;
}

/** Qué pasa con esta persona en un servicio: gratis, paga antes o por qué no puede. null: nada que decir. */
export function decisionLine(d: BookingDecision, locale: string): { key: string; values: Record<string, string> } | null {
    if (!d.allowed) return { key: `chatActions.service.blocked.${d.reason ?? 'inactive'}`, values: {} };
    if (d.payment === 'before' && d.amount !== null) {
        const show = (value: string) => formatMoney(value, d.currency ?? 'COP', locale);
        // Con un anticipo (0.82.0), también lo que queda para después.
        return Number(d.balance ?? 0) > 0
            ? { key: 'chatActions.service.beforePart', values: { amount: show(d.amount), balance: show(d.balance ?? '0') } }
            : { key: 'chatActions.service.before', values: { amount: show(d.amount) } };
    }
    // Usa una sesión de su paquete (0.83.0): no paga nada.
    if (d.payment === 'package') return { key: 'chatActions.service.package', values: { name: d.package?.name ?? '' } };
    if (d.payment !== 'free') return null;
    return d.because ? { key: 'chatActions.service.freeBecause', values: { because: d.because } } : { key: 'chatActions.service.free', values: {} };
}

const format = (iso: string, locale: string, timeZone: string, options: Intl.DateTimeFormatOptions) => dateTimeFormat(locale, { timeZone, ...options }).format(parseApiDate(iso));

/** «jueves 7 de enero, 3:00 p. m.» en la hora del negocio. */
export function longWhen(iso: string, locale: string, timeZone: string): string {
    const day = `${format(iso, locale, timeZone, { weekday: 'long' })} ${format(iso, locale, timeZone, { day: 'numeric', month: 'long' })}`;
    return `${day}, ${format(iso, locale, timeZone, { hour: 'numeric', minute: '2-digit' })}`;
}

/** Hasta cuándo se guarda la hora: solo la hora si es hoy; con el día si es otro. */
export function payUntil(hold: Pick<BookingHold, 'pay_until'>, locale: string, timeZone: string, now: Date = new Date()): { today: boolean; time: string } {
    const day = (d: Date) => dateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(d);
    const today = day(parseApiDate(hold.pay_until)) === day(now);
    return { today, time: today ? format(hold.pay_until, locale, timeZone, { hour: 'numeric', minute: '2-digit' }) : longWhen(hold.pay_until, locale, timeZone) };
}

/* ------------------------------------------------------------------ Juegos de preguntas (Ajustes) */

export const MAX_QUESTIONS = 8;
export const SET_LIMITS = { name: 80, shortcut: 32, text: 200, message: 300, options: 10, option: 60 } as const;
export const QUESTION_TYPES: readonly ChatQuestionType[] = ['text', 'number', 'date', 'choice', 'yes_no', 'email'];

const FIELD_TYPE: Record<ChatQuestionType, ContactField['type'] | null> = { text: 'text', number: 'number', date: 'date', choice: 'enum', yes_no: 'bool', email: null };

/** Los campos del contacto donde se puede guardar una respuesta: los del mismo tipo y nunca los delicados. */
export function fieldsFor(type: ChatQuestionType, fields: readonly ContactField[]): ContactField[] {
    return fields.filter((f) => !f.sensitive && f.type === FIELD_TYPE[type]);
}

/** El atajo que se propone con el nombre: «Datos para soporte» → `datos-para-soporte`. */
export function suggestShortcut(name: string): string {
    return plain(name)
        .replace(/[^a-z0-9]+/g, '-')
        .slice(0, SET_LIMITS.shortcut)
        .replace(/^-+|-+$/g, '');
}

export type SetDraft = Omit<ChatQuestionSet, 'id' | 'intro' | 'outro'> & { intro: string; outro: string };

export const newQuestion = (text = '', type: ChatQuestionType = 'text', optional = false): ChatQuestion => ({ text, type, options: [], optional, field: null });

export function setDraft(set?: ChatQuestionSet): SetDraft {
    if (!set) return { name: '', shortcut: '', intro: '', outro: '', questions: [newQuestion()], active: true };
    const { name, shortcut, intro, outro, questions, active } = set;
    return { name, shortcut, intro: intro ?? '', outro: outro ?? '', questions, active };
}

/** Lo que falta para guardar, por campo (`questions.0.text`): las mismas llaves que usa el hub. Vacío: se puede guardar. */
export function draftProblems(draft: SetDraft): Record<string, string> {
    const out: Record<string, string> = {};
    if (draft.name.trim() === '') out.name = 'name';
    if (!/^[a-z0-9_-]+$/.test(draft.shortcut)) out.shortcut = 'shortcut';
    // `/agendar` siempre es la acción: unas preguntas con ese atajo no se podrían abrir escribiéndolo.
    else if (Object.values(ACTION_COMMAND).includes(draft.shortcut)) out.shortcut = 'taken';
    if (draft.questions.length === 0) out.questions = 'questions';
    draft.questions.forEach((q, i) => {
        if (q.text.trim() === '') out[`questions.${i}.text`] = 'text';
        const options = new Set(q.options);
        const valid = options.size >= 2 && options.size === q.options.length && options.size <= SET_LIMITS.options && q.options.every((o) => o.length <= SET_LIMITS.option);
        if (q.type === 'choice' && !valid) out[`questions.${i}.options`] = 'options';
    });
    return out;
}

/** Los mensajes que puede usar: uno por pregunta (el de entrada va junto con la primera) y el de cierre. */
export function draftCost(draft: Pick<SetDraft, 'questions' | 'outro'>): number {
    return draft.questions.length + (draft.outro.trim() !== '' ? 1 : 0);
}

export function moveQuestion(questions: readonly ChatQuestion[], index: number, delta: -1 | 1): ChatQuestion[] {
    const out = [...questions];
    const [moved] = out.splice(index, 1);
    if (moved) out.splice(index + delta, 0, moved);
    return out;
}
