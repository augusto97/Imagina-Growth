import type { WabaPhone, WabaPhones, WhatsAppPhoneState } from './api';

/*
 * «Agregar otro número» de una cuenta de WhatsApp ya conectada (0.69.0): lógica pura del diálogo. La ventana de Meta
 * esconde los números que ya funcionan con otra app; aquí se ven todos y cada uno dice qué se puede hacer con él.
 */

/** Los estados con los que el número se puede conectar desde aquí. */
export const ADDABLE_STATES: readonly WhatsAppPhoneState[] = ['new', 'on_api', 'in_app'];

export function canAdd(phone: WabaPhone): boolean {
    return ADDABLE_STATES.includes(phone.state);
}

export type PhoneTone = 'success' | 'warning' | 'neutral' | 'danger';

/** El color de la etiqueta: listo, con un aviso, nada que hacer o con un problema. */
export function phoneTone(phone: WabaPhone): PhoneTone {
    if (phone.state === 'connected') return phone.account_status === 'active' ? 'success' : phone.account_status === 'reconnecting' || phone.account_status === 'paused' ? 'warning' : 'danger';
    if (phone.state === 'on_api' || phone.state === 'in_app') return 'warning';
    return 'neutral';
}

/** El número como lo ve la persona: el número con formato o, si Meta no lo da, su ID. */
export function phoneLabel(phone: Pick<WabaPhone, 'display_phone_number' | 'id'>): string {
    return phone.display_phone_number ?? phone.id;
}

/** Cuántos números se pueden agregar todavía. */
export function addableCount(phones: readonly WabaPhone[]): number {
    return phones.filter(canAdd).length;
}

/** Los nombres de las otras apps que reciben los avisos de la cuenta (sin nombre, su ID); vacío si no hay o no se sabe. */
export function otherAppNames(result: Pick<WabaPhones, 'other_apps'> | undefined): string[] {
    return (result?.other_apps ?? []).map((app) => app.name ?? app.id);
}

/** Si hay que avisar que otra app también responde: hay otras apps y algún número ya funciona con otra app. */
export function warnsDoubleReply(result: WabaPhones | undefined): boolean {
    if (!result) return false;
    return otherAppNames(result).length > 0 && result.data.some((p) => p.state === 'on_api' || p.state === 'connected');
}
