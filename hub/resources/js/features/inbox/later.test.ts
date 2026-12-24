import { describe, expect, it } from 'vitest';
import { ApiError } from '@/lib/api';
import { eventLine } from './lib';
import { canScheduleDraft, customRange, editBody, hasLater, isLocalDateTime, laterRows, offeredPresets, refusalOf, reminderBody, scheduleBody, scheduledWhat, templateScheduleBody, whenBody, zonedLocal } from './later';
import type { ChatEvent } from './types';

describe('«Recuérdame» y «Enviar más tarde» (0.32.0, C7)', () => {
    it('elige la hora: una sugerida o la del campo si está completa', () => {
        expect(whenBody('tomorrow_9', '')).toEqual({ preset: 'tomorrow_9' });
        expect(whenBody('custom', '2026-12-11T15:30')).toEqual({ at: '2026-12-11T15:30' });
        expect(whenBody('custom', '2026-12-11')).toBeNull();
        expect(isLocalDateTime('2026-12-11T15:30')).toBe(true);
        expect(isLocalDateTime('11/12/2026 15:30')).toBe(false);
    });

    it('ofrece las horas que manda el hub: «Esta tarde» no sale si ya no queda tarde (0.88.0)', () => {
        const of = (...keys: string[]) => offeredPresets({ presets: keys.map((key) => ({ key, at: '', local: '' })) as never });
        expect(of('in_1h', 'this_afternoon', 'tomorrow_9', 'monday_9')).toEqual(['in_1h', 'this_afternoon', 'tomorrow_9', 'monday_9']);
        expect(of('in_1h', 'tomorrow_9', 'monday_9')).toEqual(['in_1h', 'tomorrow_9', 'monday_9']);
        // Mientras no se sabe, las que siempre están.
        expect(offeredPresets(undefined)).toEqual(['in_1h', 'tomorrow_9', 'monday_9']);
    });

    it('programa el archivo con su pie o el texto, y nada si el editor está vacío', () => {
        const when = { preset: 'in_1h' } as const;
        expect(scheduleBody({ text: '  Hola  ', uploadId: null, keepAi: false }, when)).toEqual({ preset: 'in_1h', type: 'text', text: 'Hola' });
        expect(scheduleBody({ text: '', uploadId: 'upl_1', keepAi: true }, when)).toEqual({ preset: 'in_1h', type: 'media', upload_id: 'upl_1', keep_ai: true });
        expect(scheduleBody({ text: 'Mira', uploadId: 'upl_1', keepAi: false }, when)).toEqual({ preset: 'in_1h', type: 'media', upload_id: 'upl_1', text: 'Mira' });
        expect(scheduleBody({ text: '   ', uploadId: null, keepAi: false }, when)).toBeNull();
    });

    it('una plantilla del diálogo sale a la misma hora; otro tipo no', () => {
        expect(templateScheduleBody({ type: 'template', template_id: 'tpl_1', variables: { nombre: 'Ana' } }, { at: '2026-12-14T09:00' })).toEqual({
            at: '2026-12-14T09:00',
            type: 'template',
            template_id: 'tpl_1',
            variables: { nombre: 'Ana' },
        });
        expect(templateScheduleBody({ type: 'text', text: 'Hola' }, { preset: 'in_1h' })).toBeNull();
    });

    it('el recordatorio manda la nota limpia o null', () => {
        expect(reminderBody({ preset: 'in_1h' }, true, '  Llamar  ')).toEqual({ preset: 'in_1h', cancel_on_reply: true, note: 'Llamar' });
        expect(reminderBody({ preset: 'in_1h' }, false, '   ').note).toBeNull();
        expect(reminderBody({ preset: 'in_1h' }, false, 'x'.repeat(300)).note).toHaveLength(200);
    });

    it('lee el rechazo del hub con su motivo y la oferta de plantilla', () => {
        const window = new ApiError(422, 'validation', 'A esa hora ya no se puede', {}, { message: 'A esa hora ya no se puede', reason: 'window', offer_template: true });
        expect(refusalOf(window)).toEqual({ message: 'A esa hora ya no se puede', reason: 'window', offer_template: true });
        expect(refusalOf(new ApiError(500, 'server', 'Falla', {}, null))).toBeNull();
        expect(refusalOf(new Error('x'))).toBeNull();
    });

    it('el campo de fecha va de ahora a 30 días en la hora del negocio', () => {
        const now = new Date('2026-12-10T15:00:00Z');
        expect(zonedLocal(now, 'America/Bogota')).toBe('2026-12-10T10:00');
        expect(customRange(now, 'America/Mexico_City', 30)).toEqual({ min: '2026-12-10T09:00', max: '2027-01-09T09:00' });
    });

    it('dice qué sale y cuándo aparece la barra o el botón', () => {
        expect(scheduledWhat({ type: 'template', text: '', file: null, template: 'Seguimiento' })).toEqual({ key: 'inbox.later.whatTemplate', values: { name: 'Seguimiento' } });
        expect(scheduledWhat({ type: 'media', text: '', file: { name: 'lista.pdf', kind: 'document' }, template: null }).key).toBe('inbox.later.whatFile');
        expect(scheduledWhat({ type: 'text', text: 'Hola', file: null, template: null })).toEqual({ key: 'inbox.later.whatText', values: { text: 'Hola' } });
        expect(hasLater({ reminders: [], scheduled: [] })).toBe(false);
        expect(hasLater(undefined)).toBe(false);
        // La barra cuenta mensajes y recordatorios para mostrar dos filas y «Ver N más» (0.59.0).
        expect(laterRows(undefined)).toBe(0);
        expect(laterRows({ reminders: [{}, {}] as never, scheduled: [{}] as never })).toBe(3);
        expect(canScheduleDraft({ note: false, canType: true, text: 'Hola', hasFile: false })).toBe(true);
        expect(canScheduleDraft({ note: true, canType: true, text: 'Hola', hasFile: false })).toBe(false);
        expect(canScheduleDraft({ note: false, canType: true, text: ' ', hasFile: true })).toBe(true);
        expect(canScheduleDraft({ note: false, canType: false, text: 'Hola', hasFile: false })).toBe(false);
    });

    it('la historia del chat dice quién programó y si uno no salió', () => {
        const base: ChatEvent = { id: 1, kind: 'scheduled', at: '2026-12-10T15:00:00Z', actor: { kind: 'user', name: 'Laura' }, data: { send_at: '2026-12-11T14:00:00Z' } };
        expect(eventLine(base)).toEqual({ key: 'inbox.timeline.scheduled', values: { name: 'Laura', when: '2026-12-11T14:00:00Z' } });
        expect(eventLine({ ...base, data: {} })).toBeNull();
        expect(eventLine({ ...base, kind: 'scheduled_failed', actor: { kind: 'system', name: null }, data: { reason: 'window_closed' } })).toEqual({ key: 'inbox.timeline.scheduledFailed', values: {} });
        // 0.84.0: el cliente escribió antes y no salió; dice de quién era.
        const replied: ChatEvent = { ...base, kind: 'scheduled_cancelled', actor: { kind: 'system', name: null }, data: { user: 'Laura' } };
        expect(eventLine(replied)).toEqual({ key: 'inbox.timeline.scheduledCancelled', values: { name: 'Laura' } });
        expect(eventLine({ ...replied, data: {} })).toEqual({ key: 'inbox.timeline.scheduledCancelledPlain', values: {} });
    });

    it('«No enviarlo si el cliente escribe antes» va con el texto, el archivo o la plantilla, y se cambia al editar (0.84.0)', () => {
        const when = { at: '2026-12-11T09:00', cancel_on_reply: true };
        expect(scheduleBody({ text: '¿Lo revisaste?', uploadId: null, keepAi: false }, when)).toEqual({ ...when, type: 'text', text: '¿Lo revisaste?' });
        expect(templateScheduleBody({ type: 'template', template_id: 'tpl_1' }, when)).toEqual({ ...when, type: 'template', template_id: 'tpl_1', variables: {} });

        const s = { type: 'text' as const, text: '¿Lo revisaste?', local: '2026-12-11T09:00', cancel_on_reply: true };
        expect(editBody(s, s.text, when)).toBeNull(); // nada cambió
        expect(editBody(s, s.text, { at: s.local })).toEqual({ cancel_on_reply: false });
        expect(editBody({ ...s, cancel_on_reply: false }, 'Otra cosa', when)).toEqual({ text: 'Otra cosa', cancel_on_reply: true });
    });
});
