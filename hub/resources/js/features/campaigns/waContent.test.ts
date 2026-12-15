import { describe, expect, it } from 'vitest';
import { composeFrom } from './WaCampaignMessage';
import { approvedChoices, draftTemplateId, initialWaMode, marketingChoices, waitsOnlyForMeta } from './waContent';

const tpl = (id: string, wa_status: string | null) => ({ id, name: id, channel: 'whatsapp' as const, category: 'marketing', subject: null, status: 'draft', wa_status });

describe('la campaña de WhatsApp sin salir del asistente (M5)', () => {
    const approved = tpl('tpl_ok', 'APPROVED');
    const pending = tpl('tpl_pend', 'PENDING');
    const loose = tpl('tpl_new', null);

    it('abre en «Usar uno aprobado» si hay alguno y en «Escribir uno nuevo» si no', () => {
        expect(initialWaMode([approved, loose], null)).toBe('approved');
        expect(initialWaMode([pending, loose], null)).toBe('write');
        expect(initialWaMode([], null)).toBe('write');
    });

    it('con un mensaje ya elegido, abre en su modo', () => {
        expect(initialWaMode([approved, pending], 'tpl_pend')).toBe('write');
        expect(initialWaMode([approved, pending], 'tpl_ok')).toBe('approved');
        // Recién creado: todavía no está en las opciones, se sigue escribiendo.
        expect(initialWaMode([approved], 'tpl_recien')).toBe('write');
    });

    it('ofrece solo las aprobadas y la que ya estaba elegida', () => {
        expect(approvedChoices([approved, pending, loose], null).map((t) => t.id)).toEqual(['tpl_ok']);
        expect(approvedChoices([approved, pending, loose], 'tpl_pend').map((t) => t.id)).toEqual(['tpl_ok', 'tpl_pend']);
    });

    it('una campaña solo ofrece plantillas de marketing, más la que ya estaba elegida', () => {
        const team = { ...tpl('tpl_team', null), channel: 'whatsapp' as const, category: 'transactional' };
        const visit = { ...tpl('tpl_visit', 'APPROVED'), category: 'utility' };
        expect(marketingChoices([approved, team, visit], null).map((t) => t.id)).toEqual(['tpl_ok']);
        expect(marketingChoices([approved, team, visit], 'tpl_visit').map((t) => t.id)).toEqual(['tpl_ok', 'tpl_visit']);
    });

    it('escribir uno nuevo nunca edita uno aprobado', () => {
        expect(draftTemplateId([approved, pending], 'tpl_ok')).toBeNull();
        expect(draftTemplateId([approved, pending], 'tpl_pend')).toBe('tpl_pend');
        expect(draftTemplateId([approved], 'tpl_recien')).toBe('tpl_recien');
        expect(draftTemplateId([approved], null)).toBeNull();
    });

    it('puede esperar a Meta solo si lo único que falta es la aprobación', () => {
        expect(waitsOnlyForMeta('whatsapp', [{ code: 'pending' }, { code: 'pending' }])).toBe(true);
        expect(waitsOnlyForMeta('whatsapp', [{ code: 'pending' }, { code: 'rejected' }])).toBe(false);
        expect(waitsOnlyForMeta('whatsapp', [{ code: 'not_linked' }])).toBe(false);
        expect(waitsOnlyForMeta('whatsapp', [])).toBe(false);
        expect(waitsOnlyForMeta('email', [{ code: 'pending' }])).toBe(false);
    });

    it('el WhatsApp de una campaña siempre es de marketing', () => {
        expect(composeFrom(null)).toEqual({ body_text: '', category: 'marketing', wa_compose: { footer: null, buttons: [] } });
        expect(composeFrom({ body_text: 'Hola {{ contacto.nombre }}', wa_compose: { footer: 'Responde BAJA', buttons: [] } }).category).toBe('marketing');
    });
});
