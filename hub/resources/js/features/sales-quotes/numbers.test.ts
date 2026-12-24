import { describe, expect, it } from 'vitest';
import { editable, isNumber, readPercent, readPrice, readQuantity, shown, shownPrice, stored } from './numbers';

describe('números de un renglón', () => {
    it('una cantidad se lee con la coma y el punto de cada país', () => {
        const cases: Array<[string, string, string | null]> = [
            ['3', 'es-CO', '3'],
            ['2,5', 'es-CO', '2.5'],
            ['2.5', 'es-CO', '2.5'],
            ['2.5', 'es-MX', '2.5'],
            ['1.250', 'es-CO', '1250'],
            ['1,250', 'es-CO', '1.25'],
            ['1,250', 'es-MX', '1250'],
            ['1.250', 'es-MX', '1.25'],
            ['1.250,5', 'es-CO', '1250.5'],
            ['1,250.5', 'es-CO', '1250.5'],
            ['1.250.000', 'es-CO', '1250000'],
            ['12500', 'es-CO', '12500'],
            ['0,125', 'es-CO', '0.125'],
            ['0.125', 'es-CO', '0.125'],
            ['1/2', 'es-CO', '0.5'],
            ['2½', 'es-CO', '2.5'],
            [' 4 ', 'es-CO', '4'],
            ['12.', 'es-CO', '12'],
            ['007', 'es-CO', '7'],
            ['', 'es-CO', null],
            ['tres', 'es-CO', null],
            ['-2', 'es-CO', null],
            ['1.2.3', 'es-CO', null],
            ['1/0', 'es-CO', null],
        ];
        for (const [raw, locale, expected] of cases) expect([raw, locale, readQuantity(raw, locale)]).toEqual([raw, locale, expected]);
    });

    it('un precio pegado con su signo, su moneda y sus miles se entiende', () => {
        const cases: Array<[string, string | null]> = [
            ['$ 1.250.000', '1250000'],
            ['$1.250.000', '1250000'],
            ['1250000', '1250000'],
            ['1.250.000,50', '1250000.5'],
            ['COP 85.000', '85000'],
            ['85.000 COP', '85000'],
            ['US$ 99.90', '99.9'],
            ['Bs. 120', '120'],
            ['99,90', '99.9'],
            ['0', '0'],
            ['', null],
            ['por definir', null],
            ['-5000', null],
        ];
        for (const [raw, expected] of cases) expect([raw, readPrice(raw)]).toEqual([raw, expected]);
    });

    it('un porcentaje nunca tiene miles', () => {
        expect(['10', '12,5 %', '8.25', '100%', '1.000', 'diez'].map(readPercent)).toEqual(['10', '12.5', '8.25', '100', '1', null]);
    });

    it('se ve con los miles del país y se escribe encima sin ellos; leerlo otra vez da lo mismo', () => {
        expect(shownPrice('1250000', 'es-CO')).toBe('1.250.000');
        expect(shownPrice('85.5', 'es-CO')).toBe('85,50');
        expect(shown('2.5', 'es-CO')).toBe('2,5');
        expect(shown('dos', 'es-CO')).toBe('dos');
        for (const locale of ['es-CO', 'es-MX', 'es-VE']) {
            for (const value of ['1', '2.5', '1.25', '0.125', '1200', '1200.125', '999999.999']) {
                expect([locale, value, readQuantity(editable(value, locale), locale)]).toEqual([locale, value, value]);
                expect([locale, value, readQuantity(shown(value, locale), locale)]).toEqual([locale, value, value]);
            }
            for (const value of ['1', '85.5', '1250000', '1250000.55', '999']) {
                expect([locale, value, readPrice(editable(value, locale))]).toEqual([locale, value, value]);
                expect([locale, value, readPrice(shownPrice(value, locale))]).toEqual([locale, value, value]);
            }
        }
    });

    it('lo que manda el hub queda como se escribe', () => {
        expect([stored('1.000'), stored('2.500'), stored('1200000.00'), stored('0.00'), stored(null)]).toEqual(['1', '2.5', '1200000', '0', '']);
        expect([isNumber('2.5'), isNumber('2,5'), isNumber(''), isNumber('-1')]).toEqual([true, false, false, false]);
    });
});
