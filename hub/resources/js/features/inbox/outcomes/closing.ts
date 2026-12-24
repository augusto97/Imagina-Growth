import { useTranslation } from 'react-i18next';
import { create } from 'zustand';
import { errorMessage } from '@/features/contacts/errors';
import { isNonBusiness, useRelationshipTypes } from '@/features/contacts/relationship';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useInboxSettings } from '../api';
import type { ConversationSummary } from '../types';
import { useListActions } from '../undo';
import { useSaveOutcomes } from './api';

/** Lo que hace falta de un chat para cerrarlo o corregir cómo terminó. */
export type ClosingChat = Pick<ConversationSummary, 'id' | 'status' | 'contact' | 'assignee' | 'ai_mode' | 'outcome'>;

/** `menu`: el del encabezado del chat, en el computador · `sheet`: la hoja de abajo, al alcance del pulgar. */
export type ClosePlace = 'menu' | 'sheet';

interface Closing {
    /** El chat del que se está preguntando cómo terminó, y dónde. */
    asked: { chat: ClosingChat; place: ClosePlace } | null;
    ask: (chat: ClosingChat, place: ClosePlace) => void;
    done: () => void;
}

/** «¿Cómo terminó?» se pide desde muchas partes (`E`, ⌘K, «Más», el editor del celular, el gesto de la lista) y se pinta en una. */
export const useClosing = create<Closing>((set) => ({
    asked: null,
    ask: (chat, place) => set({ asked: { chat, place } }),
    done: () => set({ asked: null }),
}));

/**
 * Cerrar un chat desde donde sea (0.88.0): pregunta cómo terminó si el negocio lo pide; si no, lo cierra como siempre, con «Deshacer».
 * Mientras los ajustes no han llegado también lo cierra: si el hub dice que falta el resultado, ahí sí pregunta.
 */
export function useCloseChat(me: string | null | undefined) {
    const { workspace } = useWorkspace();
    const phone = useMedia(PHONE_QUERY);
    const settings = useInboxSettings(workspace.id).data?.close;
    const types = useRelationshipTypes(workspace.id).data?.data;
    const { close, correct } = useListActions(me);
    const ask = useClosing((s) => s.ask);
    // Los de familia, amigos, equipo y proveedores no son trabajo: se cierran y ya, sin resultado.
    const counts = (chat: ClosingChat) => !isNonBusiness(chat.contact?.relationship, types);
    return {
        settings,
        /** ¿Tiene sentido decir cómo terminó? */
        counts,
        /** Lo que hacen `E`, «Cerrar» y el gesto. */
        start: (chat: ClosingChat, from: 'chat' | 'list' = 'chat') => {
            if (chat.status === 'closed') return;
            const place = phone || from === 'list' ? 'sheet' : 'menu';
            if (settings !== undefined && settings.mode !== 'skip' && counts(chat)) ask(chat, place);
            else close(chat, undefined, { onNeeded: () => ask(chat, place) });
        },
        /** Con lo que se eligió; `null`: sin resultado. */
        close,
        /** Uno que ya está cerrado: cambiarle cómo terminó. */
        correct,
        /** Abre la hoja con la lista, para corregirlo desde el celular. */
        reopen: (chat: ClosingChat) => ask(chat, 'sheet'),
    };
}

/** «No preguntar más», para quien administra la bandeja: lo cambia para todo el equipo y, si se estaba cerrando un chat, lo cierra. */
export function useStopAsking(me: string | null | undefined) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveOutcomes(workspace.id);
    const { close } = useListActions(me);
    const fail = (e: unknown) => void toast.error(errorMessage(e, t));
    return (closing?: ClosingChat) => {
        const again = () => save.mutateAsync({ mode: 'ask' }).then(() => void toast.info(t('closeChat.askingAgain')), fail);
        const said = (title: string) => void toast.undo(title, t('closeChat.askAgain'), () => void again(), t('closeChat.stoppedWhere'));
        save.mutateAsync({ mode: 'skip' }).then(() => {
            if (closing) close(closing, null, { said: () => said(t('closeChat.stoppedClosed')) });
            else said(t('closeChat.stopped'));
        }, fail);
    };
}
