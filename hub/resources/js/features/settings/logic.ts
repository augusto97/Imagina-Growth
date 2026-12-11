import type { BusinessType } from '@/features/strategies/types';
import type { VerticalProfile } from '@/features/verticals/types';

/* Lógica pura de Tu negocio (probada con Vitest). */

/** 1 = lunes … 7 = domingo (como el horario del agente y `BusinessHours` en el hub). */
export const DAYS = [1, 2, 3, 4, 5, 6, 7] as const;

/* El horario de atención vive en `hours.ts` (un horario por día, 0.34.0); se reexporta para quien ya lo importaba de aquí. */
export { DEFAULT_HOURS, hoursFromSettings, type BusinessHours as Hours } from './hours';

/** Las verticales que tienen sentido para el tipo de negocio: tienda, las de servicios o todas (tienda y servicios). */
export function verticalsFor(profiles: readonly VerticalProfile[], type: BusinessType): VerticalProfile[] {
    if (type === 'both') return [...profiles];
    return profiles.filter((p) => (type === 'store' ? p.business_type === 'store' : p.business_type !== 'store'));
}
