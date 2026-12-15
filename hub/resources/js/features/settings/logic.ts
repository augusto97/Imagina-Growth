import type { BusinessType } from '@/features/strategies/types';
import type { VerticalProfile } from '@/features/verticals/types';

/* Lógica pura de Tu negocio (probada con Vitest). */

/** 1 = lunes … 7 = domingo (como el horario del agente y `BusinessHours` en el hub). */
export const DAYS = [1, 2, 3, 4, 5, 6, 7] as const;

/* El horario de atención vive en `hours.ts` (un horario por día, 0.34.0); se reexporta para quien ya lo importaba de aquí. */
export { DEFAULT_HOURS, hoursFromSettings, type BusinessHours as Hours } from './hours';

/**
 * «A qué te dedicas» (0.59.0): se puede guardar si cambió algo o si la actividad nunca se confirmó (la sugerida), pero
 * «Esto cambia al guardar» solo sale si de verdad cambia algo; confirmar la sugerida no cambia nada.
 */
export function businessTypeEdit(
    chosen: { type: BusinessType; vertical: string | null },
    saved: { type: BusinessType; vertical: string | null; confirmed: boolean } | undefined,
): { canSave: boolean; showChanges: boolean } {
    if (saved === undefined) return { canSave: false, showChanges: false };
    const changed = chosen.type !== saved.type || chosen.vertical !== saved.vertical;
    return { canSave: chosen.vertical !== null && (changed || !saved.confirmed), showChanges: changed };
}

/** Las verticales que tienen sentido para el tipo de negocio: tienda, las de servicios o todas (tienda y servicios). */
export function verticalsFor(profiles: readonly VerticalProfile[], type: BusinessType): VerticalProfile[] {
    if (type === 'both') return [...profiles];
    return profiles.filter((p) => (type === 'store' ? p.business_type === 'store' : p.business_type !== 'store'));
}
