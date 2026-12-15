import type { CampaignOptions, TemplateIssue } from './types';

/* La campaña de WhatsApp sin salir del asistente (0.28.0, revisión de módulos M5): lógica pura con pruebas. */

type Option = CampaignOptions['templates'][number];

/** «Usar una aprobada» o «Escribir uno nuevo» en el paso «¿Qué les dices?». */
export type WaContentMode = 'approved' | 'write';

export function isApproved(template: Pick<Option, 'wa_status'> | undefined): boolean {
    return template?.wa_status === 'APPROVED';
}

/**
 * Con qué se abre el paso: si la campaña ya tiene un mensaje, el modo de ese mensaje (aprobado o
 * por escribir); si no, «Usar una aprobada» cuando hay alguna y «Escribir uno nuevo» cuando no.
 */
export function initialWaMode(templates: Option[], currentId: string | null): WaContentMode {
    // Uno que todavía no está en las opciones (recién creado) se sigue escribiendo.
    if (currentId) return isApproved(templates.find((tpl) => tpl.id === currentId)) ? 'approved' : 'write';
    return templates.some(isApproved) ? 'approved' : 'write';
}

/**
 * Una campaña siempre es de marketing (pide consentimiento y lleva la baja): se ofrecen solo las plantillas de
 * marketing del canal y, si ya estaba elegida, la actual. Un aviso al equipo o la confirmación de una cita no son
 * campañas.
 */
export function marketingChoices(templates: Option[], currentId: string | null): Option[] {
    return templates.filter((tpl) => tpl.category === 'marketing' || tpl.id === currentId);
}

/** Lo que se ofrece en «Usar una aprobada»: las aprobadas por Meta y, si ya estaba elegida, la actual. */
export function approvedChoices(templates: Option[], currentId: string | null): Option[] {
    return templates.filter((tpl) => isApproved(tpl) || tpl.id === currentId);
}

/**
 * El mensaje que edita «Escribir uno nuevo»: el de la campaña si todavía no está aprobado; uno
 * aprobado no se toca desde aquí (se escribe uno nuevo).
 */
export function draftTemplateId(templates: Option[], currentId: string | null): string | null {
    if (!currentId) return null;
    return isApproved(templates.find((tpl) => tpl.id === currentId)) ? null : currentId;
}

/** Lo único que falta es que Meta apruebe: la campaña puede quedar esperando y programarse sola. */
export function waitsOnlyForMeta(channel: string, issues: Pick<TemplateIssue, 'code'>[]): boolean {
    return channel === 'whatsapp' && issues.length > 0 && issues.every((issue) => issue.code === 'pending');
}
