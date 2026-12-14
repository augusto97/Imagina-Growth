import { describe, expect, it } from 'vitest';
import { formatDate, formatMoney, formatNumber, formatPercent } from './format';
import { dateTimeFormat, intlCacheSize, numberFormat, relativeTimeFormat } from './intlCache';

// Formateadores reutilizados (0.42.0, docs/rendimiento.md): el mismo resultado que crear uno nuevo, uno por idioma y
// opciones, y la caché no crece sin fin.

describe('formateadores de Intl reutilizados', () => {
    it('devuelve el mismo formateador para el mismo idioma y opciones', () => {
        expect(numberFormat('es-CO', { style: 'currency', currency: 'COP' })).toBe(numberFormat('es-CO', { style: 'currency', currency: 'COP' }));
        expect(dateTimeFormat('es-CO', { timeZone: 'America/Bogota' })).toBe(dateTimeFormat('es-CO', { timeZone: 'America/Bogota' }));
        expect(relativeTimeFormat('es', { numeric: 'auto' })).toBe(relativeTimeFormat('es', { numeric: 'auto' }));
        expect(numberFormat('es-CO')).not.toBe(numberFormat('es-MX'));
        expect(numberFormat('es-CO', { maximumFractionDigits: 0 })).not.toBe(numberFormat('es-CO', { maximumFractionDigits: 2 }));
    });

    it('formatea igual que un formateador nuevo', () => {
        const options: Intl.NumberFormatOptions = { style: 'currency', currency: 'COP', maximumFractionDigits: 0 };
        expect(numberFormat('es-CO', options).format(1234567)).toBe(new Intl.NumberFormat('es-CO', options).format(1234567));
        const date = new Date('2026-12-14T15:30:00Z');
        const dateOptions: Intl.DateTimeFormatOptions = { dateStyle: 'medium', timeZone: 'America/Bogota' };
        expect(dateTimeFormat('es-CO', dateOptions).format(date)).toBe(new Intl.DateTimeFormat('es-CO', dateOptions).format(date));
    });

    it('formatear muchas veces no crea formateadores nuevos', () => {
        formatMoney(1000, 'COP');
        formatNumber(12);
        formatPercent(0.5);
        formatDate('2026-12-14T15:30:00Z');
        const size = intlCacheSize();
        for (let i = 0; i < 500; i++) {
            formatMoney(i * 1000, 'COP');
            formatNumber(i);
            formatPercent(i / 500);
            formatDate('2026-12-14T15:30:00Z');
        }
        expect(intlCacheSize()).toBe(size);
    });

    it('no crece sin fin con muchas opciones distintas', () => {
        for (let i = 0; i < 1000; i++) numberFormat('es-CO', { minimumIntegerDigits: (i % 21) + 1, maximumFractionDigits: i % 20 });
        expect(intlCacheSize()).toBeLessThanOrEqual(600);
    });

    it('un idioma inválido falla igual que antes y no se guarda', () => {
        const size = intlCacheSize();
        expect(() => numberFormat('xx-invalid-!!')).toThrow(RangeError);
        expect(intlCacheSize()).toBe(size);
    });
});
