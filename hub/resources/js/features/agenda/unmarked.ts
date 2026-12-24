import { localDate } from './model';
import type { SendsOnMark, UnmarkedList, UnmarkedVisit } from './unmarkedApi';

/* Lógica pura de las citas sin marcar (0.94.0; probada en unmarked.test.tsx). */

/** Cita → si la persona llegó. Las que no están, sin marcar. */
export type Marks = Record<string, boolean | undefined>;

/** Con menos, el aviso de la agenda no sale: durante el día siempre hay una o dos que acaban de pasar. */
export const NOTICE_FROM = 3;

/** Por día, en el orden en que llegan (las más recientes primero). */
export function unmarkedDays(rows: readonly UnmarkedVisit[], tz: string): { day: string; visits: UnmarkedVisit[] }[] {
    const days: { day: string; visits: UnmarkedVisit[] }[] = [];
    for (const row of rows) {
        const day = localDate(row.starts_at, tz);
        const last = days.at(-1);
        if (last?.day === day) last.visits.push(row);
        else days.push({ day, visits: [row] });
    }
    return days;
}

/**
 * Lo que se les envía con lo que se marcó: qué a quienes llegaron y qué a quienes no. A las de hace más de una semana no les sale nada si no
 * se pide (`askOld`: hay a quién preguntarle); `silent`: por eso no le sale nada a nadie.
 */
export function goingOut(chosen: readonly UnmarkedVisit[], marks: Marks, sends: UnmarkedList['sends'] | undefined, writeOld: boolean): { arrived: SendsOnMark[]; missed: SendsOnMark[]; askOld: boolean; silent: boolean } {
    const of = (arrived: boolean, only: (v: UnmarkedVisit) => boolean) => chosen.some((v) => marks[v.id] === arrived && only(v));
    const some = (arrived: boolean) => (arrived ? sends?.arrived : sends?.missed) ?? [];
    const arrived = of(true, (v) => !v.old || writeOld) ? some(true) : [];
    const missed = of(false, (v) => !v.old || writeOld) ? some(false) : [];
    const askOld = (some(true).length > 0 && of(true, (v) => v.old)) || (some(false).length > 0 && of(false, (v) => v.old));
    return { arrived, missed, askOld, silent: askOld && arrived.length + missed.length === 0 };
}
