import { useEffect, useRef } from 'react';
import { type AfterSend, readAfterSend, setAfterSend } from './bulk/afterSend';
import type { ComposerQuote } from './chatBus';
import type { ComposerFile } from './ComposerFiles';
import { draftFor, keepDraft } from './lib';
import { restoreCopies } from './mail/mailDraft';
import type { MailAddress, QuickReplyPlace } from './types';

/*
 * Lo que vuelve al editor al deshacer un envío (0.88.0, `heldSends.ts`): el texto, los archivos, la ubicación de una respuesta rápida, lo que
 * esa respuesta hacía además con el chat y a qué respondía. Va antes de lo que ya se esté escribiendo, nunca encima. Si el chat no está abierto, el texto queda en su borrador y lo
 * demás espera a que se abra.
 */

export interface ComposerBack {
    text: string;
    files: ComposerFile[];
    place: QuickReplyPlace | null;
    quote: ComposerQuote | null;
    after: AfterSend | null;
    /** A quién iba en copia, en un correo (0.96.0). */
    cc?: MailAddress[];
}

interface Editor {
    /** ¿Lo puede recibir ahora? No, con una nota a medias (se le mandaría al cliente) o si ya no se le puede escribir. */
    free: () => boolean;
    put: (back: ComposerBack) => void;
}

const editors = new Map<string, Editor>();
/** Lo que no cabe en un borrador. */
const waiting = new Map<string, ComposerBack>();

/** Lo que se deshizo y, en su propio renglón, lo que ya se estaba escribiendo. */
export function beforeWritten(back: string, written: string): string {
    if (written.trim() === '') return back;
    return back.trim() === '' ? written : `${back.trimEnd()}\n${written}`;
}

export function composerFree(conversation: string): boolean {
    const editor = editors.get(conversation);
    if (editor) return editor.free();
    const draft = draftFor(conversation);
    return draft.mode === 'customer' || draft.text.trim() === '';
}

/** Lo devuelve al editor de ese chat. False si ahora no lo puede recibir. */
export function returnToComposer(conversation: string, back: ComposerBack): boolean {
    if (!composerFree(conversation)) return false;
    restoreCopies(conversation, back.cc);
    const editor = editors.get(conversation);
    if (editor) {
        editor.put(back);
        return true;
    }
    const before = waiting.get(conversation);
    keepDraft(conversation, beforeWritten(back.text, draftFor(conversation).text), 'customer');
    if (back.after && readAfterSend(conversation) === null) setAfterSend(conversation, back.after);
    if (before || back.files.length > 0 || back.place || back.quote || back.after) {
        waiting.set(conversation, {
            text: '',
            files: [...back.files, ...(before?.files ?? [])],
            place: back.place ?? before?.place ?? null,
            quote: back.quote ?? before?.quote ?? null,
            after: back.after ?? before?.after ?? null,
        });
    }
    return true;
}

/** El editor recibe lo que se deshace mientras está montado y, al abrirse, lo que lo estaba esperando. */
export function useComposerBack(conversation: string, editor: Editor): void {
    const ref = useRef(editor);
    useEffect(() => {
        ref.current = editor;
    });
    useEffect(() => {
        const mine: Editor = { free: () => ref.current.free(), put: (back) => ref.current.put(back) };
        editors.set(conversation, mine);
        const back = waiting.get(conversation);
        if (back && mine.free()) {
            waiting.delete(conversation);
            mine.put(back);
        }
        return () => {
            if (editors.get(conversation) === mine) editors.delete(conversation);
        };
    }, [conversation]);
}
