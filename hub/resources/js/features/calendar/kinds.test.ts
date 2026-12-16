import { describe, expect, it } from 'vitest';
import { dateParts, holidaysByDay, momentKind } from './kinds';

describe('clases de fechas del calendario comercial (0.61.0)', () => {
    it('separa ofertas, celebraciones, temporadas y fechas de dinero', () => {
        expect(momentKind('hot_sale')).toBe('sale');
        expect(momentKind('buen_fin')).toBe('sale');
        expect(momentKind('black_friday')).toBe('sale');
        expect(momentKind('dia_madre_mx')).toBe('celebration');
        expect(momentKind('regreso_clases_mx')).toBe('season');
        expect(momentKind('prima_diciembre')).toBe('money');
        expect(momentKind('una_nueva')).toBe('celebration');
    });

    it('arma la ficha de la fecha y los festivos del mes', () => {
        expect(dateParts('2026-12-25', 'es-CO')).toEqual({ day: '25', month: 'dic', weekday: 'vie' });
        const days = holidaysByDay([{ date: '2026-12-08', name: 'Inmaculada Concepción' }, { date: '2026-12-25', name: 'Navidad' }, { date: '2027-01-01', name: 'Año Nuevo' }], '2026-12');
        expect([...days.keys()]).toEqual(['2026-12-08', '2026-12-25']);
        expect(holidaysByDay(undefined, '2026-12').size).toBe(0);
    });
});
