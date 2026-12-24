import type { TFunction } from 'i18next';
import { dateTimeFormat } from '@/lib/intlCache';
import { addDays, localDate } from '@/features/agenda/model';
import type { OutcomeAsk, OutcomeKey } from './types';

/* «¿Cómo te fue?» (0.92.0): lo que dice cada parte (probado en outcome.test.tsx). */

/** «mañana, 10:30 a. m.» o «el lunes 23, 10:30 a. m.». */
export function whenText(iso: string, locale: string, tz: string, now: Date, t: TFunction): string {
    const day = localDate(iso, tz);
    const today = localDate(now.toISOString(), tz);
    const time = dateTimeFormat(locale, { hour: 'numeric', minute: '2-digit', timeZone: tz }).format(new Date(iso));
    if (day === today) return t('leadClose.outcome.when.today', { time });
    if (day === addDays(today, 1)) return t('leadClose.outcome.when.tomorrow', { time });
    return t('leadClose.outcome.when.day', { day: dateTimeFormat(locale, { weekday: 'long', day: 'numeric', timeZone: tz }).format(new Date(iso)), time });
}

/** La pregunta con el nombre de la persona. De una llamada de WhatsApp ya se sabe si contestaron: se dice en lugar de preguntarlo. */
export function questionOf(ask: OutcomeAsk, t: TFunction): string {
    const name = ask.person.name ?? t('leadClose.ask.someone');
    if (!ask.known) return t('leadClose.outcome.title', { name });
    return t(ask.outcome === 'no_answer' ? 'leadClose.outcome.noAnswerTitle' : 'leadClose.outcome.answeredTitle', { name });
}

/** Cuántas veces seguidas sin respuesta, con esta. */
export function missedInARow(outcome: OutcomeKey | null, before: number): number {
    return outcome === 'no_answer' ? before + 1 : 0;
}

/** Desde la segunda vez sin respuesta se propone escribirle antes que llamar otra vez. */
export const WRITE_AFTER = 2;
