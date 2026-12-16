import type { TemplateIssue } from './types';

/*
 * La campaña de WhatsApp en la revisión (0.28.0, revisión de módulos M5): lógica pura con pruebas. Desde la 0.62.0 el
 * mensaje se escribe en el paso «Tu mensaje» (`MessageEditor`), con el mismo editor de Plantillas.
 */

/** Lo único que falta es que Meta apruebe: la campaña puede quedar esperando y programarse sola. */
export function waitsOnlyForMeta(channel: string, issues: Pick<TemplateIssue, 'code'>[]): boolean {
    return channel === 'whatsapp' && issues.length > 0 && issues.every((issue) => issue.code === 'pending');
}
