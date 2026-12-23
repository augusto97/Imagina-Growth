import { describe, expect, it } from 'vitest';
import { formatDate, formatMoney, formatNumber, formatPercent } from './format';
import { dateTimeFormat, intlCacheSize, keepTime, numberFormat, relativeTimeFormat } from './intlCache';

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

describe('una hora no se parte en dos renglones (0.84.0)', () => {
    const NB = '\u00a0';
    const at = new Date('2026-12-14T19:05:00Z');

    it('la hora, la «p.» y la «m.» van pegadas; lo demás de la fecha sigue pudiendo bajar', () => {
        expect(keepTime('4 de ene de 2027, 2:00 p. m.')).toBe(`4 de ene de 2027, 2:00${NB}p.${NB}m.`);
        expect(keepTime('de 9 a. m. a 12 p. m.')).toBe(`de 9${NB}a.${NB}m. a 12${NB}p.${NB}m.`);
        expect(keepTime('15:30')).toBe('15:30');
        const zone: Intl.DateTimeFormatOptions = { timeZone: 'America/Bogota', hour: 'numeric', minute: '2-digit' };
        expect(dateTimeFormat('es-CO', zone).format(at)).toBe(`2:05${NB}p.${NB}m.`);
        expect(dateTimeFormat('es-CO', { ...zone, day: 'numeric', month: 'short' }).format(at)).toMatch(/^14 de dic, 2:05\u00a0p\.\u00a0m\.$/);
        // Sin hora no cambia nada, y las partes de una hora siguen siendo las de `Intl`.
        expect(dateTimeFormat('es-CO', { day: 'numeric', month: 'long' }).format(at)).toBe('14 de diciembre');
        expect(dateTimeFormat('es-CO', zone).formatToParts(at).find((p) => p.type === 'hour')?.value).toBe('2');
    });

    it('ninguna pantalla escribe una hora con su propio formateador: todas usan `dateTimeFormat`', () => {
        const files = import.meta.glob<string>(['/resources/js/**/*.{ts,tsx}', '!**/*.test.{ts,tsx}', '!/resources/js/lib/intlCache.ts'], { query: '?raw', import: 'default', eager: true });
        const own = Object.entries(files).flatMap(([file, code]) =>
            [...code.matchAll(/new Intl\.DateTimeFormat\([^;]*?\bhour:[^;]*?;|toLocaleTimeString\(/g)]
                // Las que leen partes o van en 24 horas son cuentas, no texto para una persona.
                .filter(([call]) => !call.includes('formatToParts') && !call.includes("'h23'"))
                .map(([call]) => `${file}: ${call.slice(0, 80)}`),
        );
        expect(own).toEqual([]);
    });
});
