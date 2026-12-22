import { describe, expect, it } from 'vitest';
import { moneyText, parseAmount, parseDecimal, parseMoney, parseNumber } from './money';

describe('montos escritos a mano', () => {
    it('«850.000» son ochocientos cincuenta mil, con punto, coma, signo o espacios', () => {
        for (const raw of ['850.000', '850,000', '850000', '$ 850.000', '850.000,00', '850,000.00', '850.000.']) expect(parseMoney(raw)).toBe(850000);
        expect(parseMoney('1.250.000,50')).toBe(1250000.5);
        expect(parseMoney('1,250,000.50')).toBe(1250000.5);
    });

    it('los decimales de una moneda como el dólar siguen siendo decimales', () => {
        expect(parseMoney('99.90')).toBe(99.9);
        expect(parseMoney('99,9')).toBe(99.9);
        expect(parseMoney('0.500')).toBe(0.5);
    });

    it('cero vale donde se permite y no en un cobro; lo que no es un monto es null', () => {
        expect(parseMoney('0')).toBe(0);
        expect(parseAmount('0')).toBeNull();
        for (const bad of ['', '-5', 'cien', '1.2.3', '1e5', '1.250.00']) expect(parseMoney(bad)).toBeNull();
    });

    it('un porcentaje nunca lee miles', () => {
        expect(parseDecimal('12,5')).toBe(12.5);
        expect(parseDecimal('12.500')).toBe(12.5);
        expect(parseDecimal('1.2.3')).toBeNull();
    });

    it('lo guardado vuelve al campo sin cambiar de valor', () => {
        for (const stored of ['850000.00', 850000, '99.90', 0, 12.345, -5000]) {
            const text = moneyText(stored);
            const read = text.startsWith('-') ? -(parseNumber(text.slice(1)) ?? NaN) : parseNumber(text);
            expect(read).toBe(Number(stored));
        }
        expect(moneyText(null)).toBe('');
    });
});
