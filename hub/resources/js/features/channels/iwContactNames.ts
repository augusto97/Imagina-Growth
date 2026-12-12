import type { ChannelAccount, ImaginaWhatsCheck } from './api';

/**
 * Los nombres de los contactos de Imagina Whats (0.36.4): el permiso opcional `contacts.view` deja ver en la bandeja el
 * nombre con el que el negocio guardó a cada persona. Sin él se conecta igual y se ve el del perfil de WhatsApp.
 */
export const CONTACTS_ABILITY = 'contacts.view';

/** La clave revisada no tiene el permiso de los contactos (se puede conectar igual). */
export function lacksContactsView(found: Pick<ImaginaWhatsCheck, 'optional_missing'> | null): boolean {
    return (found?.optional_missing ?? []).includes(CONTACTS_ABILITY);
}

/** El aviso de la tarjeta del número: la clave de texto, o null si no hay nada que decir. */
export function contactNamesNotice(account: Pick<ChannelAccount, 'provider' | 'contact_names'>): 'permission' | 'plan' | null {
    if (account.provider !== 'imagina_whats') return null;
    return account.contact_names === 'permission' || account.contact_names === 'plan' ? account.contact_names : null;
}
