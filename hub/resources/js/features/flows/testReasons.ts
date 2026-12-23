import type { TFunction } from 'i18next';

/**
 * Por qué un paso de la prueba no hizo lo suyo, en palabras (0.84.0, revisión M17): los motivos propios de una automatización y, para lo
 * que frena un envío, los mismos textos de las campañas. Nunca un código: `testReasons.test.ts` recorre los del motor.
 */
export function reasonText(t: TFunction, reason: string): string {
    return reason
        .split(',')
        .map((r) => r.trim())
        .filter((r) => r !== '')
        .map((r) => t([`flows.test.reasons.${r.startsWith('form_') ? 'form' : r}`, `campaigns.reasons.${r}`, 'flows.test.reasons.other']))
        .join('; ');
}
