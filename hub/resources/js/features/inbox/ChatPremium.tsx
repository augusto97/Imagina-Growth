import { useQueryClient } from '@tanstack/react-query';
import { type LucideIcon, Bot, CheckCircle2, Clock, Hand, MessageSquareText, Search, Sparkles, StickyNote, Undo2, UserCheck } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { useMe } from '@/api/queries';
import { type ContextCommand, useScreenCommands } from '@/components/layout/commandContext';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useUi } from '@/stores/ui';
import { errorMessage } from '@/features/contacts/errors';
import { inboxKeys, useConversationActions } from './api';
import { blockKey } from './chatActions';
import { ACTION_ICONS, useActionItems } from './ChatActionsMenu';
import { type ComposerCommand, openChatAction, sendToComposer, useComposerCommands } from './chatBus';
import { useChatPresenceChannel } from './chatPresence';
import type { SwipeAction } from './gestures';
import { focusReview } from './aiReview';
import { useHeld } from './held';
import { aiChatState } from './lib';
import { isGuest } from './mentions/guest';
import type { RowExtras } from './ListRowExtras';
import { CloseSheet } from './outcomes/CloseSheet';
import { useCloseChat } from './outcomes/closing';
import { perfEnd, perfStart } from './perf';
import { ShortcutSheet } from './Premium';
import { prefetchConversation } from './premiumApi';
import { useLinkedQuality } from './quality/QualityInChat';
import { openSearch, useSearching } from './search/store';
import { useSending } from './sending';
import { type InboxShortcut, type ShortcutHandlers, neighborOf, shortcutOf, useInboxShortcuts } from './shortcuts';
import { useAnswerFromNotice } from './teamQuestionApi';
import type { ConversationDetail, ConversationSummary } from './types';
import { useListActions, useUndoableActions } from './undo';

/*
 * Lo que la 0.19.0 conecta en la bandeja sin agrandar `InboxPage`, `ChatPane` ni `Composer` (competencia-experiencia.md
 * §3 #17, #18, #24, #29 y #30): los atajos, ⌘K del chat, las acciones de los avisos del celular, la presencia, la
 * precarga y la medición contra los 100 ms.
 */

/** La página: J/K, «?», presencia, precarga de los vecinos, medir abrir y cambiar de chat, y los gestos de la lista. */
export function useInboxPremium(conversation: string | undefined, rows: readonly ConversationSummary[] | undefined, navigateTo: (id: string | null) => void, active: boolean) {
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const me = useMe().data?.user.id;
    const [help, setHelp] = useState(false);
    const listActions = useListActions(me);
    const closer = useCloseChat(me);
    useChatPresenceChannel(workspace.id, conversation ?? null, active);

    // `open` y `extras` son estables (0.42.0): leen lo último por una referencia, así las filas memorizadas de la lista no
    // se vuelven a pintar en cada render de la página.
    const live = useRef({ conversation, navigateTo, listActions, closer });
    useEffect(() => {
        live.current = { conversation, navigateTo, listActions, closer };
    });
    const ws = workspace.id;
    const open = useCallback(
        (id: string | null) => {
            const { conversation: current, navigateTo: go } = live.current;
            if (id && id !== current) perfStart(qc.getQueryData(inboxKeys.detail(ws, id)) ? 'switch' : 'open', id);
            go(id);
        },
        [qc, ws],
    );
    const ids = rows?.map((r) => r.id) ?? [];
    const step = (delta: 1 | -1) => {
        const next = neighborOf(ids, conversation, delta);
        if (next) open(next);
    };
    useInboxShortcuts({ next: () => step(1), previous: () => step(-1), help: () => setHelp(true) }, active);

    // Los chats de al lado quedan en la caché: J/K y el siguiente toque abren sin esperar.
    const index = conversation ? ids.indexOf(conversation) : -1;
    const before = index > 0 ? ids[index - 1] : undefined;
    const after = index >= 0 ? ids[index + 1] : undefined;
    useEffect(() => {
        if (!active) return;
        for (const id of [after, before]) if (id) prefetchConversation(qc, workspace.id, id);
    }, [qc, workspace.id, after, before, active]);

    const extras = useMemo<RowExtras>(
        () => ({
            onSwipe: (c: ConversationSummary, action: SwipeAction) => (action === 'close' ? live.current.closer.start(c, 'list') : live.current.listActions.assignMe(c)),
            onPrefetch: (id: string) => prefetchConversation(qc, ws, id),
        }),
        [qc, ws],
    );
    const showShortcuts = useCallback(() => setHelp(true), []);
    const sheet = (
        <>
            <ShortcutSheet open={help} onOpenChange={setHelp} />
            <CloseSheet me={me} />
        </>
    );
    return { open, extras, showShortcuts, sheet };
}

const COMMAND_ICONS: Partial<Record<InboxShortcut, LucideIcon>> = {
    reply: MessageSquareText,
    note: StickyNote,
    suggest: Sparkles,
    search: Search,
    undoSend: Undo2,
    assignMe: UserCheck,
    take: Hand,
    giveBack: Bot,
    pending: Clock,
    close: CheckCircle2,
};

/**
 * El chat abierto: sus atajos, sus acciones primero en ⌘K, lo que pide un aviso del celular (`?accion=tomar|responder|revisar`)
 * y el fin de la medición al abrirlo. No pinta nada; va después del editor para que el editor ya escuche sus órdenes.
 */
