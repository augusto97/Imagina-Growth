import { describe, expect, it } from 'vitest';
import { shortDateTime } from './dates';

describe('shortDateTime (columna «Próxima cita» de Personas)', () => {
    const now = new Date('2026-12-15T15:00:00Z');

    it('sin el año si es el de hoy, en la zona del negocio', () => {
        const text = shortDateTime('2026-12-19T15:15:00Z', 'es-CO', 'America/Bogota', now);
        expect(text).toContain('19');
        expect(text).toContain('dic');
        expect(text).toContain('10:15');
        expect(text).not.toContain('2026');
    });

    it('con el año si es otro, y una raya si no hay fecha', () => {
        expect(shortDateTime('2027-01-05T15:00:00Z', 'es-CO', 'America/Bogota', now)).toContain('2027');
        // El 1 de enero a las 3:00 UTC todavía es 31 de diciembre en Bogotá: es de este año.
        expect(shortDateTime('2027-01-01T03:00:00Z', 'es-CO', 'America/Bogota', now)).not.toContain('2027');
        expect(shortDateTime(null)).toBe('—');
        expect(shortDateTime('no-es-fecha')).toBe('—');
    });
});
