import { describe, expect, it } from 'vitest';

import { adWindowLine } from './adWindow';

// La línea del panel del chat para la ventana gratis de los anuncios de clic a WhatsApp (0.45.0).
describe('adWindowLine', () => {
    const now = new Date('2026-11-17T15:00:00Z');

    it('sin datos o fuera de un anuncio no dice nada', () => {
        expect(adWindowLine(null, now)).toBeNull();
        expect(adWindowLine(undefined, now)).toBeNull();
    });

    it('antes de la primera respuesta dice hasta cuándo responder', () => {
        expect(adWindowLine({ free_until: null, reply_by: '2026-11-18T12:00:00Z', hours: 72 }, now))
            .toEqual({ kind: 'reply', at: '2026-11-18T12:00:00Z', hours: 72 });
    });

    it('con la ventana abierta dice hasta cuándo es gratis', () => {
        expect(adWindowLine({ free_until: '2026-11-20T09:00:00Z', reply_by: null, hours: 72 }, now))
            .toEqual({ kind: 'free', at: '2026-11-20T09:00:00Z', hours: 72 });
    });

    it('una ventana que ya pasó, o un plazo de respuesta vencido, no se muestra', () => {
        expect(adWindowLine({ free_until: '2026-11-17T14:59:00Z', reply_by: null, hours: 72 }, now)).toBeNull();
        expect(adWindowLine({ free_until: null, reply_by: '2026-11-17T14:00:00Z', hours: 72 }, now)).toBeNull();
    });
});