export function ChatPremiumBridge({ c, agentOn, canSuggest }: { c: ConversationDetail; agentOn: boolean; canSuggest: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const me = useMe().data?.user.id;
    const undoable = useUndoableActions(c, me);
    const closer = useCloseChat(me);
    const actions = useConversationActions(workspace.id, c.id);
    const [params, setParams] = useSearchParams();
    const state = aiChatState(c, agentOn);
    // Sin nada que se pueda deshacer, ⌘Z sigue siendo la del navegador (0.88.0).
    const canUndo = useHeld(c.id).some((h) => h.state === 'waiting');
    // Con la barra de buscar abierta, Ctrl/⌘ F vuelve a ser la del navegador (0.88.0).
    const searching = useSearching(c.id);
    const fail = (e: unknown) => toast.error(errorMessage(e, t));

    const all: ShortcutHandlers = {
        reply: () => void sendToComposer(c.id, 'reply'),
        note: () => void sendToComposer(c.id, 'note'),
        suggest: canSuggest ? () => void sendToComposer(c.id, 'suggest') : undefined,
        assignMe: me && c.assignee?.id !== me ? () => undoable.assign(me) : undefined,
        take: state === 'auto' || (state === 'handoff' && c.assignee?.id !== me) ? () => actions.take.mutate(undefined, { onError: fail }) : undefined,
        giveBack: agentOn && state !== 'auto' && state !== 'agent_off' && state !== 'closed' && state !== 'other' ? () => undoable.setAiMode('auto') : undefined,
        pending: c.status !== 'pending' ? () => undoable.setStatus('pending') : undefined,
        // Pregunta cómo terminó (0.88.0): `E` y `Enter`.
        close: c.status !== 'closed' ? () => closer.start(c) : undefined,
        undoSend: canUndo ? () => void sendToComposer(c.id, 'undoSend') : undefined,
        search: searching ? undefined : () => openSearch(c.id),
    };
    // Quien solo entra porque lo nombraron (0.88.0) lee el chat, deja notas y responde: lo demás es de quien lo lleva.
    const guest = isGuest(c);
    const run = guest ? { reply: all.reply, note: all.note, suggest: all.suggest, undoSend: all.undoSend, search: all.search } : all;
    useInboxShortcuts(run);

    const commands: ContextCommand[] = [];
    for (const [action, icon] of Object.entries(COMMAND_ICONS) as [InboxShortcut, LucideIcon][]) {
        const fn = run[action];
        if (fn) commands.push({ id: action, label: t(`inbox.shortcuts.actions.${action}`), icon, keys: shortcutOf(action), run: fn });
    }
    // Las acciones del chat (0.79.0), también en ⌘K: la que no se puede dice por qué al elegirla.
    const { items } = useActionItems(c, useUi((s) => s.commandOpen) && !guest);
    for (const item of guest ? [] : items) {
        commands.push({
            id: `action:${item.key}`,
            label: t(`chatActions.names.${item.key}`),
            icon: ACTION_ICONS[item.key],
            keywords: `/${item.command} ${t('chatActions.button')}`,
            run: () => (item.available ? void openChatAction(c.id, item.key) : toast.info(t(blockKey(item), { name: item.by ?? '' }))),
        });
    }
    useScreenCommands({ owner: `chat:${c.id}`, title: t('inbox.shortcuts.chatCommands', { name: c.contact?.name ?? t('inbox.unknownContact') }), commands });

    // El aviso del celular abre el chat con lo que se tocó: «Tomar», «Responder», «Revisar» (la respuesta que espera aprobación) y, desde
    // la 0.87.0, contestar lo que pregunta la IA o enviar una plantilla.
    const accion = params.get('accion');
    const contestar = useAnswerFromNotice(workspace.id, c.id);
    const latest = useRef({ run, params, setParams, contestar });
    useEffect(() => {
        latest.current = { run, params, setParams, contestar };
    });
    useEffect(() => {
        if (accion === null) return;
        const { run: now, params: current, setParams: set } = latest.current;
        if (accion === 'tomar') (now.take ?? now.assignMe)?.();
        if (accion === 'responder') now.reply?.();
        if (accion === 'revisar') focusReview();
        if (accion === 'contestar') latest.current.contestar();
        if (accion === 'plantilla') sendToComposer(c.id, 'template');
        const next = new URLSearchParams(current);
        next.delete('accion');
        set(next, { replace: true });
    }, [accion, c.id]);

    // Desde «Calidad» o un aviso (0.88.0): al mensaje o a la nota de los que se habla.
    useLinkedQuality(c);

    const ready = c.id;
    useEffect(() => perfEnd(ready), [ready]);
    return null;
}

/**
 * El editor: escucha R, N y ⌘J (también desde ⌘K y los avisos) y termina la medición de un envío cuando el mensaje ya
 * se ve en el chat.
 */
export function useComposerPremium(c: ConversationDetail, on: Record<ComposerCommand, () => void>) {
    useComposerCommands(c.id, (command) => on[command]());
    const sending = useSending(c.id);
    const held = useHeld(c.id);
    useEffect(() => [...sending, ...held].forEach((s) => perfEnd(s.clientId)), [sending, held]);
}

/** Empieza a medir un envío de texto (el mensaje se ve en el chat antes de que el servidor lo confirme). */
export function startSendPerf(clientId: string): void {
    perfStart('send', clientId);
}
