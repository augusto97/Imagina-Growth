import type { TFunction } from 'i18next';
import { describe, expect, it } from 'vitest';
import {
    copyToOpenDays,
    DAY_KEYS,
    type DayKey,
    DEFAULT_HOURS,
    describeHours,
    hoursFromRows,
    hoursGroups,
    hoursProblems,
    hoursSpan,
    normalizeHours,
    openDays,
    rowsFromHours,
    type BusinessHours,
} from './hours';

/** Un `t` con los textos de es-CO de `business.hours.*` que usa la descripción. */
const LONG: Record<string, string> = { '1': 'lunes', '2': 'martes', '3': 'miércoles', '4': 'jueves', '5': 'viernes', '6': 'sábado', '7': 'domingo' };
const t = ((key: string, o: Record<string, string> = {}) => {
    if (key.startsWith('business.hours.long.')) return LONG[key.slice('business.hours.long.'.length)] ?? key;
    const texts: Record<string, string> = {
        'business.hours.words.everyDay': 'todos los días',
        'business.hours.words.range': `${o.from ?? ''} a ${o.to ?? ''}`,
        'business.hours.words.list': `${o.list ?? ''} y ${o.last ?? ''}`,
        'business.hours.words.group': `${o.days ?? ''} de ${o.start ?? ''} a ${o.end ?? ''}`,
        'business.hours.words.holidaysClosed': 'Festivos, cerrado.',
        'business.hours.words.holidaysOpen': 'Los festivos abre en su horario.',
    };
    return texts[key] ?? key;
}) as unknown as TFunction;

const week: BusinessHours = { ...DEFAULT_HOURS, fri: '08:00-17:00', sat: '09:00-13:00' };

describe('un solo horario por día (A11)', () => {
    it('lee lo guardado por día y lo de antes; lo que no es un horario es null', () => {
        expect(normalizeHours(null)).toBeNull();
        expect(normalizeHours([])).toBeNull();
        expect(normalizeHours({ days: [1, 7], start: '10:00', end: '14:00' })).toEqual({
            mon: '10:00-14:00',
            tue: null,
            wed: null,
            thu: null,
            fri: null,
            sat: null,
            sun: '10:00-14:00',
            closed_holidays: true,
        });
        expect(normalizeHours({ mon: '25:00-26:00', tue: '08:00-12:00' })).toMatchObject({ mon: null, tue: '08:00-12:00', closed_holidays: true });
    });

    it('agrupa los días con la misma franja y da la franja de toda la semana', () => {
        expect(openDays(week)).toEqual([1, 2, 3, 4, 5, 6]);
        expect(hoursGroups(week)).toEqual([
            { days: [1, 2, 3, 4], range: { start: '08:00', end: '18:00' } },
            { days: [5], range: { start: '08:00', end: '17:00' } },
            { days: [6], range: { start: '09:00', end: '13:00' } },
        ]);
        expect(hoursSpan(week)).toEqual({ start: '08:00', end: '18:00' });
        expect(hoursSpan({ ...DEFAULT_HOURS, mon: null, tue: null, wed: null, thu: null, fri: null })).toBeNull();
    });

    it('las filas del editor van y vuelven sin perder nada; un día cerrado recuerda la franja más común', () => {
        const draft = rowsFromHours(week);
        expect(draft.rows[6]).toEqual({ day: 7, open: false, start: '08:00', end: '18:00' });
        expect(hoursFromRows(draft)).toEqual(week);
        const reopened = { ...draft, rows: draft.rows.map((r) => (r.day === 7 ? { ...r, open: true } : r)) };
        expect(hoursFromRows(reopened).sun).toBe('08:00-18:00');
    });

    it('copia la franja de un día a los días que abren, no a los cerrados', () => {
        const copied = hoursFromRows(copyToOpenDays(rowsFromHours(week), 6));
        expect(copied).toEqual({ ...week, mon: '09:00-13:00', tue: '09:00-13:00', wed: '09:00-13:00', thu: '09:00-13:00', fri: '09:00-13:00' });
        expect(copied.sun).toBeNull();
    });

    it('dice qué falta antes de guardar', () => {
        const draft = rowsFromHours(week);
        const bad = { ...draft, rows: draft.rows.map((r) => (r.day === 6 ? { ...r, start: '14:00', end: '13:00' } : r)) };
        expect(hoursProblems(bad)).toEqual({ days: [6], noDays: false });
        expect(hoursProblems({ ...draft, rows: draft.rows.map((r) => ({ ...r, open: false })) })).toEqual({ days: [], noDays: true });
    });

    it('lo dice en palabras, con los festivos si se piden', () => {
        expect(describeHours(week, t)).toBe('lunes a jueves de 8:00 a 18:00; viernes de 8:00 a 17:00; sábado de 9:00 a 13:00');
        expect(describeHours(DEFAULT_HOURS, t, { holidays: true })).toBe('lunes a viernes de 8:00 a 18:00. Festivos, cerrado.');
        expect(describeHours({ ...DEFAULT_HOURS, wed: null, closed_holidays: false }, t, { holidays: true })).toBe(
            'lunes, martes, jueves y viernes de 8:00 a 18:00. Los festivos abre en su horario.',
        );
        const always = Object.fromEntries(DAY_KEYS.map((k) => [k, '00:00-23:59'])) as Record<DayKey, string>;
        expect(describeHours({ ...always, closed_holidays: true }, t)).toBe('todos los días de 0:00 a 23:59');
        expect(describeHours({ ...DEFAULT_HOURS, mon: null, tue: null, wed: null, thu: null, fri: null }, t)).toBeNull();
    });
});
