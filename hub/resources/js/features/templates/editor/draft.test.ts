import { describe, expect, it } from 'vitest';
import type { TemplateDetail } from '../api';
import { draftDirty, initialWaMode, toDraft, toInput } from './draft';

/* El borrador del editor, compartido entre Plantillas y el paso «Tu mensaje» de las campañas (0.62.0). */

function detail(over: Partial<TemplateDetail> = {}): TemplateDetail {
    return {
        id: 'tpl_1',
        channel: 'whatsapp',
        name: 'Oferta',
        category: 'marketing',
        subject: null,
        excerpt: null,
        status: 'draft',
        library_key: null,
        wa_template_name: null,
        wa_status: null,
        wa_rejected_reason: null,
        created_at: null,
        updated_at: null,
        preheader: null,
        body_mjml: null,
        body_html: null,
        body_text: 'Hola {{ contacto.nombre }}',
        sms_allow_multipart: false,
        sms_limits: null,
        editor_state: null,
        wa_template_id: null,
        variables: {},
        wa_compose: null,
        wa_numbers: null,
        checks: [],
        ...over,
    };
}

describe('el borrador del editor', () => {
    it('llena lo que falta con vacíos y sin pie ni botones', () => {
        const d = toDraft(detail());
        expect(d.subject).toBe('');
        expect(d.wa_compose).toEqual({ footer: null, buttons: [] });
        // Una lista vacía de PHP llega como []: queda como objeto.
        expect(toDraft(detail({ variables: [] as unknown as TemplateDetail['variables'] })).variables).toEqual({});
    });

    it('guarda solo lo de cada canal', () => {
        const d = toDraft(detail({ subject: 'Hola', body_html: '<p>x</p>' }));
        expect(Object.keys(toInput(d, 'email', 'write')).sort()).toEqual(['body_html', 'body_mjml', 'category', 'editor_state', 'name', 'preheader', 'subject']);
        expect(toInput(d, 'sms', 'write')).toEqual({ name: 'Oferta', category: 'marketing', body_text: 'Hola {{ contacto.nombre }}', sms_allow_multipart: false });
        // Una aprobada en Meta se guarda sin texto propio, con su mapeo.
        expect(toInput({ ...d, wa_template_id: 'wat_1' }, 'whatsapp', 'approved')).toEqual({ name: 'Oferta', category: 'marketing', body_text: null, wa_template_id: 'wat_1', variables: {} });
        expect(toInput(d, 'whatsapp', 'write').wa_compose).toEqual({ footer: null, buttons: [] });
    });

    it('abre como «aprobada» la enlazada sin texto y como «escribir» lo demás', () => {
        expect(initialWaMode({ wa_template_id: 'wat_1', body_text: '  ' })).toBe('approved');
        expect(initialWaMode({ wa_template_id: 'wat_1', body_text: 'Hola' })).toBe('write');
        expect(initialWaMode({ wa_template_id: null, body_text: null })).toBe('write');
    });

    it('sabe si hay cambios sin guardar', () => {
        const d = toDraft(detail());
        expect(draftDirty(d, { ...d })).toBe(false);
        expect(draftDirty({ ...d, body_text: 'Otro' }, d)).toBe(true);
    });
});
