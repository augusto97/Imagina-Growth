/*
 * «Borrar este archivo» (0.88.0, docs/diseno/equipo-en-orden.md §8.2), sin React: qué mensajes se pueden borrar y cómo se quita de los que
 * ya estaban en la pantalla. El diálogo está en `EraseFile.tsx`; lo hace el hub (`EraseClientFile`).
 */
import type { ChatEvent, ChatMessage, ErasedKind } from './types';

export const ERASE_REASONS = ['id_document', 'card', 'private_photo', 'mistake', 'other'] as const;
export type EraseReason = (typeof ERASE_REASONS)[number];

/** Lo que el hub guarda de «Otro motivo». */
export const ERASE_NOTE_MAX = 80;

const KINDS: readonly string[] = ['image', 'audio', 'video', 'document', 'sticker'];

/** Qué es, para nombrarlo («foto», «nota de voz»); lo que se compartió de otra app es «archivo». */
export function erasedKind(type: string | undefined): ErasedKind {
    return KINDS.includes(type ?? '') ? (type as ErasedKind) : 'file';
}

/** ¿Trae un archivo del cliente? Lo que mandó el negocio y lo que ya se borró, no. */
export function erasable(m: Pick<ChatMessage, 'direction' | 'type' | 'attachments' | 'media_url'>): boolean {
    return m.direction === 'in' && m.type !== 'erased' && m.type !== 'revoked' && (m.attachments.length > 0 || m.media_url !== null);
}

/**
 * Los mensajes sin los archivos que alguien borró después de cargarlos: los de más arriba no se vuelven a pedir, y sin esto la cédula
 * seguiría a la vista de quien ya tenía el chat abierto. Los demás mensajes son los mismos de antes.
 */
export function withoutErased(messages: ChatMessage[], events: readonly ChatEvent[]): ChatMessage[] {
    const gone = new Map(events.flatMap((e) => (e.kind === 'file_erased' && e.data.message ? [[e.data.message, e] as const] : [])));
    if (gone.size === 0) return messages;
    return messages.map((m) => {
        const e = gone.get(m.id);
        if (e === undefined || !erasable(m)) return m;
        return {
            ...m,
            type: 'erased',
            attachments: [],
            media_url: null,
            transcript: null,
            vision: null,
            erased: { what: erasedKind(e.data.what), reason: e.data.reason ?? 'other', by: e.actor.name, at: e.at },
        };
    });
}
