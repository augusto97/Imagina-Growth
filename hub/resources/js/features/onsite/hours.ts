import type { TFunction } from 'i18next';
import type { Targeting, WidgetHours } from './types';

/*
 * Días y horas de un widget (0.59.0): siempre, en el horario de atención del negocio o en los días y la franja que
 * elijas. Lo aplica el hub al publicar `widgets.json` (`WidgetHours`), así que sirve con cualquier plugin. Lógica pura
 * con pruebas (`hours.test.ts`).
 */

export type HoursMode = 'always' | WidgetHours['mode'];

export const DAYS = [1, 2, 3, 4, 5, 6, 7] as const;
/** Lo que trae «Días y horas que elijas» la primera vez: de lunes a viernes, de 8:00 a 18:00 (como el horario por defecto). */
export const CUSTOM_DEFAULT: Extract<WidgetHours, { mode: 'custom' }> = { mode: 'custom', days: [1, 2, 3, 4, 5], from: '08:00', to: '18:00' };

export function hoursMode(targeting: Pick<Targeting, 'hours'>): HoursMode {
    return targeting.hours?.mode ?? 'always';
}

/** Las reglas con otro modo; «siempre» quita la llave (no se guarda). */
export function withHoursMode(targeting: Targeting, mode: HoursMode): Targeting {
    const next = { ...targeting };
    if (mode === 'always') delete next.hours;
    else if (mode === 'business') next.hours = { mode: 'business' };
    else next.hours = targeting.hours?.mode === 'custom' ? targeting.hours : { ...CUSTOM_DEFAULT, days: [...CUSTOM_DEFAULT.days] };
    return next;
}

/** Prende o apaga un día (ISO, 1 = lunes); quedan en orden. */
export function toggleDay(days: number[], day: number): number[] {
    return days.includes(day) ? days.filter((d) => d !== day) : [...days, day].sort((a, b) => a - b);
}

const TIME = /^([01]\d|2[0-3]):[0-5]\d$/;

/** Lo que el hub rechazaría (`targeting.hours.days` o `.from`), para avisarlo antes de guardar. */
export function hoursProblem(hours: WidgetHours | undefined): 'days' | 'time' | null {
    if (!hours || hours.mode !== 'custom') return null;
    if (hours.days.length === 0) return 'days';
    if (!TIME.test(hours.from) || !TIME.test(hours.to) || hours.from === hours.to) return 'time';
    return null;
}

/** ¿La franja pasa la medianoche (de 20:00 a 02:00)? Cuenta para el día en que empieza. */
export function overnight(hours: Pick<Extract<WidgetHours, { mode: 'custom' }>, 'from' | 'to'>): boolean {
    return hours.to < hours.from;
}

/** Los días seguidos juntos: «lun a vie», «lun, mié y vie», «todos los días». */
export function daysWords(days: number[], t: TFunction): string {
    const sorted = [...new Set(days)].filter((d) => d >= 1 && d <= 7).sort((a, b) => a - b);
    if (sorted.length === 7) return t('onsite.hours.everyDay');
    const name = (d: number) => t(`business.hours.short.${String(d)}`);
    const first = sorted[0];
    const last = sorted[sorted.length - 1];
    if (first !== undefined && last !== undefined && sorted.length >= 3 && last - first === sorted.length - 1) {
        return t('onsite.hours.range', { from: name(first), to: name(last) });
    }
    const names = sorted.map(name);
    return names.length <= 1 ? (names[0] ?? '') : `${names.slice(0, -1).join(', ')} ${t('onsite.rules.and')} ${names[names.length - 1] ?? ''}`;
}

/** La condición en palabras para el resumen de las reglas, o null si se muestra siempre. */
export function hoursRule(hours: WidgetHours | undefined, t: TFunction): string | null {
    if (!hours) return null;
    if (hours.mode === 'business') return t('onsite.rules.businessHours');
    return t('onsite.rules.customHours', { days: daysWords(hours.days, t), from: hours.from, to: hours.to });
}
