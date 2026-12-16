import { describe, expect, it } from 'vitest';
import { missingForReview, stepDone } from './wizard';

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

describe('asistente de campañas (0.61.0)', () => {
    it('dice qué le falta para revisar: primero a quién, después el mensaje', () => {
        expect(missingForReview(campaign())).toBe('audience');
        expect(missingForReview(campaign({ audience: { ...campaign().audience, all_contacts: true } }))).toBe('content');
        expect(missingForReview(campaign({ audience: { ...campaign().audience, segments_include: ['sg_1'] }, variants: [{ key: 'A', template_id: 'tpl_1', weight: 1 }] }))).toBeNull();
    });

    it('marca los pasos listos', () => {
        const ready = campaign({ audience: { ...campaign().audience, all_contacts: true }, template_id: 'tpl_1', send_mode: 'scheduled', send_at: null });
        expect(stepDone(ready, 'audience')).toBe(true);
        expect(stepDone(ready, 'content')).toBe(true);
        expect(stepDone(ready, 'schedule')).toBe(false);
        expect(stepDone(campaign(), 'schedule')).toBe(true);
        expect(stepDone(campaign(), 'review')).toBe(false);
    });
});
