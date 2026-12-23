import { describe, expect, it } from 'vitest';
import { waLanguageName } from './waLanguage';

describe('el idioma de una plantilla de Meta', () => {
    it('sale en palabras; uno que no se reconoce, con su código', () => {
        expect(waLanguageName('es_CO')).toBe('Español (Colombia)');
        expect(waLanguageName('es')).toBe('Español');
        expect(waLanguageName('pt_BR')).toBe('Portugués de Brasil');
        expect(waLanguageName('zz_ZZ_x')).toBe('zz_ZZ_x');
    });
});
