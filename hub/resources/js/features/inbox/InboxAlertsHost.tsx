import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useLocation, useNavigate } from 'react-router';
import { fetchNoticePreferences, noticeKeys } from '@/features/notices/api';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { usePrivateChannel, useRealtimeBack, useRealtimeConnected } from '@/lib/realtime';
import { type AlertCard, AlertCards, alertText } from './AlertCards';
import { createEventBatcher, fetchPeek, inboxKeys, refreshLive, useInboxBadge } from './api';
import { alertFor, type AlertKind, conversationInPath, type InboxRealtimeEvent, titleWithCount } from './lib';
import { useChatPrefs } from './prefs';
import { clearChatNotices, showChatNotice } from './pwa';
import { chimeOnce, unlockSound } from './sound';
import type { InboxBadge } from './types';
import { pushStateQuery } from './usePush';

/** Los que se guardan para contar «y 2 chats más»: uno por chat. */
const MAX_CARDS = 20;

/**
 * Los avisos de la bandeja con la app abierta, en cualquier pantalla (0.9.0): cuando llega un mensaje a un chat tuyo (o
 * sin dueño, si ves todos), la IA te pasa un chat o te pregunta algo (0.87.0), suena (si lo dejaste encendido), aparece una tarjeta con el nombre y
 * el comienzo del mensaje para abrirlo y, con la pestaña en segundo plano, el aviso del sistema. La pestaña lleva el
 * número de chats sin leer. Con la app cerrada avisa el push (`InboxAlerts` en el hub), con la misma etiqueta por chat.
 *
 * Sin tiempo real (Reverb), revisa los números cada 30 s y avisa si suben; al volver la conexión, también (0.78.0).
 */
