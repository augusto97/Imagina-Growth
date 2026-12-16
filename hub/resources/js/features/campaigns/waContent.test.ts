import { describe, expect, it } from 'vitest';
import { waitsOnlyForMeta } from './waContent';

describe('la campaña de WhatsApp que espera a Meta (M5)', () => {
    it('puede esperar a Meta solo si lo único que falta es la aprobación', () => {
        expect(waitsOnlyForMeta('whatsapp', [{ code: 'pending' }, { code: 'pending' }])).toBe(true);
        expect(waitsOnlyForMeta('whatsapp', [{ code: 'pending' }, { code: 'rejected' }])).toBe(false);
        expect(waitsOnlyForMeta('whatsapp', [{ code: 'not_linked' }])).toBe(false);
        expect(waitsOnlyForMeta('whatsapp', [])).toBe(false);
        expect(waitsOnlyForMeta('email', [{ code: 'pending' }])).toBe(false);
    });
});
