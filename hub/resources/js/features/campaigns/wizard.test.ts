import { describe, expect, it } from 'vitest';
import { messageTemplateId, messagesComplete, missingForReview, STEPS, stepDone, stepFromParam } from './wizard';

type Shape = Parameters<typeof stepDone>[0];

function campaign(over: Partial<Shape> = {}): Shape {
    return {
        audience: { segments_include: [], segments_exclude: [], all_contacts: false, rules_include: [], rules_exclude: [] },
        template_id: null,
        variants: [],
        send_mode: 'now',
        send_at: null,
        compliance_check: null,
        ...over,
    };
}

describe('asistente de campañas (0.61.0; cinco pasos desde la 0.62.0)', () => {
    it('cinco pasos: a quién → con qué empiezas → el mensaje → cuándo → revisar', () => {
        expect(STEPS).toEqual(['audience', 'content', 'message', 'schedule', 'review']);
        // El enlace de antes (`?paso=channel`) abre «¿Qué les dices?».
        expect(stepFromParam('channel')).toBe('content');
        expect(stepFromParam('message')).toBe('message');
        expect(stepFromParam(null)).toBe('audience');
        expect(stepFromParam('otro')).toBe('audience');
    });

    it('dice qué le falta para revisar: primero a quién, después el mensaje y que cada versión tenga el suyo', () => {
        const everyone = { ...campaign().audience, all_contacts: true };
        expect(missingForReview(campaign())).toBe('audience');
        expect(missingForReview(campaign({ audience: everyone }))).toBe('content');
        expect(missingForReview(campaign({ audience: { ...campaign().audience, segments_include: ['sg_1'] }, variants: [{ key: 'A', template_id: 'tpl_1', weight: 1 }] }))).toBeNull();
        const half = campaign({
            audience: everyone,
            variants: [
                { key: 'A', template_id: 'tpl_1', weight: 1 },
                { key: 'B', template_id: '', weight: 1 },
            ],
        });
        expect(messagesComplete(half)).toBe(false);
        expect(missingForReview(half)).toBe('message');
        expect(messagesComplete(campaign({ template_id: 'tpl_1' }))).toBe(true);
        expect(messagesComplete(campaign())).toBe(false);
    });

    it('marca los pasos listos', () => {
        const ready = campaign({ audience: { ...campaign().audience, all_contacts: true }, template_id: 'tpl_1', send_mode: 'scheduled', send_at: null });
        expect(stepDone(ready, 'audience')).toBe(true);
        expect(stepDone(ready, 'content')).toBe(true);
        expect(stepDone(ready, 'message')).toBe(true);
        expect(stepDone(campaign(), 'message')).toBe(false);
        expect(stepDone(ready, 'schedule')).toBe(false);
        expect(stepDone(campaign(), 'schedule')).toBe(true);
        expect(stepDone(campaign(), 'review')).toBe(false);
    });

    it('elige el mensaje de la vista previa: el de la campaña o la primera variante con uno', () => {
        expect(messageTemplateId(campaign({ template_id: 'tpl_1' }))).toBe('tpl_1');
        const ab = campaign({
            variants: [
                { key: 'A', template_id: '', weight: 1 },
                { key: 'B', template_id: 'tpl_2', weight: 1 },
            ],
        });
        expect(messageTemplateId(ab)).toBe('tpl_2');
        expect(messageTemplateId(campaign())).toBeNull();
    });
});
