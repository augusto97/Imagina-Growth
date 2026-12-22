import type { TemplateCategory, TemplateDetail, TemplateInput, WaCompose, WaVariables } from '../api';

/*
 * Lo que se edita de una plantilla (0.62.0: compartido entre el editor de Plantillas y el paso «Tu mensaje» del
 * asistente de campañas). Lógica pura: del detalle al borrador y del borrador a lo que se guarda.
 */

export interface Draft {
    name: string;
    category: TemplateCategory;
    subject: string;
    preheader: string;
    body_mjml: string | null;
    body_html: string | null;
    body_text: string;
    sms_allow_multipart: boolean;
    editor_state: string | null;
    wa_template_id: string | null;
    variables: WaVariables;
    wa_compose: WaCompose;
}

/** WhatsApp: escribir el mensaje (y enviarlo a Meta) o usar una plantilla que ya está aprobada en Meta. */
export type WaMode = 'write' | 'approved';

/** Pie y botones vacíos (el mismo valor de `EMPTY_COMPOSE` del editor de WhatsApp). */
const NO_COMPOSE: WaCompose = { footer: null, buttons: [] };

export function toDraft(t: TemplateDetail): Draft {
    return {
        name: t.name,
        category: t.category,
        subject: t.subject ?? '',
        preheader: t.preheader ?? '',
        body_mjml: t.body_mjml,
        body_html: t.body_html,
        body_text: t.body_text ?? '',
        sms_allow_multipart: t.sms_allow_multipart,
        editor_state: t.editor_state,
        wa_template_id: t.wa_template_id,
        variables: Array.isArray(t.variables) ? {} : t.variables,
        wa_compose: t.wa_compose ?? NO_COMPOSE,
    };
}

/** Con lo guardado (`saved`), una escrita aquí solo manda su enlace con Meta si cambió: si no, lo devolvería al de antes (0.78.0). */
export function toInput(d: Draft, channel: TemplateDetail['channel'], waMode: WaMode, saved?: Draft): TemplateInput {
    const common = { name: d.name, category: d.category };
    if (channel === 'email') return { ...common, subject: d.subject, preheader: d.preheader, body_mjml: d.body_mjml, body_html: d.body_html, editor_state: d.editor_state };
    if (channel === 'sms') return { ...common, body_text: d.body_text, sms_allow_multipart: d.sms_allow_multipart };
    if (waMode === 'approved') return { ...common, body_text: null, wa_template_id: d.wa_template_id, variables: d.variables };
    const link = saved?.wa_template_id === d.wa_template_id ? {} : { wa_template_id: d.wa_template_id, variables: d.variables };
    return { ...common, body_text: d.body_text, wa_compose: d.wa_compose, ...link };
}

/** Una de WhatsApp enlazada a una aprobada y sin texto propio se edita como «aprobada» (el mapeo de variables). */
export function initialWaMode(t: Pick<TemplateDetail, 'wa_template_id' | 'body_text'>): WaMode {
    return t.wa_template_id !== null && (t.body_text ?? '').trim() === '' ? 'approved' : 'write';
}

/** ¿Hay cambios sin guardar? */
export function draftDirty(draft: Draft, saved: Draft): boolean {
    return JSON.stringify(draft) !== JSON.stringify(saved);
}
