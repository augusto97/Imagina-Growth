import type { CampaignDetail, ComplianceCheck } from './types';

/*
 * El asistente de campañas (0.61.0; cinco pasos desde la 0.62.0): qué paso ya está listo (para la barra de pasos) y qué
 * le falta a la campaña para poder revisarla. Antes, si la revisión fallaba porque faltaba la audiencia, «Revisar» se
 * quedaba cargando para siempre.
 */

/** Los cinco pasos: a quién → con qué empiezas → el mensaje → cuándo → revisar. */
export const STEPS = ['audience', 'content', 'message', 'schedule', 'review'] as const;
export type WizardStep = (typeof STEPS)[number];

/** El paso de la dirección (`?paso=`). `?paso=channel` (de antes) abre «¿Qué les dices?». */
export function stepFromParam(value: string | null): WizardStep {
    if (value === 'channel') return 'content';
    return STEPS.find((s) => s === value) ?? 'audience';
}

type Shape = Pick<CampaignDetail, 'audience' | 'template_id' | 'variants' | 'send_mode' | 'send_at' | 'compliance_check'>;

export function hasAudience(c: Pick<CampaignDetail, 'audience'>): boolean {
    return c.audience.all_contacts || c.audience.segments_include.length > 0;
}

export function hasMessage(c: Pick<CampaignDetail, 'template_id' | 'variants'>): boolean {
    return c.template_id !== null || c.variants.some((v) => v.template_id !== null && v.template_id !== '');
}

/** ¿Cada versión tiene su mensaje? Sin prueba A/B, la única. */
export function messagesComplete(c: Pick<CampaignDetail, 'template_id' | 'variants'>): boolean {
    if (c.variants.length === 0) return c.template_id !== null;
    return c.variants.every((v) => v.template_id !== null && v.template_id !== '');
}

/** ¿El paso ya tiene lo suyo? La revisión, cuando ya se corrió y no bloquea nada. */
export function stepDone(c: Shape, step: WizardStep): boolean {
    switch (step) {
        case 'audience':
            return hasAudience(c);
        case 'content':
            return hasMessage(c);
        case 'message':
            return messagesComplete(c);
        case 'schedule':
            return c.send_mode === 'now' || c.send_at !== null;
        case 'review':
            return c.compliance_check !== null && c.compliance_check.channel_available && willReceive(c.compliance_check) > 0 && (c.compliance_check.template_issues ?? []).length === 0 && (c.compliance_check.message_issues ?? []).length === 0;
    }
}

/**
 * El primer paso que impide revisar la campaña, o null si se puede revisar: sin audiencia, sin mensaje (se elige en
 * «¿Qué les dices?») o con una versión de la prueba A/B sin el suyo (se completa en «Tu mensaje»).
 */
export function missingForReview(c: Shape): Extract<WizardStep, 'audience' | 'content' | 'message'> | null {
    if (!hasAudience(c)) return 'audience';
    if (!hasMessage(c)) return 'content';
    if (!messagesComplete(c)) return 'message';
    return null;
}

/** Cuántas personas la reciben, a su hora o más tarde. Una revisión guardada antes de la 0.84.0 no lo trae: se calcula. */
export function willReceive(c: Pick<ComplianceCheck, 'will_receive' | 'will_send' | 'deferred' | 'holdout'>): number {
    return c.will_receive ?? Math.max(0, c.will_send + c.deferred.reduce((sum, d) => sum + d.count, 0) - c.holdout);
}

/** El mensaje que se ve en la vista previa: el de la campaña o, con prueba A/B, el de la primera variante que tenga uno. */
export function messageTemplateId(c: Pick<CampaignDetail, 'template_id' | 'variants'>): string | null {
    if (c.template_id) return c.template_id;
    return c.variants.find((v) => v.template_id !== null && v.template_id !== '')?.template_id ?? null;
}
