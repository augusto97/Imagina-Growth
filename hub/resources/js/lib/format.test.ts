import { afterEach, describe, expect, it } from 'vitest';
import { formatChange, formatDate, formatDateTime, formatEstimate, formatMoney, formatNumber, formatPeriod, formatRelative, setBusinessTimeZone, tightCurrency } from './format';

const SPACES = new RegExp('[' + String.fromCharCode(160, 8239) + ']', 'g');
const nbsp = (s: string) => s.replace(SPACES, ' ');

describe('formatos', () => {
    it('muestra COP sin decimales y MXN con dos', () => {
        expect(nbsp(formatMoney('1532000000.00', 'COP', 'es-CO'))).toBe('$1.532.000.000');
        expect(nbsp(formatMoney('282000.50', 'COP', 'es-CO'))).toBe('$282.001');
        expect(nbsp(formatMoney('1234.5', 'MXN', 'es-MX'))).toBe('$1,234.50');
        expect(nbsp(formatMoney(null, 'USD', 'es-CO'))).toContain('0,00');
    });

    it('pega el símbolo a la cifra, como el hub (E21)', () => {
        const nb = String.fromCharCode(160);
        expect(tightCurrency(`$${nb}954.273`)).toBe('$954.273');
        expect(tightCurrency(`-$${nb}5.000`)).toBe('-$5.000');
        expect(tightCurrency(`US$${nb}0,15`)).toBe('US$0,15');
        expect(tightCurrency(`COP${nb}5.000`)).toBe(`COP${nb}5.000`);
        expect(formatMoney('954273', 'COP', 'es-CO')).toBe('$954.273');
    });

    it('formatea números y fechas en español', () => {
        expect(formatNumber(10000, 'es-CO')).toBe('10.000');
        expect(formatDate('2024-11-18', 'es-CO')).toMatch(/18 de nov\.? de 2024/);
        expect(formatDate(null)).toBe('—');
        expect(formatDateTime('2026-11-17T23:05:00Z', 'es-CO', 'America/Bogota')).toMatch(/17 de nov\.? de 2026.*6:05/);
    });

    describe('la hora del negocio (R29)', () => {
        afterEach(() => setBusinessTimeZone(undefined));

        it('es la de toda fecha que no pida otra, esté donde esté quien la mira', () => {
            setBusinessTimeZone('Asia/Tokyo');
            expect(formatDateTime('2026-11-17T23:05:00Z', 'es-CO')).toMatch(/18 de nov\.? de 2026.*8:05/);
            expect(formatDate('2026-11-17T23:05:00Z', 'es-CO')).toMatch(/18 de nov/);
            expect(formatDateTime('2026-11-17T23:05:00Z', 'es-CO', 'America/Bogota')).toMatch(/17 de nov\.? de 2026.*6:05/);
        });

        it('un día sin hora es ese día en cualquier zona', () => {
            for (const zone of ['America/Tijuana', 'America/Caracas', 'Europe/Madrid', 'Asia/Tokyo']) {
                setBusinessTimeZone(zone);
                expect(formatDate('2026-11-18', 'es-CO')).toMatch(/18 de nov/);
            }
        });
    });

    it('expresa tiempos relativos', () => {
        const now = new Date('2026-11-18T12:00:00Z');
        expect(formatRelative('2026-11-18T11:55:00Z', 'es-CO', now)).toBe('hace 5 minutos');
        expect(formatRelative('2026-11-15T12:00:00Z', 'es-CO', now)).toBe('hace 3 días');
        expect(formatRelative(undefined)).toBe('—');
        // Fechas sin zona de la base: son UTC, no la hora local del navegador.
        expect(formatRelative('2026-11-18 11:00:00', 'es-CO', now)).toBe('hace 1 hora');
    });
});

describe('los cambios (0.84.0, R36)', () => {
    it('llevan su signo, con el menos de verdad, y uno que se redondea a cero no lleva ninguno', () => {
        expect(nbsp(formatChange(0.52, 'es-CO')).replace(' ', '')).toBe('+52%');
        expect(nbsp(formatChange(-0.417, 'es-CO')).replace(' ', '')).toBe('−42%');
        expect(nbsp(formatChange(-0.417, 'es-CO', 1)).replace(' ', '')).toBe('−41,7%');
        expect(nbsp(formatChange(-0.002, 'es-CO')).replace(' ', '')).toBe('0%');
    });
});

describe('estimados redondos (0.33.0, R13)', () => {
    it('dos cifras significativas en corto, con el símbolo pegado', () => {
        expect(nbsp(formatEstimate(2345678, 'COP', 'es-CO'))).toBe('$2,3 M');
        expect(nbsp(formatEstimate('87450.00', 'COP', 'es-CO'))).toBe('$87 k');
        expect(nbsp(formatEstimate(12.49, 'USD', 'es-CO'))).toBe('US$12');
        expect(nbsp(formatEstimate('no es número', 'COP', 'es-CO'))).toBe('$0');
    });
});

describe('el mes en palabras (0.34.0, A13)', () => {
    it('dice «diciembre de 2026», nunca «2026-12»', () => {
        expect(formatPeriod('2026-12', 'es-CO')).toBe('diciembre de 2026');
        expect(formatPeriod('2027-01', 'es-MX')).toBe('enero de 2027');
    });

    it('deja igual lo que no es un mes y da «—» sin periodo', () => {
        expect(formatPeriod('2026-13', 'es-CO')).toBe('2026-13');
        expect(formatPeriod('Q4', 'es-CO')).toBe('Q4');
        expect(formatPeriod(null, 'es-CO')).toBe('—');
    });
});
