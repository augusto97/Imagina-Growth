/*
 * «Nuevo chat» (C1, 0.27.0): lógica pura con pruebas (newChat.test.ts). Las piezas están en NewChat.tsx.
 */

/**
 * **La** URL que abre el chat de una persona o lo crea si no tiene (contrato para los demás módulos: el perfil, los
 * leads, la agenda, «Hoy»… solo enlazan aquí; la bandeja hace el resto con POST inbox/conversations).
 */
export function chatWithContactPath(ws: string, contactId: string): string {
    return `/w/${ws}/bandeja?contacto=${encodeURIComponent(contactId)}`;
}

/** El parámetro de la bandeja que pide abrir el chat de una persona. */
export const CONTACT_PARAM = 'contacto';

/** Lo escrito como número: solo el «+» del comienzo y los dígitos. */
export function phoneDigits(raw: string): string {
    const trimmed = raw.trim();
    const digits = trimmed.replace(/\D/g, '');
    return trimmed.startsWith('+') ? `+${digits}` : digits;
}

/**
 * ¿Lo que se escribió en el buscador es un número? Entre 7 y 15 dígitos, con espacios, guiones, puntos o paréntesis y
 * un «+» al comienzo. El hub lo valida de verdad (indicativo del país del negocio si no trae «+»).
 */
export function looksLikePhone(raw: string): boolean {
    const trimmed = raw.trim();
    if (!/^\+?[\d\s().-]+$/.test(trimmed)) return false;
    const count = trimmed.replace(/\D/g, '').length;
    return count >= 7 && count <= 15;
}

export interface StartChatBody {
    contact_id?: string;
    phone?: string;
    name?: string;
    channel_account_id?: string;
    /** Con asunto empieza un correo (0.96.0, `mail/MailStartDialog.tsx`). */
    subject?: string;
}

/** El cuerpo de POST inbox/conversations: la persona elegida o el número con el nombre, y la cuenta si hay varias. */
export function startChatBody(input: { contactId?: string | null; phone?: string | null; name?: string | null; accountId?: string | null }): StartChatBody {
    const body: StartChatBody = {};
    if (input.contactId) body.contact_id = input.contactId;
    else if (input.phone) body.phone = phoneDigits(input.phone);
    const name = input.name?.trim().replace(/\s+/g, ' ');
    if (!input.contactId && name) body.name = name.slice(0, 120);
    if (input.accountId) body.channel_account_id = input.accountId;
    return body;
}

/**
 * Los WhatsApp conectados con los que se puede empezar un chat (si hay más de uno, se elige cuál). Genérico a propósito:
 * este archivo no importa los tipos de la bandeja, así Leads y la Agenda no cargan sus textos.
 */
export function startableAccounts<A extends { channel: string; status: string }>(accounts: A[] | undefined): A[] {
    return (accounts ?? []).filter((a) => a.channel === 'whatsapp' && (a.status === 'active' || a.status === 'reconnecting'));
}
