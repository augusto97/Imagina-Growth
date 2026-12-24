import type { TFunction } from 'i18next';
import { create } from 'zustand';
import { minutesLeft } from './aiReview';
import { accountBlock, chatTime, chatWhen, composerMode, dayKey } from './lib';
import type { AiQuestion, ChatEvent, ConversationDetail } from './types';

/*
 * Lo que la IA le pregunta al equipo (0.87.0, docs/diseno/agente-pregunta-equipo.md §2). Aquí va la lógica, con pruebas en
 * `teamQuestion.test.ts`; la tarjeta, la marca de la lista y el filtro están en `TeamQuestionCard.tsx`.
 */

/** Los topes del hub (`TeamQuestion::ANSWER_MAX`). */
export const ANSWER_MAX = 1000;

/** Con una hora o menos se dicen los minutos; con más, la hora. */
const COUNTDOWN_MINUTES = 60;

/** Lo que pide el chat: lo que espera respuesta, lo que alguien autorizó y se está haciendo, lo que la IA está diciendo y lo que le toca enviar a una persona. */
export function questionsOf(c: Pick<ConversationDetail, 'ai_questions'>): Record<AiQuestion['state'], AiQuestion[]> {
    const all = c.ai_questions ?? [];
    const of = (state: AiQuestion['state']) => all.filter((q) => q.state === state);
    return { asks: of('asks'), doing: of('doing'), telling: of('telling'), ready: of('ready') };
}

/** Hasta cuándo espera la IA, en palabras: «espera 12 min más», «espera hasta mañana a las 8:15 a. m.». Vacío sin fecha. */
export function waitText(due: string | null, locale: string, timeZone: string | undefined, now: Date, t: TFunction): string {
    const left = minutesLeft(due, now);
    if (due === null || left === null) return '';
    if (left <= 0) return t('inbox.question.wait.over');
    if (left <= COUNTDOWN_MINUTES) return t('inbox.question.wait.minutes', { count: left });
    if (dayKey(due, timeZone) === dayKey(now.toISOString(), timeZone)) {
        const time = chatTime(due, locale, timeZone);
        return t(`inbox.question.wait.${/^1\D/.test(time) ? 'todayOne' : 'today'}`, { time }); // «hasta la 1:15 p. m.»
    }
    return t('inbox.question.wait.until', { when: chatWhen(due, locale, timeZone, now, t) });
}

/* ---- Lo que se está escribiendo ---- */

/** La respuesta a medias de una pregunta. Solo en memoria: es de este momento y no queda guardada en el navegador. */
interface QuestionDraft {
    chat: string;
    question: string;
    text: string;
    /** Sin tocar la casilla, vale lo que trae la pregunta. */
    remember?: boolean;
    /** Va saliendo: todavía no se sabe si llegó. */
    sending?: boolean;
}

export type QuestionDrafts = Record<string, QuestionDraft>;

/** Sobrevive a cambiar de chat y a que la tarjeta se vuelva a pintar. */
export const useQuestionDrafts = create<{ drafts: QuestionDrafts }>()(() => ({ drafts: {} }));

export function keepAnswer(chat: string, q: Pick<AiQuestion, 'id' | 'question'>, change: Partial<Pick<QuestionDraft, 'text' | 'remember' | 'sending'>>): void {
    useQuestionDrafts.setState(({ drafts }) => ({ drafts: { ...drafts, [q.id]: { text: '', ...drafts[q.id], ...change, chat, question: q.question } } }));
}

export function dropAnswer(id: string): void {
    useQuestionDrafts.setState(({ drafts }) => ({ drafts: Object.fromEntries(Object.entries(drafts).filter(([key]) => key !== id)) }));
}

export function answerDraft(drafts: QuestionDrafts, q: Pick<AiQuestion, 'id' | 'remember'>): { text: string; remember: boolean; sending: boolean } {
    const draft = drafts[q.id];
    return { text: draft?.text ?? '', remember: draft?.remember ?? q.remember, sending: draft?.sending === true };
}

/** Lo que alguien estaba escribiendo cuando la pregunta dejó de esperar respuesta. */
export interface LostAnswer {
    id: string;
    question: string;
    text: string;
    /** Quién contestó antes y qué, si se sabe. */
    by: string | null;
    said: string | null;
}

/**
 * Lo escrito cuya pregunta ya no espera (contestó otra persona, venció o alguien tomó el chat): no se borra, queda a la mano. No
 * cuenta lo que va saliendo ni lo que sí llegó aunque la confirmación se haya perdido.
 */
export function lostAnswers(drafts: QuestionDrafts, c: Pick<ConversationDetail, 'id' | 'ai_questions'> & { events?: ChatEvent[] }): LostAnswer[] {
    const same = (a: string, b: string) => a.trim() === b.trim();
    return Object.entries(drafts).flatMap(([id, draft]) => {
        if (draft.chat !== c.id || draft.sending || draft.text.trim() === '') return [];
        const now = c.ai_questions?.find((q) => q.id === id);
        if (now?.state === 'asks') return [];
        // Cuando la IA ya se la dijo al cliente, la pregunta sale del chat y lo que contestaron queda en la historia.
        const answered = c.events?.findLast((e) => e.kind === 'team_answered' && e.data.question === draft.question);
        const said = now?.answer ?? answered?.data.reply ?? null;
        if (said !== null && same(said, draft.text)) return [];
        return [{ id, question: draft.question, text: draft.text, by: now?.answered_by ?? answered?.actor.name ?? null, said }];
    });
}

/* ---- «Responder» desde el aviso ---- */

/**
 * El chat que se abrió para contestar una pregunta (`?accion=contestar`): la tarjeta pone el cursor en la respuesta apenas la tenga,
 * también si el chat estaba guardado de antes y la pregunta llega un momento después. `after`: la que se acaba de contestar (el
 * cursor pasa a la siguiente).
 */
export const useWantedAnswer = create<{ chat: string | null; after: string | null }>()(() => ({ chat: null, after: null }));

export const wantAnswer = (chat: string | null, after: string | null = null): void => useWantedAnswer.setState({ chat, after });

/* ---- Lo que le toca enviar a una persona ---- */

/** Cómo se le puede escribir ahora: en la caja, con una plantilla de WhatsApp o de ninguna forma (el número está en pausa o desconectado). */
export function waysToWrite(c: ConversationDetail): 'message' | 'template' | 'none' {
    const mode = composerMode(c);
    const block = accountBlock(c.account, mode === 'template');
    if (block === 'paused' || block === 'off') return 'none';
    return mode === 'free' || mode === 'human' ? 'message' : mode;
}

/** Lo que trae un teléfono o un correo no se guarda para otros clientes (`PiiScrubber` en el hub). */
export const looksPersonal = (text: string): boolean => /\S@\S+\.\S/.test(text) || /\d(?:[\s().-]*\d){6,}/.test(text);
