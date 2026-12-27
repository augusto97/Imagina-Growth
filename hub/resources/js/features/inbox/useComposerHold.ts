import { type RefObject, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { errorMessage } from '@/features/contacts/errors';
import { toast } from '@/stores/toast';
import type { useComposerQuote } from './Bubble';
import { type AfterSend, readAfterSend, setAfterSend, usedAfterSend } from './bulk/afterSend';
import { startSendPerf } from './ChatPremium';
import { sendQuoteToComposer } from './chatBus';
import { beforeWritten, useComposerBack } from './composerBack';
import type { useComposerFiles } from './ComposerFiles';
import { composerItems, mailSuggestion, suggestionItems } from './held';
import { useHeldSends } from './heldSends';
import type { useLibrary } from './LibraryFiles';
import { useChatPrefs } from './prefs';
import type { useQuickReplyPicker } from './QuickReplies';
import type { AiSuggestion, ConversationDetail, LibraryFileUse, MailAddress } from './types';

/** Lo que hay en la caja del editor. */
interface Box {
    /** Lo escrito ahora mismo. */
    text: RefObject<string>;
    setText: (value: string) => void;
    files: ReturnType<typeof useComposerFiles>;
    quick: ReturnType<typeof useQuickReplyPicker>;
    quote: ReturnType<typeof useComposerQuote>;
    library: ReturnType<typeof useLibrary>;
    /** Lo que la respuesta rápida que se usó hace con el chat cuando salga (`bulk/afterSend.ts`), si no lo quitaron. */
    after: () => AfterSend | null;
    /** «La IA sigue» puesto. */
    keepAi: boolean;
    /** ¿Hay una nota interna (o una instrucción para la IA) abierta? */
    note: boolean;
    /** En un correo (0.96.0), a quién va en copia; si no, null. */
    copies: () => MailAddress[] | null;
    /** Vacía «Copia a»: ya se fue con el correo. */
    clearCopies: () => void;
    /** ¿Se le puede escribir a la persona? */
    canWrite: boolean;
    /** Pasa a «Responder» y deja el cursor en la caja. */
    reply: () => void;
}

/**
 * «Deshacer un envío» en el editor (0.88.0, `heldSends.ts`). Con la espera puesta, todo lo que hay en la caja (el texto, los archivos, la
 * ubicación de una respuesta rápida) sale junto y se deshace junto: primero quedan listos los archivos y, si uno no sube, no sale nada y
 * todo sigue en la caja. Lo que se deshace vuelve antes de lo que ya se esté escribiendo, con lo que la respuesta rápida hacía con el chat.
 * Con «No esperar», el editor manda como siempre.
 */
export function useComposerHold(c: ConversationDetail, name: string, box: Box) {
    const { t } = useTranslation();
    const on = useChatPrefs((s) => s.undoSeconds > 0);
    const { hold, undoLast } = useHeldSends(c, name);
    const [busy, setBusy] = useState(false);
    const running = useRef(false);

    /** Espera a que los archivos queden listos. Null si uno no se pudo. */
    const prepare = async <T>(run: () => Promise<T | null>): Promise<T | null> => {
        running.current = true;
        setBusy(true);
        const ready = await run();
        running.current = false;
        setBusy(false);
        return ready;
    };

    const send = async (): Promise<void> => {
        if (running.current) return;
        const { text, files, quick, quote } = box;
        const written = text.current.trim();
        const keys = files.now().map((f) => f.key);
        if (files.now().some((f) => f.upload === null)) {
            const ready = await prepare(async () => {
                for (const key of keys) {
                    const file = files.now().find((f) => f.key === key); // la pudieron quitar
                    if (file && (await files.store(file)) === null) return null;
                }
                return true;
            });
            if (ready === null) return;
        }
        const ready = files.now().filter((f) => keys.includes(f.key));
        const items = composerItems({ text: written, files: ready, place: quick.place, replyTo: quote.quote?.id ?? null, cc: box.copies() ?? undefined });
        const [first] = items;
        if (!first) return;
        const after = box.after();
        files.take(keys);
        if (text.current.trim() === written) box.setText('');
        quick.clearPlace();
        quote.clear();
        box.clearCopies();
        usedAfterSend(c.id, after);
        startSendPerf(first.client_id);
        hold({ items, files: ready, quote: quote.quote, keepAi: box.keepAi, after });
    };

    /** Una respuesta que sugirió la IA, con sus archivos. Si uno no se puede preparar, la sugerencia sigue a la vista. */
    const sendSuggestion = async (s: AiSuggestion, done: () => void): Promise<void> => {
        if (running.current) return;
        const wanted = s.files ?? [];
        const ready =
            wanted.length === 0
                ? []
                : await prepare(async () => {
                      const got: LibraryFileUse[] = [];
                      try {
                          for (const file of wanted) got.push(await box.library.prepare(file.id));
                      } catch (e) {
                          toast.error(errorMessage(e, t));
                          return null;
                      }
                      return got;
                  });
        if (ready === null) return;
        done();
        const mail = box.copies() !== null;
        const items = mail ? [mailSuggestion(s.id, s.text, ready)] : suggestionItems(s.text, ready);
        if (items[0]) startSendPerf(items[0].client_id);
        hold({ items, files: [], quote: null, keepAi: box.keepAi, after: null });
    };

    useComposerBack(c.id, {
        free: () => box.canWrite && !(box.note && box.text.current.trim() !== ''),
        put: (back) => {
            box.setText(beforeWritten(back.text, box.text.current));
            box.files.putBack(back.files);
            if (back.place && box.quick.place === null) box.quick.restorePlace(back.place);
            if (back.quote && box.quote.quote === null) sendQuoteToComposer(c.id, back.quote);
            if (back.after && readAfterSend(c.id) === null) setAfterSend(c.id, back.after);
            box.reply();
        },
    });

    return { on, busy, send, sendSuggestion, undoLast };
}
