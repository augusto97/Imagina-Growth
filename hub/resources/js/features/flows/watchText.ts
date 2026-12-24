import type { TFunction } from 'i18next';
import i18n from '@/lib/i18n';
import type { FlowOptions, Goal, Trigger, WatchOption, WatchUnit } from './types';

/*
 * «Cuando algo no pasa» en palabras (0.93.0, docs/diseno/reglas-y-ritmo.md §2). La misma frase se arma con controles en los ajustes
 * (`builder/WatchFields.tsx`) y en texto en la lista, el recorrido y «Revisar y activar»: los espacios van entre corchetes en los textos.
 */

export type WatchTrigger = Extract<Trigger, { type: 'watch' }>;

/** Lo que va dentro de la frase; lo demás la completa al final. */
export const IN_SENTENCE = ['services', 'stages', 'kinds'] as const;

/** Lo que completa la frase, en este orden. */
export const AFTER_SENTENCE = ['channels', 'teams'] as const;

const SECONDS: Record<WatchUnit, number> = { minutes: 60, hours: 3600, days: 86_400 };

export const secondsOf = (time: { value: number | null; unit: WatchUnit }): number => (time.value ?? 0) * SECONDS[time.unit];

export const watchOption = (options: FlowOptions | undefined, trigger: WatchTrigger): WatchOption | undefined => options?.watches?.find((w) => w.key === trigger.moment);

/** Cómo nace: con su tiempo de siempre y contando solo su horario, si se puede. */
export function newWatch(watch: WatchOption | undefined): WatchTrigger {
    return { type: 'watch', moment: watch?.key ?? null, for: watch?.default ?? { value: null, unit: 'hours' }, business_hours: watch?.business_hours ?? false, settings: {} };
}

/** ¿Se puede contar solo el horario? En días no: un día es un día completo. */
export const countsHours = (watch: WatchOption | undefined, trigger: WatchTrigger): boolean => watch?.business_hours === true && trigger.for.unit !== 'days';

/** Lo elegido en una lista de los ajustes; vacío quiere decir todo. */
export function chosen(trigger: WatchTrigger, field: string): string[] {
    const value = trigger.settings[field];
    return Array.isArray(value) ? value : [];
}

/** Hay más de una cosa para elegir, o ya se eligió algo: si no, la frase no lo pregunta. */
export function asks(watch: WatchOption | undefined, trigger: WatchTrigger, field: string): boolean {
    const least = field === 'teams' ? 1 : 2;
    return chosen(trigger, field).length > 0 || (watch?.choices?.[field] ?? []).length >= least;
}

/** «WhatsApp, Instagram o Messenger»; lo que ya no existe se dice. Null si no se eligió nada: mira todo. */
export function chosenText(t: TFunction, watch: WatchOption | undefined, trigger: WatchTrigger, field: string): string | null {
    const values = chosen(trigger, field);
    if (values.length === 0) return null;
    const known = watch?.choices?.[field] ?? [];
    const names = values.map((v) => known.find((c) => c.value === v)?.label).filter((n) => n !== undefined);
    if (names.length < values.length) names.push(t('flowsWaiting.gone'));
    return new Intl.ListFormat(i18n.language, { type: 'disjunction' }).format(names);
}

/** Lo elegido que ya no existe en el negocio, por ajuste. */
export function goneValues(watch: WatchOption | undefined, trigger: WatchTrigger, field: string): string[] {
    const known = watch?.choices?.[field];
    return known === undefined ? [] : chosen(trigger, field).filter((v) => !known.some((c) => c.value === v));
}

/** «los canales y los equipos»: lo que se le quitó al copiarla de otro negocio. */
export function droppedText(t: TFunction, fields: string[]): string {
    return new Intl.ListFormat(i18n.language, { type: 'conjunction' }).format(fields.map((f) => t(`flowsWaiting.dropped.what.${f}`)));
}

/** Los pedazos de un texto con espacios: «Cuando un chat lleva [time] en espera» → texto, espacio, texto. */
export function slots(text: string): { text?: string; slot?: string }[] {
    return text
        .split(/(\[\w+\])/)
        .filter((part) => part !== '')
        .map((part) => (part.startsWith('[') ? { slot: part.slice(1, -1) } : { text: part }));
}

export const fill = (text: string, values: Record<string, string>): string => slots(text).map((p) => (p.slot ? (values[p.slot] ?? '') : p.text)).join('');

/** «Cuando nadie de tu equipo le responde a un cliente en 30 minutos». */
export function watchSay(t: TFunction, trigger: WatchTrigger, time: string, options?: FlowOptions): string {
    if (trigger.moment === null) return t('flows.triggerText.pick');
    const watch = watchOption(options, trigger);
    const field = IN_SENTENCE.find((f) => chosen(trigger, f).length > 0);
    const names = field ? (chosenText(t, watch, trigger, field) ?? '') : '';
    return fill(t(field ? `flowsWaiting.sayOf.${trigger.moment}` : `flowsWaiting.say.${trigger.moment}`), { time, ...(field ? { [field]: names } : {}) });
}

/** Los eventos que dicen lo mismo que ya la termina: con ellos de meta no se repite. */
const SAME_AS_ENDS: Record<string, string> = { payment_link_unpaid: 'payment_link.paid', appointment_unconfirmed: 'appointment.confirmed' };

/** Cuándo termina: «Al recorrer todos los pasos, o antes: apenas lo pague o el enlace deje de servir». `goal`, el nombre de su meta. */
export function watchEnds(t: TFunction, { moment }: WatchTrigger, goal: Goal | null | undefined, goalName: string): string {
    if (moment === null) return t('flows.library.previewSheet.noGoal');
    const what = t(`flowsWaiting.ends.${moment}`);
    return goal && SAME_AS_ENDS[moment] !== goal.event ? t('flowsWaiting.ends.withGoal', { what, goal: goalName }) : t('flowsWaiting.ends.any', { what });
}

/** Lo que la cierra: «contando solo tu horario», «en WhatsApp», «en los chats de Ventas». Lo que mira todo no se dice. */
export function watchExtras(t: TFunction, trigger: WatchTrigger, options?: FlowOptions): string[] {
    const watch = watchOption(options, trigger);
    const extras = trigger.business_hours && trigger.for.unit !== 'days' ? [fill(t('flowsWaiting.with.hours'), { hours: t('flowsWaiting.hours.open') })] : [];
    for (const field of AFTER_SENTENCE) {
        const names = chosenText(t, watch, trigger, field);
        if (names !== null) extras.push(fill(t(`flowsWaiting.with.${field}`), { [field]: names }));
    }
    if (trigger.settings.cod === true) extras.push(t('flowsWaiting.cod.with'));
    return extras;
}
