import { describe, expect, it } from 'vitest';
import { areaPath, cumulative, dayAt, linePath, monthPace, pacePoints } from './pace';

describe('Inicio: cómo va el mes (0.61.0)', () => {
    it('acumula día por día', () => {
        expect(cumulative([100, 0, 50, 25])).toEqual([100, 100, 150, 175]);
        expect(cumulative([])).toEqual([]);
    });

    it('compara lo de hoy con lo que llevaba el mes pasado el mismo día', () => {
        const pace = monthPace({ current: [100, 0, 200], previous: [50, 50, 50, 50, 50], days_in_month: 31 });
        expect(pace).not.toBeNull();
        expect(pace?.today).toBe(3);
        expect(pace?.soFar).toBe(300);
        expect(pace?.sameStretchLastMonth).toBe(150);
        expect(pace?.lastMonth).toBe(250);
        expect(pace?.trend).toBe('ahead');
        expect(pace?.days).toBe(31);
        expect(pace?.max).toBeCloseTo(336);
    });

    it('la frase usa la cifra de la flecha: lo del mes pasado hasta la misma hora, no el día completo (0.84.0)', () => {
        // 3 de noviembre a las 9:30: $300.000 contra $200.000 a esa hora; el día 3 completo de octubre cerró en $700.000.
        const daily = { current: [100_000, 100_000, 100_000], previous: [50_000, 100_000, 550_000, 80_000], days_in_month: 30 };
        const pace = monthPace(daily, 200_000);
        expect(pace?.sameStretchLastMonth).toBe(200_000);
        expect(pace?.trend).toBe('ahead');
        // Sin esa cifra (una respuesta anterior en memoria), el mismo día completo.
        expect(monthPace(daily)?.sameStretchLastMonth).toBe(700_000);
    });

    it('dice si va por debajo o igual (±2 %)', () => {
        expect(monthPace({ current: [10], previous: [100], days_in_month: 30 })?.trend).toBe('behind');
        expect(monthPace({ current: [99], previous: [100], days_in_month: 30 })?.trend).toBe('even');
    });

    it('sin nada este mes ni el pasado no hay gráfica (no una línea en cero)', () => {
        expect(monthPace({ current: [0, 0], previous: [0, 0, 0], days_in_month: 30 })).toBeNull();
        expect(monthPace(undefined)).toBeNull();
        expect(monthPace({ current: [], previous: [], days_in_month: 30 })).toBeNull();
    });

    it('el mes pasado más corto que hoy toma su último día', () => {
        const pace = monthPace({ current: [1, 1, 1, 1], previous: [5, 5], days_in_month: 31 });
        expect(pace?.sameStretchLastMonth).toBe(10);
    });

    it('dibuja la línea y el área en el lienzo, y el puntero cae en su día', () => {
        const points = pacePoints([0, 50, 100], { days: 3, max: 100 }, 300, 100);
        expect(points).toEqual([
            [0, 100],
            [150, 50],
            [300, 0],
        ]);
        expect(linePath(points)).toBe('M0 100 L150 50 L300 0');
        expect(areaPath(points, 100)).toBe('M0 100 L150 50 L300 0 L300 100 L0 100 Z');
        expect(areaPath([], 100)).toBe('');
        expect(dayAt(0, 300, 31)).toBe(1);
        expect(dayAt(300, 300, 31)).toBe(31);
        expect(dayAt(150, 300, 31)).toBe(16);
        expect(dayAt(-10, 300, 31)).toBe(1);
    });
});