export function InboxAlertsHost() {
    const { t } = useTranslation();
    const { workspace, me } = useWorkspace();
    const seesAll = useCan('viewAllContacts');
    const prefs = useChatPrefs();
    const location = useLocation();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const realtime = useRealtimeConnected();
    const badge = useInboxBadge(workspace.id, true, realtime ? 120_000 : 30_000);
    const [cards, setCards] = useState<AlertCard[]>([]);
    const seq = useRef(0);
    const viewing = conversationInPath(location.pathname);
    const viewingRef = useRef(viewing);
    const prefsRef = useRef(prefs);
    // Mis equipos: los chats sin dueño de su cola también son míos (0.78.0).
    const teams = badge.data?.teams;
    const teamsRef = useRef(teams);
    useEffect(() => {
        viewingRef.current = viewing;
        prefsRef.current = prefs;
        teamsRef.current = teams;
    }, [viewing, prefs, teams]);
    const unread = badge.data?.unread ?? 0;

    // El número en la pestaña (y en el ícono de la app instalada, si el sistema lo permite).
    useEffect(() => {
        const count = prefs.titleCount ? unread : 0;
        document.title = titleWithCount(document.title, count);
        if ('setAppBadge' in navigator) {
            if (count > 0) void navigator.setAppBadge(count).catch(() => undefined);
            else void navigator.clearAppBadge().catch(() => undefined);
        }
    }, [unread, prefs.titleCount]);
    useEffect(() => () => void (document.title = titleWithCount(document.title, 0)), []);

    // El navegador solo deja sonar después de que la persona tocó la página.
    useEffect(() => {
        const unlock = () => unlockSound();
        window.addEventListener('pointerdown', unlock, { once: true });
        window.addEventListener('keydown', unlock, { once: true });
        return () => {
            window.removeEventListener('pointerdown', unlock);
            window.removeEventListener('keydown', unlock);
        };
    }, []);

    const dismiss = useCallback((key: number) => setCards((list) => list.filter((c) => c.key !== key)), []);
    const open = useCallback(
        (id: string, kind: AlertKind) => {
            window.focus();
            void navigate(`/w/${workspace.id}/bandeja/${id}${kind === 'question' ? '?accion=contestar' : ''}`);
        },
        [navigate, workspace.id],
    );

    const notify = useCallback(
        async (kind: AlertKind, conversation: string | null) => {
            const p = prefsRef.current;
            if (p.sound) void chimeOnce(kind === 'message' ? 'message' : 'handoff', workspace.id, conversation === null);
            const peek = conversation ? await fetchPeek(workspace.id, conversation).catch(() => null) : null;
            const { title, body } = alertText(t, kind, peek);
            const background = document.visibilityState !== 'visible' || !document.hasFocus();
            if (background && p.desktop && typeof Notification !== 'undefined' && Notification.permission === 'granted') {
                // «Mostrar el mensaje en el aviso» (0.77.0) vale también aquí: si no se pudo consultar, sale sin el texto.
                const mine = await queryClient
                    .query({ queryKey: noticeKeys.preferences(workspace.id), queryFn: () => fetchNoticePreferences(workspace.id), staleTime: 300_000 })
                    .catch(() => null);
                const shows = mine !== null && mine.settings.conversations.preview !== false;
                const text = shows ? body : t(kind === 'question' ? 'inbox.alerts.questionAnyBody' : 'inbox.alerts.newMessage');
                const question = kind === 'question';
                const url = `/w/${workspace.id}/bandeja${conversation ? `/${conversation}${question ? '?accion=contestar' : ''}` : ''}`;
                // Si no se sabe, suena: es peor quedarse sin aviso que oírlo dos veces.
                const silent = await queryClient.query({ ...pushStateQuery(workspace.id), staleTime: 300_000 }).catch(() => false);
                if (await showChatNotice({ title, body: text, chat: conversation, url, silent, question })) return;
                // Sin service worker (nunca abrió la bandeja en este navegador). En Android falla: queda la tarjeta de la app.
                try {
                    const n = new Notification(title, { body: text, tag: conversation ?? 'igr-inbox', icon: '/favicon.ico' });
                    n.onclick = () => {
                        if (conversation) open(conversation, kind);
                        n.close();
                    };
                    return;
                } catch {
                    // Sigue con la tarjeta.
                }
            }
            const key = ++seq.current;
            setCards((list) => [...list.filter((c) => c.peek?.id !== peek?.id), { key, kind, peek }].slice(-MAX_CARDS));
        },
        [workspace.id, queryClient, t, open],
    );

    // El chat que se está viendo no deja avisos en la pantalla del celular (0.77.0): al abrirlo y al volver a la app.
    useEffect(() => {
        if (viewing === null) return;
        const clear = () => {
            if (document.visibilityState === 'visible') void clearChatNotices(viewing);
        };
        clear();
        document.addEventListener('visibilitychange', clear);
        return () => document.removeEventListener('visibilitychange', clear);
    }, [viewing]);

    // Los números (sin leer, por atender) se piden de nuevo con el mismo freno de la bandeja (0.42.0) y nunca por un
    // cambio de estado de un mensaje (`delivery`), que no los mueve.
    const badgeBatch = useMemo(
        () =>
            createEventBatcher((batch) => {
                if (batch.lists) void refreshLive(queryClient, inboxKeys.badge(workspace.id));
            }),
        [queryClient, workspace.id],
    );
    useEffect(() => () => badgeBatch.cancel(), [badgeBatch]);
    const onEvent = useCallback(
        (payload: unknown) => {
            const e = (payload ?? {}) as InboxRealtimeEvent;
            badgeBatch.push(e);
            const visibleChat = document.visibilityState === 'visible' ? viewingRef.current : null;
            const kind = alertFor(e, me.user.id, seesAll, visibleChat, teamsRef.current);
            if (kind && e.conversation) void notify(kind, e.conversation);
            // El push del mensaje que ya está viendo llega un momento después: se quita.
            else if (e.reason === 'inbound' && e.conversation && e.conversation === visibleChat) window.setTimeout(() => void clearChatNotices(visibleChat), 3000);
        },
        [badgeBatch, me.user.id, seesAll, notify],
    );
    usePrivateChannel(`workspace.${workspace.id}.inbox`, 'inbox.updated', onEvent);

    // Sin tiempo real: avisa cuando suben los números (sin saber de qué chat).
    const announce = useCallback(
        (before: InboxBadge | null, now: InboxBadge | null) => {
            if (now === null || before === null) return;
            if (now.needs_person > before.needs_person) void notify('handoff', null);
            else if ((now.questions ?? 0) > (before.questions ?? 0)) void notify('question', null);
            else if (now.unread > before.unread && viewingRef.current === null) void notify('message', null);
        },
        [notify],
    );
    const previous = useRef<InboxBadge | null>(null);
    useEffect(() => {
        const now = badge.data ?? null;
        const before = previous.current;
        previous.current = now;
        if (!realtime) announce(before, now);
    }, [badge.data, realtime, announce]);
    // Volvió la conexión: lo que llegó durante el corte no trajo aviso; se compara con los números de antes.
    useRealtimeBack(() => {
        const before = previous.current;
        void badge.refetch().then((r) => announce(before, r.data ?? null));
    });

    // Al abrir el chat por otro lado (la lista, un atajo), su aviso ya no dice nada nuevo.
    const waiting = cards.filter((c) => c.peek === null || c.peek.id !== viewing);
    return (
        <AlertCards
            cards={waiting}
            chatOpen={viewing !== null}
            onOpen={(card) => {
                dismiss(card.key);
                if (card.peek) open(card.peek.id, card.kind);
                else void navigate(`/w/${workspace.id}/bandeja`);
            }}
            onDismiss={dismiss}
        />
    );
}
