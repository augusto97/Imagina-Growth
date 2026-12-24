import type { ChatMention, GuestPanel } from './types';

/**
 * ¿Entra al chat **solo** porque la nombraron en una nota (0.88.0)? El chat lo lleva otra persona: puede leerlo, dejar notas y responder.
 * Lo demás (asignarlo, cerrarlo, etiquetarlo, cobrar, llamar, la IA) el hub se lo niega, así que no se le ofrece.
 */
export function isGuest(chat: { mention?: ChatMention | null } | null | undefined): boolean {
    return chat?.mention?.guest === true;
}

/** El panel que le toca: lo que sirve para responder, sin el perfil (`Support\NamedPanel` del hub). */
export function isGuestPanel(panel: object): panel is GuestPanel {
    return 'guest' in panel && panel.guest === true;
}
