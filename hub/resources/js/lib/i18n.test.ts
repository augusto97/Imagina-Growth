import { describe, expect, it } from 'vitest';
import i18n, { singlePeriod } from './i18n';

describe('textos', () => {
    it('una frase que termina en una hora lleva un solo punto', () => {
        expect(singlePeriod('La guardamos hasta las 2:53 p. m.. Cópialo.')).toBe('La guardamos hasta las 2:53 p. m. Cópialo.');
        expect(singlePeriod('Se puede desde el 5 de ene, 9:00 a. m..')).toBe('Se puede desde el 5 de ene, 9:00 a. m.');
        expect(singlePeriod('Desde las 9:00 a. m...')).toBe('Desde las 9:00 a. m...');
        i18n.addResource('es-CO', 'translation', 'prueba.hora', 'Hasta las {{time}}.');
        expect(i18n.t('prueba.hora', { time: '3:00 p. m.' })).toBe('Hasta las 3:00 p. m.');
    });
});
