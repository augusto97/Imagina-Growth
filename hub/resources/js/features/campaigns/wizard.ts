import type { CampaignDetail } from './types';

/*
 * El asistente de campañas (0.61.0): qué paso ya está listo (para la barra de pasos) y qué le falta a la campaña para
 * poder revisarla. Antes, si la revisión fallaba porque faltaba la audiencia, «Revisar» se quedaba cargando para siempre.
 */

export type WizardStep = 'audience' | 'content' | 'schedule' | 'review';

type Shape = Pick<CampaignDetail, 'audience' | 'template_id' | 'variants' | 'send_mode' | 'send_at' | 'compliance_check'>;

export function hasAudience(c: Pick<CampaignDetail, 'audience'>): boolean {
    return c.audience.all_contacts || c.audience.segments_include.length > 0;
}

export function hasMessage(c: Pick<CampaignDetail, 'template_id' | 'variants'>): boolean {
    return c.template_id !== null || c.variants.some((v) => v.template_id !== null && v.template_id !== '');
}

/** ¿El paso ya tiene lo suyo? La revisión, cuando ya se corrió y no bloquea nada. */
export function stepDone(c: Shape, step: WizardStep): boolean {
    switch (step) {
        case 'audience':
            return hasAudience(c);
        case 'content':
            return hasMessage(c);
        case 'schedule':
            return c.send_mode === 'now' || c.send_at !== null;
        case 'review':
            return c.compliance_check !== null && c.compliance_check.channel_available && c.compliance_check.will_send > 0 && (c.compliance_check.template_issues ?? []).length === 0;
    }
}

/** El primer paso que impide revisar la campaña (sin audiencia o sin mensaje), o null si se puede revisar. */
export function missingForReview(c: Shape): Extract<WizardStep, 'audience' | 'content'> | null {
    if (!hasAudience(c)) return 'audience';
    if (!hasMessage(c)) return 'content';
    return null;
}

/** El mensaje que se ve en la vista previa: el de la campaña o, con prueba A/B, el de la primera variante que tenga uno. */
export function messageTemplateId(c: Pick<CampaignDetail, 'template_id' | 'variants'>): string | null {
    if (c.template_id) return c.template_id;
    return c.variants.find((v) => v.template_id !== null && v.template_id !== '')?.template_id ?? null;
}
