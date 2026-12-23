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

    it('un conteo grande lleva su separador de miles; lo que ya viene escrito y los años quedan igual (0.84.0)', () => {
        i18n.addResource('es-CO', 'translation', 'prueba.gente_one', '{{count}} cliente en {{year}}');
        i18n.addResource('es-CO', 'translation', 'prueba.gente_other', '{{count}} clientes en {{year}}');
        expect(i18n.t('prueba.gente', { count: 1579, year: 2026 })).toBe('1.579 clientes en 2026');
        expect(i18n.t('prueba.gente', { count: 1, year: 2026 })).toBe('1 cliente en 2026');
        expect(i18n.t('prueba.gente', { count: 1579, year: 2026, lng: 'es-MX' })).toBe('1,579 clientes en 2026');
        i18n.addResource('es-CO', 'translation', 'prueba.escrito', 'Van {{count}}');
        expect(i18n.t('prueba.escrito', { count: '1.579' as unknown as number })).toBe('Van 1.579');
    });
});
