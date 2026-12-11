import type { ContactLastMessage } from '../api';

/** Los archivos que se nombran por su tipo; los demás son «un archivo». */
const MEDIA = ['image', 'audio', 'video', 'document', 'sticker', 'location', 'contacts'] as const;
export type LastMessageMedia = (typeof MEDIA)[number] | 'file';

/**
 * Qué decir en la columna «Último mensaje» (K13): el texto (solo llega a quien usa la bandeja), qué mandó si fue un
 * archivo, o solo cuándo escribió (un texto que no se puede leer). Null si nunca escribió.
 */
export function lastMessageSummary(message: ContactLastMessage | null | undefined): { at: string; text?: string; media?: LastMessageMedia } | null {
    if (!message?.at) return null;
    if (message.text) return { at: message.at, text: message.text };
    if (message.type === 'text') return { at: message.at };
    const type = message.type === 'voice' ? 'audio' : message.type;
    return { at: message.at, media: (MEDIA as readonly string[]).includes(type) ? (type as LastMessageMedia) : 'file' };
}
