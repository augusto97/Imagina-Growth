import { AlertCircle, ArrowDown, ArrowRightLeft, BellRing, Bot, Check, CheckCheck, CheckCircle2, CirclePlus, Clock, Download, ExternalLink, FileText, Hand, Loader2, Lock, Mail, MapPin, MessageCircle, MessageCircleQuestion, Pause, PhoneIncoming, PhoneMissed, Repeat, Reply, RotateCw, ShieldAlert, ShieldCheck, ShieldQuestionMark, Smartphone, Sparkles, Star, StickyNote, Tag, Trash2, UserPen, UserRoundCheck, Workflow } from 'lucide-react';
import { type CSSProperties, Fragment, memo, type ReactNode, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { CopyButton } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { FoldedRow } from '@/components/ui/folded-row';
import { TOUCH_TALL } from '@/components/ui/touch';
import { errorMessage } from '@/features/contacts/errors';
import { nextAnswer } from '@/features/reviews/qa';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { foldMarks } from '@/lib/fold';
import { formatDateTime } from '@/lib/format';
import { websCan } from '@/lib/webs';
import { toast } from '@/stores/toast';
import type { AiFix } from '@/features/agent/reply';
import { agentNames, inboxAgentOptions } from './aiAgents';
import { AiReplyLinks, type AiReplyStart, useAiReply } from './AiReply';
import { attachmentUrl, useConversationActions } from './api';
import { identityKnown } from './chatIdentity';
import { toComposerQuote, visibleCards } from './bubble';
import { sendQuoteToComposer, useMessageRequests } from './chatBus';
import { type Reached, useChatHistory } from './chatHistory';
import { type FailedAction, FailedLine } from './FailedMessage';
import { erasable, withoutErased } from './erase';
import { ErasedLine, useEraseFile } from './EraseFile';
import { MESSAGE_ATTR, useMessageGestures } from './gestures';
import { HeldLine } from './HeldLine';
import { type HeldAction, useHeldSends } from './heldSends';
import { LazyQuestionDialog } from './LazyQuestionDialog';
import {
    accountBlock,
    arrivedAfter,
    attachmentView,
    BUBBLE_CLASS,
    chatDay,
    channelWord,
    chatTime,
    chatWhen,
    composerMode,
    connectionPath,
    dayKey,
    emptyBubbleLabel,
    eventLine,
    formatBytes,
    mapsUrl,
    messageTextStyle,
    NOTED_TYPES,
    openLinkKey,
    OPTIMISTIC_PREFIX,
    sellsOnline,
    sharedKind,
    SPACING_CLASS,
    timeline,
    type TimelineItem,
    WALLPAPER_CLASS,
    waMeUrl,
} from './lib';
import { BubbleCards, BubbleText, OrderCard, QuotedBlock } from './Bubble';
import { otherMailPath } from './mail/links';
import { isMailFileGone, MailFileGone, MailFoot, MailHead, MailText } from './mail/MailParts';
import { isGuest } from './mentions/guest';
import { NoteText } from './mentions/NoteText';
import { useShowNote } from './mentions/noteBus';
import { MessageActions } from './MessageActions';
import { useChatPrefs } from './prefs';
import { MarkArea, Marked, useHasMark } from './search/Marked';
import { useFoundIn } from './search/store';
import type { ChatAttachment, ChatEvent, ChatMessage, ConversationDetail, ConversationNote, InboxAiAgent, MediaProblem, SharedContact, SharedLocation } from './types';
import { MediaUnderstood, SellBadge } from './Understanding';
import { attachmentLost, problemText } from './understanding';
import { type UnsentAction, useOwnMessages, useUnsentActions } from './unsent';

/** La clave de lo último del chat: cambia cuando llega algo al final, no cuando se carga lo anterior arriba. */
function itemKey(item: TimelineItem | undefined): string {
    if (!item) return '';
    if (item.type === 'event') return `e${item.event.id}`;
    if (item.type === 'note') return `n${item.note.id}`;
    return `${item.message.id}:${item.at}`;
}

/** Quién escribió un mensaje, para no repetirlo en cada burbuja seguida del mismo autor. */
function authorKey(m: ChatMessage): string {
    if (m.direction === 'in') return 'in';
    return m.author ? `${m.author.kind}:${m.author.name}` : 'out';
}

/** La foto ampliada; `message`, el del cliente que la trae, para poder borrarla desde ahí (0.88.0). */
type Zoom = { src: string; download: string; message?: ChatMessage };

/** Con qué empieza el id de una nota. */
const NOTE_PREFIX = 'cnn_';
/** Cuánto queda resaltado el mensaje al que se llegó. Mientras tanto se cuida que no se corra: cargan las fotos de alrededor. */
const FOUND_MS = 1800;
/** Una nota, un poco más: donde lo nombraron es lo primero que se busca al abrir el chat. */
const FOUND_NOTE_MS = 4000;
/** Hasta dónde se está «al final» del chat (sigue bajando solo) y desde dónde sale el botón para volver (0.84.0). */
const NEAR_END_PX = 80;
const FAR_FROM_END_PX = 320;

/**
 * Los mensajes con la historia del chat (traspasos, pausas de la IA, quién lo tomó, cierres) y las notas internas del
 * equipo en su lugar, separados por día (0.9.0). Las fotos, los audios, los videos y los documentos se ven dentro del
 * chat. El fondo, el color de las burbujas del equipo, el tamaño del texto y qué tan juntas van las elige cada persona.
 * Desde la 0.16.0, la transcripción de las notas de voz, lo que la IA ve en una foto o un PDF, el estado de los enlaces
 * de pago y, con `onSuggest`, «Sugerir respuesta» sobre un mensaje del cliente. Desde la 0.56.0, en una tienda con
 * reseñas, el menú de un mensaje de texto del cliente trae «Guardar como pregunta de un producto» (con la respuesta que
 * le siguió en el chat). Desde la 0.84.0, leer lo de arriba no se interrumpe: si llega algo, un botón dice cuántos
 * mensajes nuevos hay y lleva al final; y las opciones de cada mensaje están en `MessageActions` (con el dedo, mantener
 * presionado o deslizar para responder). Lo que se escribió y no salió queda al final con su motivo y qué hacer (`unsent.ts`); desde la
 * 0.88.0, lo que todavía se puede deshacer dice «Enviando… Deshacer» (`HeldLine`), una foto o un archivo del cliente se puede borrar
 * (`EraseFile`) y se va de un salto al mensaje que se buscó (`search/`) o al de una cita, por viejo que sea (`chatHistory.ts`).
 *
 * Rendimiento (0.42.0): la historia, el orden, los días y los pliegues se calculan una vez por cambio del chat y cada
 * burbuja es un `MessageRow` memorizado; un mensaje nuevo o un cambio de estado vuelve a pintar solo esa burbuja.
 */
export function ChatMessages({
    c,
    onSuggest,
    suggestingId,
    aiAgents,
}: {
    c: ConversationDetail;
    onSuggest?: (messageId: string) => void;
    suggestingId?: string | null;
    /** Los agentes de IA (0.23.0) para poner sus nombres en la historia del chat. */
    aiAgents?: InboxAiAgent[];
}) {
    const { t } = useTranslation();
    const mainAgentName = t('inbox.agents.main');
    const agents = useMemo(() => inboxAgentOptions(c.ai_agent ? [c.ai_agent, ...(aiAgents ?? [])] : aiAgents, mainAgentName), [c.ai_agent, aiAgents, mainAgentName]);
    const { workspace } = useWorkspace();
    const { locale, timezone } = workspace;
    const prefs = useChatPrefs();
    const textStyle = useMemo(() => messageTextStyle({ fontSize: prefs.fontSize, lineHeight: prefs.lineHeight }), [prefs.fontSize, prefs.lineHeight]);
    const spacing = SPACING_CLASS[prefs.spacing];
    const bottom = useRef<HTMLDivElement>(null);
    const scroller = useRef<HTMLDivElement>(null);
    const content = useRef<HTMLDivElement>(null);
    // ¿La persona está al final del chat? Si sí, el chat se queda abajo aunque una foto termine de cargar después.
    const atBottom = useRef(true);
    const [zoom, setZoom] = useState<Zoom | null>(null);
    // Lo último del chat con lo anterior ya cargado y, si se saltó a algo de hace mucho, ese tramo aparte (0.88.0).
    const pages = useChatHistory(workspace.id, c);
    const { apart, toLatest, goTo } = pages;
    const latest = useMemo(() => ({ ...pages.latest, messages: withoutErased(pages.latest.messages, pages.latest.events) }), [pages.latest]);
    const shown = useMemo(
        () => (apart ? { ...pages.view, messages: withoutErased(pages.view.messages, [...pages.view.events, ...latest.events]) } : latest),
        [apart, pages.view, latest],
    );
    // Lo que está saliendo y lo que no salió van con los demás, a su hora (0.84.0): con lo último, no en un tramo viejo.
    const own = useOwnMessages(c, latest.messages);
    const messages = apart ? shown.messages : own;
    const { onUnsent, resend, resending, editText } = useUnsentActions(workspace.id, c, c.contact?.name ?? t('inbox.unknownContact'));
    const { act: onHeld } = useHeldSends(c, c.contact?.name ?? t('inbox.unknownContact'));
    const writing = composerMode(c);
    const block = accountBlock(c.account, writing === 'template');
    const canSend = !c.blocked && block !== 'paused' && block !== 'off';
    const canEdit = canSend && (writing === 'free' || writing === 'human');
    const connectTo = useCan('manageWorkspace') ? connectionPath(workspace.id, c.channel) : undefined;
    const recent = useMemo(() => timeline(own, latest.events, latest.hasMore, latest.notes), [own, latest]);
    const items = useMemo(() => (apart ? timeline(shown.messages, shown.events, shown.hasMore, shown.notes) : recent), [apart, shown, recent]);
    // El día de cada elemento, una vez: separa los días y corta los pliegues.
    const days = useMemo(() => items.map((item) => dayKey(item.at || null, timezone)), [items, timezone]);
    // Tres o más eventos del sistema seguidos (asignaciones, estados, IA) van plegados en una línea (0.19.0).
    const [openFolds, setOpenFolds] = useState<ReadonlySet<string>>(() => new Set());
    const folds = useMemo(() => {
        const dayOf = new Map<TimelineItem, string>(items.map((item, i) => [item, days[i] ?? '']));
        return foldMarks(items, {
            isSystem: (item) => item.type === 'event' && !identityKnown(item.event),
            id: (item) => (item.type === 'event' ? `e${item.event.id}` : item.type === 'note' ? `n${item.note.id}` : item.message.id),
            split: (a, b) => dayOf.get(a) !== dayOf.get(b),
            open: openFolds,
        });
    }, [items, days, openFolds]);
    const toggleFold = useCallback(
        (id: string) =>
            setOpenFolds((prev) => {
                const next = new Set(prev);
                if (!next.delete(id)) next.add(id);
                return next;
            }),
        [],
    );
    // Las opciones de un mensaje: su botón o, con el dedo, mantenerlo presionado; deslizarlo a la derecha lo cita.
    const [menuFor, setMenuFor] = useState<string | null>(null);
    const byId = useRef<ReadonlyMap<string, ChatMessage>>(new Map());
    useEffect(() => {
        byId.current = new Map(shown.messages.map((m) => [m.id, m]));
    }, [shown.messages]);
    const gestures = useMessageGestures({
        onHold: setMenuFor,
        onReply: (id) => {
            const m = byId.current.get(id);
            const quote = m ? toComposerQuote(m) : null;
            if (quote !== null) sendQuoteToComposer(c.id, quote);
        },
    });
    // Baja al final cuando llega algo nuevo al final, si la persona estaba ahí o lo mandó ella. Si está leyendo más arriba,
    // se queda donde está y el botón le dice cuántos mensajes nuevos hay (0.84.0).
    const last = recent[recent.length - 1];
    const lastKey = itemKey(last);
    const lastAt = last?.at ?? '';
    const mine = last?.type === 'message' && last.message.id.startsWith(OPTIMISTIC_PREFIX);
    const opened = useRef(false);
    const seenAt = useRef('');
    const [away, setAway] = useState(false);
    const [fresh, setFresh] = useState(0);
    /** El mensaje al que se acaba de ir. */
    const holding = useRef<{ el: Element; smooth: boolean } | null>(null);
    const toEnd = useCallback(
        (smooth = false) => {
            holding.current = null;
            atBottom.current = true;
            seenAt.current = lastAt;
            setFresh(0);
            setAway(false);
            // Desde un tramo viejo, baja cuando lo último ya está en la página (el efecto que sigue).
            if (apart) toLatest();
            else bottom.current?.scrollIntoView({ block: 'end', ...(smooth ? { behavior: 'smooth' as const } : {}) });
        },
        [lastAt, apart, toLatest],
    );
    const wasApart = useRef(false);
    useLayoutEffect(() => {
        if (wasApart.current && !apart && atBottom.current) bottom.current?.scrollIntoView({ block: 'end' });
        wasApart.current = apart;
    }, [apart]);
    useEffect(() => {
        if (!opened.current || atBottom.current || mine) {
            opened.current = true;
            toEnd();
        } else {
            setFresh(arrivedAfter(latest.messages, seenAt.current));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps -- solo cuando cambia lo último del chat
    }, [lastKey]);
    // Al cargar lo anterior, lo que se estaba viendo queda en su lugar: se corre lo que creció arriba.
    const anchor = useRef<{ height: number; top: number } | null>(null);
    const notLoaded = useCallback((e: unknown) => void toast.error(t('inbox.chat.olderFailed'), errorMessage(e, t)), [t]);
    const loadOlder = () => {
        const el = scroller.current;
        if (el) anchor.current = { height: el.scrollHeight, top: el.scrollTop };
        atBottom.current = false;
        pages.loadOlder().catch(notLoaded);
    };
    useLayoutEffect(() => {
        const el = scroller.current;
        const a = anchor.current;
        if (!el || !a) return;
        anchor.current = null;
        el.scrollTop = el.scrollHeight - a.height + a.top;
    }, [pages.olderPages]);
    // En un tramo viejo, lo que sigue: queda más abajo, y el botón para ir a lo último no se quita.
    const loadNewer = () => void pages.loadNewer().then(() => setAway(true), notLoaded);
    // Ir a un mensaje: el de una cita (0.79.0) o el que se encontró al buscar (0.88.0). Si no está cargado, se trae de una vez.
    const [found, setFound] = useState<string | null>(null);
    const result = useFoundIn(c.id);
    const hits = useMemo(() => new Set(result?.hits), [result?.hits]);
    const current = result?.hits[result.index] ?? null;
    /** `jump`: al abrir el chat en una nota, sin el recorrido. */
    const show = useCallback(
        async (id: string, jump = false): Promise<boolean> => {
            let reached: Reached;
            try {
                reached = await goTo(id);
            } catch (e) {
                notLoaded(e);
                return false;
            }
            if (reached === 'other') return false;
            // Se pinta de una vez: así se llega a la palabra que se busca, y no a la mitad de un mensaje largo.
            flushSync(() => setFound(id));
            const bubble = document.getElementById(`msg-${id}`);
            const box = scroller.current;
            if (bubble === null || box === null) {
                toast.info(t(id.startsWith(NOTE_PREFIX) ? 'named.noteNotLoaded' : 'inbox.bubble.quotedNotLoaded'));
                return false;
            }
            const el = bubble.querySelector('mark.igr-mark') ?? bubble; // el nombre de una nota también es un `mark`
            atBottom.current = false;
            const near = reached === 'here' && Math.abs(el.getBoundingClientRect().top - box.getBoundingClientRect().top) < box.clientHeight * 2;
            holding.current = { el, smooth: near && !jump && !calm() };
            center(holding.current);
            return true;
        },
        [goTo, notLoaded, t],
    );
    useMessageRequests(c.id, show);
    useShowNote(c.id, (note, jump) => void show(note, jump));
    const openQuoted = useCallback((id: string) => void show(id), [show]);
    useEffect(() => {
        if (found === null) return undefined;
        const timer = window.setTimeout(
            () => {
                const box = scroller.current;
                // Si quedó al final del chat, vuelve a bajar solo con lo que llegue.
                if (box && holding.current) atBottom.current = !apart && fromEnd(box) < NEAR_END_PX;
                holding.current = null;
                setFound(null);
            },
            found.startsWith(NOTE_PREFIX) ? FOUND_NOTE_MS : FOUND_MS,
        );
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps -- `apart` ya es el de este salto
    }, [found]);
    // Al final, el chat se queda al final aunque cambie lo de adentro (una foto que termina de cargar) o el alto que se ve
    // (el campo crece, sale el teclado): lo último que dijo el cliente nunca queda tapado (0.84.0).
    useEffect(() => {
        const el = content.current;
        const box = scroller.current;
        if (!el || !box || typeof ResizeObserver === 'undefined') return undefined;
        const observer = new ResizeObserver(() => {
            // El mensaje al que se acaba de ir no se corre cuando cargan las fotos de más arriba (en Safari se corría).
            if (holding.current) center(holding.current);
            else if (atBottom.current) box.scrollTop = box.scrollHeight;
        });
        observer.observe(el);
        observer.observe(box);
        const release = () => {
            holding.current = null;
        };
        const moves = ['wheel', 'touchstart', 'pointerdown', 'keydown'] as const;
        moves.forEach((name) => box.addEventListener(name, release, { passive: true }));
        return () => {
            observer.disconnect();
            moves.forEach((name) => box.removeEventListener(name, release));
        };
    }, []);
    // El formateador de la hora se reutiliza (`chatTime`): antes se creaba uno por burbuja en cada pintada.
    const time = useCallback((iso: string | null) => chatTime(iso, locale, timezone), [locale, timezone]);
    const when = useCallback((iso: string) => chatWhen(iso, locale, timezone, new Date(), t), [locale, timezone, t]);
    // Quién habla, para un lector de pantalla: a la vista lo dicen el lado y el color.
    const customer = c.contact?.name ?? t('inbox.bubble.quotedCustomer');
    const latestIn = useMemo(() => latest.messages.findLast((m) => m.direction === 'in')?.id ?? null, [latest.messages]);
    const onMenu = useCallback((id: string, open: boolean) => setMenuFor((now) => (open ? id : now === id ? null : now)), []);
    const bubbleClass = BUBBLE_CLASS[prefs.bubble];
    const suggestBusy = Boolean(suggestingId);
    // «Guardar como pregunta de un producto» (0.56.0): en una tienda con el módulo de reseñas, para quien atiende o maneja
    // marketing. La pregunta es el texto del cliente y la respuesta, el mensaje que el negocio mandó después.
    const canInbox = useCan('useInbox');
    const canMarketing = useCan('manageMarketing');
    // Eso y corregir a la IA son de quien lleva el chat (0.88.0): a quien solo nombraron no se le ofrecen.
    const guest = isGuest(c);
    const qaOn = !guest && sellsOnline(workspace) && websCan(workspace, 'product_page') && (workspace.modules === undefined || workspace.modules.includes('reviews')) && (canInbox || canMarketing);
    const [qaId, setQaId] = useState<string | null>(null);
    const [qaOpen, setQaOpen] = useState(false);
    const saveQuestion = useCallback((id: string) => {
        setQaId(id);
        setQaOpen(true);
    }, []);
    const qa = useMemo(() => {
        const m = qaId ? shown.messages.find((x) => x.id === qaId) : undefined;
        return m?.text ? { id: m.id, question: m.text.trim(), answer: nextAnswer(shown.messages, m.id) } : null;
    }, [qaId, shown.messages]);

    // «En qué se basó» y «Corregir» una respuesta de la IA, sin salir del chat (0.87.0).
    const aiReply = useAiReply(shown.messages, customer);
    // «Borrar este archivo» (0.88.0): una cédula o una tarjeta que el negocio no debe guardar.
    const { ask: askErase, dialog: eraseDialog } = useEraseFile(c);

    return (
        <>
        <div
            ref={scroller}
            onScroll={(e) => {
                const el = e.currentTarget;
                const left = fromEnd(el);
                // Al ir a un mensaje, los primeros pasos todavía están al final: ahí no se queda.
                atBottom.current = !apart && holding.current === null && left < NEAR_END_PX;
                setAway(apart || left > FAR_FROM_END_PX);
                if (atBottom.current) {
                    seenAt.current = lastAt;
                    setFresh(0);
                }
            }}
            className={cn('igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:overscroll-contain igr:px-3 igr:py-4 igr:md:px-6', WALLPAPER_CLASS[prefs.wallpaper])}
            role="log"
            // Un tramo viejo no se lee en voz alta como si acabara de llegar.
            aria-live={apart ? 'off' : 'polite'}
            // Dónde empiezan los mensajes: en el celular, el aviso de otro chat sale ahí y no sobre los botones (`AlertCards`).
            data-igr-messages
            aria-label={t('inbox.chat.messages')}
            {...gestures}
        >
            {messages.length === 0 ? <p className="igr:py-8 igr:text-center igr:text-support igr:text-muted-foreground">{t('inbox.chat.noMessages')}</p> : null}
            {pages.canLoadOlder ? (
                <PageButton className="igr:pb-3" loading={pages.loading === 'older'} onClick={loadOlder}>
                    {pages.loading === 'older' ? t('inbox.chat.olderLoading') : t('inbox.chat.olderShow')}
                </PageButton>
            ) : null}
            <div ref={content} className={cn('igr:mx-auto igr:flex igr:max-w-3xl igr:flex-col', spacing.list)}>
                {items.map((item, i) => {
                    const day = days[i] ?? '';
                    const newDay = day !== '' && day !== (i > 0 ? (days[i - 1] ?? '') : '');
                    const dayLine = newDay ? (
                        <div className="igr:flex igr:justify-center igr:pt-3 igr:pb-2">
                            <time dateTime={day} title={formatDateTime(item.at, locale, timezone)} className={cn(SYSTEM_PILL, 'igr:font-medium igr:text-foreground igr:first-letter:uppercase')}>
                                {chatDay(item.at, locale, timezone, new Date(), t)}
                            </time>
                        </div>
                    ) : null;
                    if (item.type === 'event') {
                        const fold = folds.get(`e${item.event.id}`);
                        if (fold && !fold.first && !fold.open) return null;
                        return (
                            <Fragment key={`e${item.event.id}`}>
                                {dayLine}
                                {fold?.first ? <FoldedRow count={fold.count} open={fold.open} onToggle={() => toggleFold(fold.id)} /> : null}
                                {fold && !fold.open ? null : <EventLine e={item.event} time={time(item.at)} agents={agents} />}
                            </Fragment>
                        );
                    }
                    if (item.type === 'note') {
                        return (
                            <Fragment key={`n${item.note.id}`}>
                                {dayLine}
                                <MarkArea words={hits.has(item.note.id) ? result?.words : undefined}>
                                    <NoteBubble n={item.note} time={time(item.at)} found={found === item.note.id || current === item.note.id} hit={current === item.note.id} />
                                </MarkArea>
                            </Fragment>
                        );
                    }
                    const m = item.message;
                    const prev = items[i - 1];
                    const suggestable = Boolean(onSuggest) && m.direction === 'in' && (m.type !== 'erased' || Boolean(m.text));
                    return (
                        <Fragment key={m.id}>
                            {dayLine}
                            <MarkArea words={hits.has(m.id) ? result?.words : undefined}>
                                <MessageRow
                                    m={m}
                                    conversationId={c.id}
                                    customer={customer}
                                    first={newDay || prev?.type !== 'message' || authorKey(prev.message) !== authorKey(m)}
                                    spacing={spacing}
                                    bubbleClass={bubbleClass}
                                    textStyle={textStyle}
                                    time={time}
                                    when={when}
                                    latest={latestIn === m.id}
                                    menuOpen={menuFor === m.id}
                                    onMenu={onMenu}
                                    onSuggest={suggestable ? onSuggest : undefined}
                                    suggestBusy={suggestable && suggestBusy}
                                    suggesting={suggestable && suggestingId === m.id}
                                    onSaveQuestion={qaOn && m.direction === 'in' && m.text ? saveQuestion : undefined}
                                    onZoom={setZoom}
                                    onOpenQuoted={openQuoted}
                                    found={found === m.id || current === m.id}
                                    hit={current === m.id}
                                    onUnsent={m.status === 'failed' && m.id.startsWith(OPTIMISTIC_PREFIX) ? onUnsent : undefined}
                                    onHeld={m.held ? onHeld : undefined}
                                    onResend={canSend && m.problem?.retry ? resend : undefined}
                                    resending={resending === m.id}
                                    onEditText={canEdit ? editText : undefined}
                                    connectTo={m.problem?.fix === 'connection' ? connectTo : undefined}
                                    aiFix={aiReply.fixOf(m)}
                                    onAiReply={guest ? undefined : aiReply.show}
                                    onErase={canInbox && !guest && erasable(m) ? askErase : undefined}
                                />
                            </MarkArea>
                        </Fragment>
                    );
                })}
            </div>
            {apart ? (
                <PageButton className="igr:pt-3" loading={pages.loading === 'newer'} onClick={loadNewer}>
                    {pages.loading === 'newer' ? t('inboxSearch.newerLoading') : t('inboxSearch.newerShow')}
                </PageButton>
            ) : null}
            <div ref={bottom} />
            {qa ? (
                <LazyQuestionDialog
                    key={qa.id}
                    open={qaOpen}
                    onOpenChange={setQaOpen}
                    question={qa.question}
                    answer={qa.answer}
                    origin={{ conversationId: c.id, messageId: qa.id }}
                    aiAvailable={workspace.modules === undefined || workspace.modules.includes('ai')}
                />
            ) : null}
            <Dialog open={zoom !== null} onOpenChange={(o) => (o ? null : setZoom(null))}>
                {/* En el celular ocupa todo el ancho: con `w-auto`, la foto ampliada quedaba más pequeña que en el chat. */}
                <DialogContent className="igr:w-[95vw] igr:max-w-[95vw] igr:bg-black/95 igr:p-2 igr:sm:w-auto igr:sm:max-w-[95vw]">
                    <DialogTitle className="igr:sr-only">{t('inbox.attachment.image')}</DialogTitle>
                    {zoom ? (
                        <div className="igr:flex igr:flex-col igr:items-center igr:gap-2">
                            <img src={zoom.src} alt={t('inbox.attachment.image')} className="igr:max-h-[80dvh] igr:max-w-full igr:rounded-lg igr:object-contain" />
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-center igr:gap-x-5">
                                <a href={zoom.download} className={ZOOM_ACTION}>
                                    <Download className="igr:size-3.5" aria-hidden />
                                    {t('inbox.attachment.download')}
                                </a>
                                {canInbox && zoom.message ? (
                                    <button
                                        type="button"
                                        className={ZOOM_ACTION}
                                        onClick={() => {
                                            const m = zoom.message;
                                            setZoom(null);
                                            if (m) askErase(m);
                                        }}
                                    >
                                        <Trash2 className="igr:size-3.5" aria-hidden />
                                        {t('inboxFile.title.image')}
                                    </button>
                                ) : null}
                            </div>
                        </div>
                    ) : null}
                </DialogContent>
            </Dialog>
        </div>
        {away || apart || fresh > 0 ? (
            <button
                type="button"
                onClick={() => toEnd(true)}
                aria-label={fresh > 0 ? undefined : t('inbox.chat.toEnd')}
                title={fresh > 0 ? undefined : t('inbox.chat.toEnd')}
                className={cn(
                    'igr-pop igr:absolute igr:right-3 igr:bottom-3 igr:z-10 igr:inline-flex igr:h-10 igr:items-center igr:justify-center igr:gap-1.5 igr:rounded-full igr:border igr:bg-popover igr:text-support igr:font-medium igr:text-popover-foreground igr:shadow-md igr:outline-none igr:transition-colors igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:md:right-6',
                    fresh > 0 ? 'igr:pr-3 igr:pl-4' : 'igr:w-10',
                )}
            >
                {fresh > 0 ? t('inbox.chat.newMessages', { count: fresh }) : null}
                <ArrowDown className="igr:size-4" aria-hidden />
            </button>
        ) : null}
        {aiReply.dialog}
        {eraseDialog}
        </>
    );
}

/** Cuánto falta para el final del chat. */
const fromEnd = (el: Element): number => el.scrollHeight - el.scrollTop - el.clientHeight;

const center = ({ el, smooth }: { el: Element; smooth: boolean }): void => el.scrollIntoView({ block: 'center', behavior: smooth ? 'smooth' : 'auto' });

/** ¿La persona pidió menos movimiento en su equipo? */
const calm = (): boolean => typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/** «Ver mensajes anteriores» y, en un tramo viejo, «Ver mensajes más nuevos» (0.88.0). */
function PageButton({ className, loading, onClick, children }: { className: string; loading: boolean; onClick: () => void; children: ReactNode }) {
    return (
        <div className={cn('igr:flex igr:justify-center', className)}>
            <button
                type="button"
                onClick={onClick}
                disabled={loading}
                aria-busy={loading}
                className="igr:inline-flex igr:h-8 igr:items-center igr:gap-1.5 igr:rounded-full igr:border igr:bg-card igr:px-3.5 igr:text-support igr:font-medium igr:text-foreground igr:shadow-xs igr:outline-none igr:transition-colors igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:text-muted-foreground igr:pointer-coarse:h-10"
            >
                {loading ? <Loader2 className="igr:size-3.5 igr:animate-spin igr:motion-reduce:animate-none" aria-hidden /> : null}
                {children}
            </button>
        </div>
    );
}

/** Lo que se puede hacer con la foto ampliada, sobre el fondo oscuro. */
const ZOOM_ACTION = cn(
    'igr:inline-flex igr:items-center igr:gap-1.5 igr:rounded-md igr:text-caption igr:font-medium igr:text-white/90 igr:outline-none igr:hover:text-white igr:focus-visible:ring-2 igr:focus-visible:ring-white/70',
    TOUCH_TALL,
);

/** Lo que dice el sistema en la historia (el día, un cambio, una regla): una línea tranquila, sin borde ni sombra. */
const SYSTEM_PILL = 'igr:rounded-full igr:bg-card/80 igr:px-2.5 igr:py-0.5 igr:text-caption igr:text-muted-foreground';

/**
 * Una burbuja del chat (0.42.0, memorizada): sus props son estables entre pintadas (el mensaje conserva su identidad con
 * el «structural sharing» de TanStack Query y las funciones vienen de `useCallback`), así que solo se vuelve a pintar la
 * burbuja que cambió.
 */
const MessageRow = memo(function MessageRow({
    m,
    conversationId,
    customer,
    first,
    spacing,
    bubbleClass,
    textStyle,
    time,
    when,
    latest,
    menuOpen,
    onMenu,
    onSuggest,
    suggestBusy,
    suggesting,
    onSaveQuestion,
    onZoom,
    onOpenQuoted,
    found,
    hit,
    onUnsent,
    onHeld,
    onResend,
    resending,
    onEditText,
    connectTo,
    aiFix,
    onAiReply,
    onErase,
}: {
    m: ChatMessage;
    conversationId: string;
    customer: string;
    /** El primero de una tanda del mismo autor: lleva el nombre, más aire arriba y la esquina que lo une a su lado. */
    first: boolean;
    spacing: (typeof SPACING_CLASS)[keyof typeof SPACING_CLASS];
    bubbleClass: string;
    textStyle: CSSProperties;
    time: (iso: string | null) => string;
    /** Un momento próximo con su día. */
    when: (iso: string) => string;
    /** El último mensaje del cliente. */
    latest: boolean;
    menuOpen: boolean;
    onMenu: (messageId: string, open: boolean) => void;
    /** Solo en los mensajes del cliente con «Sugerir respuesta» disponible. */
    onSuggest?: (messageId: string) => void;
    suggestBusy: boolean;
    suggesting: boolean;
    /** Solo en los mensajes de texto del cliente de una tienda con reseñas (0.56.0). */
    onSaveQuestion?: ((messageId: string) => void) | undefined;
    onZoom: (z: Zoom) => void;
    /** Tocar la cita: ir a ese mensaje. */
    onOpenQuoted: (messageId: string) => void;
    /** Se acaba de llegar a él (una cita, lo que se buscó): se resalta un momento. */
    found: boolean;
    /** El resultado en el que se va al buscar en el chat (0.88.0): queda marcado mientras se busca. */
    hit: boolean;
    /** Solo en lo que no salió del navegador: reintentar, editar o quitar. */
    onUnsent?: ((clientId: string, action: UnsentAction) => void) | undefined;
    /** Solo en la última burbuja de un envío con la espera puesta (0.88.0): deshacerlo o, si no salió, reintentar, editar o quitar. */
    onHeld?: ((clientId: string, action: HeldAction) => void) | undefined;
    /** Solo en lo que la persona no recibió y sirve volver a enviar. */
    onResend?: ((messageId: string) => void) | undefined;
    resending: boolean;
    /** Llevar el texto a la caja; sin llegar, ahora no se puede escribir en el chat. */
    onEditText?: ((text: string) => boolean) | undefined;
    /** Dónde se arregla la conexión, si lo que falló es eso y esta persona puede. */
    connectTo?: string | undefined;
    /** Si esa respuesta de la IA ya está corregida. */
    aiFix: AiFix;
    /** Ver en qué se basó esa respuesta o corregirla. */
    onAiReply: ((turn: string, start: AiReplyStart) => void) | undefined;
    /** Solo en una foto o un archivo del cliente (0.88.0): borrarlo. */
    onErase?: ((m: ChatMessage) => void) | undefined;
}) {
    const { t } = useTranslation();
    const out = m.direction === 'out';
    const ai = m.author?.kind === 'ai';
    // Otro asistente conectado al mismo número (0.87.0): ni tu equipo ni tu IA.
    const other = m.author?.kind === 'other';
    const media = m.attachments.length > 0;
    const empty = emptyBubbleLabel(m);
    // Por qué no salió, en palabras del hub (`DeliveryProblem`) o de lo que pasó en el navegador.
    const problem = m.problem ?? null;
    const reason = problem?.text ?? m.failed_reason;
    const settled = (m.status === 'denied' || m.status === 'skipped') && !problem?.retry && !problem?.fix;
    const author = m.author === null ? null : m.author.kind === 'auto' ? t('inbox.chat.fromAuto') : ai ? t('inbox.chat.fromAi') : other ? t('otherAssistant.author') : m.author.name;
    const showAuthor = first && out && author !== null;
    const turn = ai ? m.ai_turn : null;
    const showReply = turn && onAiReply ? (start: AiReplyStart) => onAiReply(turn, start) : undefined;
    const meta = (
        <span className="igr-bubble-meta igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:whitespace-nowrap igr:tabular-nums">
            {m.edited ? <span>{t('inbox.chat.edited')}</span> : null}
            {time(m.at)}
            {out ? <DeliveryIcon m={m} /> : null}
        </span>
    );
    // La hora cierra el último renglón del texto si después no viene nada más; si no, va abajo de todo.
    const metaInText = Boolean(m.text) && !m.mail && !showReply && !m.sell && !m.transcript && !m.vision && (!out || visibleCards(m.cards).length === 0);
    const actions = (
        <MessageActions
            m={m}
            conversationId={conversationId}
            open={menuOpen}
            onOpenChange={(open) => onMenu(m.id, open)}
            latest={latest}
            onSuggest={onSuggest ? () => onSuggest(m.id) : undefined}
            suggestBusy={suggestBusy}
            suggesting={suggesting}
            onSaveQuestion={onSaveQuestion ? () => onSaveQuestion(m.id) : undefined}
            onAiReply={showReply}
            aiFix={aiFix}
            onErase={onErase ? () => onErase(m) : undefined}
        />
    );
    const row = (
        <div
            {...{ [MESSAGE_ATTR]: m.id }}
            className={cn(
                'igr:group igr:relative igr:flex igr:items-center igr:gap-1.5 igr:touch-pan-y igr:touch-pinch-zoom',
                out ? 'igr:justify-end' : 'igr:justify-start',
                first && spacing.author,
                m.reaction && 'igr:mb-3',
            )}
        >
            {/* La flecha que asoma al deslizar el mensaje con el dedo. */}
            <span className="igr-pull-mark igr:absolute igr:top-1/2 igr:left-0 igr:hidden igr:size-8 igr:-translate-y-1/2 igr:items-center igr:justify-center igr:rounded-full igr:bg-secondary igr:text-foreground igr:pointer-coarse:flex" aria-hidden>
                <Reply className="igr:size-4" />
            </span>
            {out ? actions : null}
            <div
                id={`msg-${m.id}`}
                data-hit={hit || undefined}
                // Tamaño e interlineado elegidos en «Apariencia del chat» (0.25.1).
                style={textStyle}
                className={cn(
                    'igr-pull igr:relative igr:max-w-[85%] igr:rounded-2xl igr:shadow-xs igr:sm:max-w-[72%] igr:pointer-coarse:select-none igr:[-webkit-touch-callout:none]',
                    media ? 'igr:p-1.5' : spacing.bubble,
                    !out && cn('igr:border igr:bg-card', first && 'igr:rounded-tl-md'),
                    out && first && 'igr:rounded-tr-md',
                    out && !ai && !other && bubbleClass,
                    other && 'igr:border igr:bg-muted igr:text-foreground',
                    ai && 'igr:border igr:border-ai-line igr:bg-ai-soft igr:text-foreground',
                    m.status === 'failed' && 'igr:ring-1 igr:ring-destructive-line',
                    found && FOUND_RING,
                )}
            >
                {showAuthor ? (
                    <p className={cn('igr:mb-0.5 igr:flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium', media && 'igr:px-2 igr:pt-1', ai ? 'igr:text-ai' : 'igr-bubble-meta')}>
                        {ai || other ? <Bot className="igr:size-3.5" aria-hidden /> : null}
                        {m.author?.kind === 'phone' ? <Smartphone className="igr:size-3.5" aria-hidden /> : null}
                        {m.author?.kind === 'auto' ? <Clock className="igr:size-3.5" aria-hidden /> : null}
                        {author}
                    </p>
                ) : (
                    <span className="igr:sr-only">{out ? (author ?? t('inbox.chat.team')) : customer}: </span>
                )}
                {m.quoted ? <QuotedBlock quoted={m.quoted} onOpen={onOpenQuoted} /> : null}
                {m.mail ? <MailHead mail={m.mail} out={out} inset={media} /> : null}
                {m.attachments.map((a, k) => (
                    <Fragment key={a.id ?? k}>
                        <Attachment a={a} at={m.at} onZoom={onErase ? (z) => onZoom({ ...z, message: m }) : onZoom} conversationId={conversationId} />
                        <FoundName a={a} />
                    </Fragment>
                ))}
                {m.location ? <LocationCard loc={m.location} /> : null}
                {m.order ? <OrderCard order={m.order} /> : null}
                {(m.contacts ?? []).map((contact, k) => (
                    <ContactCard key={k} contact={contact} />
                ))}
                <div className={cn(media && (m.mail ? 'igr:px-2 igr:pt-2 igr:pb-0.5' : 'igr:px-2 igr:pt-1 igr:pb-0.5'))}>
                    {m.type === 'revoked' ? <Aside>{t('inbox.chat.revoked')}</Aside> : null}
                    {m.type === 'erased' ? <ErasedLine m={m} /> : null}
                    {m.type === 'media_placeholder' ? <Aside>{t('inbox.chat.historyMedia')}</Aside> : null}
                    {empty ? <Aside>{t(`inbox.shared.empty.${empty}`)}</Aside> : null}
                    {m.template ? <p className="igr-bubble-meta igr:text-caption">{t('inbox.chat.template', { name: m.template })}</p> : null}
                    {(NOTED_TYPES as readonly string[]).includes(m.type) ? <Aside>{t(m.type === 'ephemeral' ? 'inbox.attachment.ephemeralNote' : `inbox.attachment.${m.type}`)}</Aside> : null}
                    {m.media_url && !media ? (
                        <a href={m.media_url} target="_blank" rel="noopener noreferrer nofollow" className="igr:text-support igr:font-medium igr:underline igr:underline-offset-2">
                            {t(`inbox.chat.${openLinkKey(m.type)}`)}
                        </a>
                    ) : null}
                    {/* Como lo ve el cliente (0.27.0): formato de WhatsApp, enlaces y tarjetas. */}
                    {/* Lo que escribe un cliente por correo no lleva ese formato (0.96.0). */}
                    {m.text ? m.mail && !out ? <MailText text={m.text} meta={metaInText ? meta : undefined} /> : <BubbleText text={m.text} meta={metaInText ? meta : undefined} named={m.mail !== undefined} /> : null}
                    {m.mail ? <MailFoot m={m} mail={m.mail} conversationId={conversationId} /> : null}
                    {out ? <BubbleCards cards={m.cards} /> : null}
                    <MediaUnderstood m={m} conversationId={conversationId} />
                    {out && m.sell ? <SellBadge sell={m.sell} /> : null}
                    {metaInText ? null : (
                        <div className="igr:mt-0.5 igr:flex igr:items-center igr:justify-end igr:gap-3">
                            {showReply ? <AiReplyLinks fix={aiFix} onShow={showReply} /> : null}
                            {meta}
                        </div>
                    )}
                    {/* Estaba en la fila y ya no debía salir (0.75.0): se dio de baja, ya compró, se canceló la campaña o alguien del
                        equipo se encargó. No hay nada que arreglar: se dice tranquilo. */}
                    {settled && reason ? <p className="igr-bubble-meta igr:text-caption">{t('inbox.delivery.notSentBecause', { reason })}</p> : null}
                    {m.status === 'deferred' && m.deferred_until ? (
                        <p className="igr-bubble-meta igr:text-caption">
                            {t('inbox.delivery.deferred', { when: when(m.deferred_until) })}
                            {m.deferred_reason && t(`inbox.delivery.deferredReason.${m.deferred_reason}`, { defaultValue: '' }) !== ''
                                ? ` · ${t(`inbox.delivery.deferredReason.${m.deferred_reason}`)}`
                                : ''}
                        </p>
                    ) : null}
                    {(m.degraded ?? []).map((d) => (
                        <p key={d} className="igr-bubble-meta igr:text-caption">
                            {t(`inbox.chat.degraded_${d}`, { defaultValue: '' })}
                        </p>
                    ))}
                </div>
                {m.reaction ? (
                    <span
                        className={cn(
                            'igr:absolute igr:-bottom-3 igr:rounded-full igr:border igr:bg-card igr:px-1.5 igr:py-0.5 igr:text-support igr:leading-none igr:shadow-xs',
                            out ? 'igr:left-2' : 'igr:right-2',
                        )}
                        role="img"
                        aria-label={t('inbox.shared.reacted', { emoji: m.reaction })}
                        title={t('inbox.shared.reacted', { emoji: m.reaction })}
                    >
                        {m.reaction}
                    </span>
                ) : null}
            </div>
            {out ? null : actions}
        </div>
    );
    if (m.held && onHeld) {
        return (
            <>
                {row}
                <HeldLine mark={m.held} canEdit={onEditText !== undefined} onAct={onHeld} />
            </>
        );
    }
    if (!reason || settled || !UNDELIVERED.has(m.status)) return row;
    const local = (action: UnsentAction) => () => onUnsent?.(m.id.slice(OPTIMISTIC_PREFIX.length), action);
    const text = m.type === 'text' && !media ? m.text : null;
    const failed: FailedAction[] = onUnsent
        ? [
              { key: 'retry', label: t('inbox.unsent.retry'), onClick: local('retry') },
              ...(onEditText ? [{ key: 'edit', label: t('inbox.unsent.edit'), onClick: local('edit') }] : []),
              { key: 'remove', label: t('inbox.unsent.remove'), onClick: local('remove') },
          ]
        : [
              ...(onResend ? [{ key: 'resend', label: t('inbox.unsent.resend'), onClick: () => onResend(m.id), busy: resending }] : []),
              ...(problem && onEditText && text ? [{ key: 'edit', label: t('inbox.unsent.edit'), onClick: () => void onEditText(text) }] : []),
              ...(connectTo !== undefined ? [{ key: 'connection', label: t('inbox.unsent.connection'), to: connectTo }] : []),
          ];
    return (
        <>
            {row}
            <FailedLine reason={reason} detail={problem?.detail} actions={failed} recover={problem?.fix === 'other_assistant'} />
        </>
    );
});

/** El mensaje al que se llegó. */
const FOUND_RING = 'igr:ring-2 igr:ring-primary/60';

/** Lo que la persona no recibió, según el hub (`Undelivered::STATUSES`). */
const UNDELIVERED: ReadonlySet<string> = new Set(['failed', 'bounced', 'denied', 'skipped']);

/** Lo que no es un texto del cliente sino una nota sobre el mensaje («Se eliminó…», «Se borra solo»). */
function Aside({ children }: { children: ReactNode }) {
    return <p className="igr-bubble-meta igr:text-caption igr:italic">{children}</p>;
}

/** Ubicación que compartió el cliente (0.10.2): nombre y dirección si los trae, y el botón para abrirla en el mapa. */
function LocationCard({ loc }: { loc: SharedLocation }) {
    const { t } = useTranslation();
    return (
        <a
            href={mapsUrl(loc)}
            target="_blank"
            rel="noopener noreferrer nofollow"
            className="igr:mb-1 igr:flex igr:min-w-56 igr:items-start igr:gap-2.5 igr:rounded-xl igr:bg-black/5 igr:p-2.5 igr:transition-colors igr:outline-none igr:hover:bg-black/10 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:dark:bg-white/5 igr:dark:hover:bg-white/10"
        >
            <span className="igr:flex igr:size-9 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-black/10 igr:dark:bg-white/10">
                <MapPin className="igr:size-4.5" aria-hidden />
            </span>
            <span className="igr:min-w-0">
                <span className="igr:block igr:font-medium igr:break-words">{loc.name ? <Marked text={loc.name} /> : t('inbox.shared.location')}</span>
                {loc.address ? (
                    <span className="igr-bubble-meta igr:block igr:text-caption igr:break-words">
                        <Marked text={loc.address} />
                    </span>
                ) : null}
                <span className="igr:mt-1 igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium igr:underline igr:underline-offset-2">
                    {t('inbox.shared.openMap')}
                    <ExternalLink className="igr:size-3" aria-hidden />
                </span>
            </span>
        </a>
    );
}

/** Tarjeta de contacto que compartió el cliente (0.10.2): nombre, empresa, correo y cada teléfono para copiarlo o escribirle. */
function ContactCard({ contact }: { contact: SharedContact }) {
    const { t } = useTranslation();
    return (
        <div className="igr:mb-1 igr:min-w-56 igr:rounded-xl igr:bg-black/5 igr:p-2.5 igr:dark:bg-white/5">
            <div className="igr:flex igr:items-center igr:gap-2.5">
                <Avatar name={contact.name} size="md" />
                <div className="igr:min-w-0">
                    <p className="igr:font-medium igr:break-words">
                        <Marked text={contact.name} />
                    </p>
                    {contact.company ? (
                        <p className="igr-bubble-meta igr:text-caption">
                            <Marked text={contact.company} />
                        </p>
                    ) : null}
                    {contact.email ? (
                        <p className="igr-bubble-meta igr:text-caption igr:break-all">
                            <Marked text={contact.email} />
                        </p>
                    ) : null}
                </div>
            </div>
            {contact.phones.length > 0 ? (
                <ul className="igr:mt-2 igr:space-y-1.5" aria-label={t('inbox.shared.phones', { name: contact.name })}>
                    {contact.phones.map((phone) => {
                        const wa = waMeUrl(phone);
                        return (
                            <li key={phone} className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                                <span className="igr:me-auto igr:text-support igr:tabular-nums">
                                    <Marked text={phone} />
                                </span>
                                <CopyButton value={phone} label={t('inbox.shared.copyPhone')} variant="ghost" size="sm" className="igr:h-7 igr:px-2" />
                                {wa ? (
                                    <a
                                        href={wa}
                                        target="_blank"
                                        rel="noopener noreferrer nofollow"
                                        className="igr:inline-flex igr:h-7 igr:items-center igr:gap-1 igr:rounded-md igr:px-2 igr:text-caption igr:font-medium igr:underline igr:underline-offset-2 igr:outline-none igr:hover:bg-black/5 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:dark:hover:bg-white/10"
                                    >
                                        <MessageCircle className="igr:size-3.5" aria-hidden />
                                        {t('inbox.shared.writeOnWhatsApp')}
                                    </a>
                                ) : null}
                            </li>
                        );
                    })}
                </ul>
            ) : null}
        </div>
    );
}

/** ¿El archivo dice su nombre? Una foto, un audio, un video o uno que no se guardó, no. */
const showsName = (a: ChatAttachment): boolean => a.id !== undefined && a.ready === true && !['image', 'sticker', 'audio', 'video'].includes(attachmentView(a.kind, a.mime));

/** El nombre de un archivo que no lo muestra, cuando es por lo que se encontró (0.88.0). */
function FoundName({ a }: { a: ChatAttachment }) {
    const found = useHasMark(a.name);
    if (!found || !a.name || showsName(a)) return null;
    return (
        <p className="igr-bubble-meta igr:px-2 igr:pt-1 igr:text-caption igr:break-words">
            <Marked text={a.name} />
        </p>
    );
}

function Attachment({ a, at, onZoom, conversationId }: { a: ChatAttachment; at: string | null; onZoom: (z: Zoom) => void; conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const named = useHasMark(a.name);
    const view = attachmentView(a.kind, a.mime);
    // Lo compartido sin tipo todavía (0.71.1) se nombra por lo que es («Publicación», «Historia»), no como documento.
    const shared = sharedKind(a.kind);
    const label = shared !== null && !a.ready ? t(`inbox.attachment.shared.${shared}`) : t(`inbox.attachment.${view}`, { defaultValue: a.kind });
    if (a.local) return <LocalAttachment a={a} label={label} preview={a.local.preview} />;
    const gone = a.problem?.code;
    if (a.id && !a.ready && a.name && isMailFileGone(gone)) return <MailFileGone a={a} code={gone} locale={workspace.locale} />;
    if (a.id && !a.ready && a.problem) {
        return <FailedAttachment key={`${a.problem.code}:${a.problem.at ?? ''}`} label={label} id={a.id} problem={a.problem} conversationId={conversationId} />;
    }
    if (!a.id || !a.ready) {
        return <PendingAttachment label={label} a={a} at={at} conversationId={conversationId} />;
    }
    const src = attachmentUrl(workspace.id, a.id);
    const download = attachmentUrl(workspace.id, a.id, true);
    if (view === 'image' || view === 'sticker') {
        return (
            <button type="button" className="igr:block igr:overflow-hidden igr:rounded-xl igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring" onClick={() => onZoom({ src, download })}>
                <img
                    src={src}
                    alt={label}
                    loading="lazy"
                    className={cn(view === 'sticker' ? 'igr:size-32 igr:object-contain' : 'igr:max-h-80 igr:w-full igr:min-w-40 igr:object-cover')}
                />
            </button>
        );
    }
    if (view === 'audio') {
        return <audio controls preload="none" src={src} className="igr:h-10 igr:w-64 igr:max-w-full" aria-label={label} />;
    }
    if (view === 'video') {
        return <video controls preload="none" src={src} className="igr:max-h-80 igr:w-full igr:rounded-xl igr:bg-black" aria-label={label} />;
    }
    return (
        <a
            href={download}
            className="igr:flex igr:min-w-52 igr:items-center igr:gap-3 igr:rounded-xl igr:bg-black/5 igr:px-3 igr:py-2.5 igr:outline-none igr:hover:bg-black/10 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:dark:bg-white/5 igr:dark:hover:bg-white/10"
        >
            <span className="igr:flex igr:size-9 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-destructive-soft igr:text-destructive">
                <FileText className="igr:size-4.5" aria-hidden />
            </span>
            <span className="igr:min-w-0 igr:flex-1">
                {/* Con qué nombre se mandó (0.87.0); sin nombre, qué es. Completo si se encontró por su nombre: lo buscado puede ir al final. */}
                <span className={cn('igr:block igr:text-support igr:font-medium', named ? 'igr:break-words' : 'igr:truncate')} title={a.name ?? undefined}>
                    {a.name ? <Marked text={a.name} /> : docLabel(a.mime, t)}
                </span>
                <span className="igr-bubble-meta igr:block igr:text-caption">
                    {a.name ? `${docLabel(a.mime, t)} · ` : ''}
                    {formatBytes(a.size, workspace.locale)}
                </span>
            </span>
            <Download className="igr-bubble-meta igr:size-4 igr:shrink-0" aria-hidden />
        </a>
    );
}

/** Un archivo que todavía no sale (0.88.0): la foto o el audio se ven desde este aparato; de lo demás, su nombre y cuánto pesa. */
function LocalAttachment({ a, label, preview }: { a: ChatAttachment; label: string; preview: string | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (a.kind === 'image' && preview) return <img src={preview} alt={label} className="igr:max-h-80 igr:w-full igr:min-w-40 igr:rounded-xl igr:object-cover" />;
    if (a.kind === 'audio' && preview) return <audio controls preload="none" src={preview} className="igr:h-10 igr:w-64 igr:max-w-full" aria-label={label} />;
    return (
        <div className="igr:flex igr:min-w-52 igr:items-center igr:gap-3 igr:rounded-xl igr:bg-black/5 igr:px-3 igr:py-2.5 igr:dark:bg-white/5">
            <span className="igr:flex igr:size-9 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-black/10 igr:dark:bg-white/10">
                <FileText className="igr:size-4.5" aria-hidden />
            </span>
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:block igr:truncate igr:text-support igr:font-medium">{a.name ?? label}</span>
                <span className="igr-bubble-meta igr:block igr:text-caption">
                    {a.kind === 'document' ? docLabel(a.mime, t) : label} · {formatBytes(a.size, workspace.locale)}
                </span>
            </span>
        </div>
    );
}

/** «Documento PDF», «Documento de Word», «Hoja de cálculo»… */
function docLabel(mime: string | null, t: (k: string) => string): string {
    const m = (mime ?? '').toLowerCase();
    if (m === 'application/pdf') return t('inbox.attachment.pdf');
    if (m.includes('word')) return t('inbox.attachment.word');
    if (m.includes('excel') || m.includes('spreadsheet')) return t('inbox.attachment.sheet');
    return t('inbox.attachment.document');
}

/**
 * Un archivo que todavía no está guardado: «guardándose…» mientras el hub lo intenta y, si pasaron
 * `MEDIA_PENDING_MS` sin guardarse ni motivo (un archivo de antes de la 0.23.4 o un trabajo perdido), como no guardado
 * con «Volver a intentar».
 */
function PendingAttachment({ label, a, at, conversationId }: { label: string; a: ChatAttachment; at: string | null; conversationId: string }) {
    const { t } = useTranslation();
    const [now, setNow] = useState(() => Date.now());
    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 30_000);
        return () => window.clearInterval(timer);
    }, []);
    if (a.id !== undefined && attachmentLost(a, at, now)) {
        return <FailedAttachment label={label} id={a.id} problem={{ code: 'download' }} conversationId={conversationId} />;
    }
    return (
        <p className="igr-bubble-meta igr:flex igr:items-center igr:gap-1.5 igr:rounded-xl igr:bg-black/5 igr:px-3 igr:py-2 igr:text-caption igr:italic igr:dark:bg-white/5">
            <FileText className="igr:size-3.5 igr:shrink-0" aria-hidden />
            {label}
            {a.id !== undefined ? ` · ${t('inbox.attachment.loading')}` : null}
        </p>
    );
}

/** Un archivo que no se pudo guardar (0.23.4): por qué, en palabras, y «Volver a intentar» si sirve. */
function FailedAttachment({ label, id, problem, conversationId }: { label: string; id: string; problem: MediaProblem; conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useConversationActions(workspace.id, conversationId);
    // Después de «Volver a intentar», «guardándose…» hasta que llegue el archivo o un motivo nuevo (otra `key`).
    const [retried, setRetried] = useState(false);
    const text = problemText(problem);
    if (retried) {
        return (
            <p className="igr-bubble-meta igr:flex igr:items-center igr:gap-1.5 igr:rounded-xl igr:bg-black/5 igr:px-3 igr:py-2 igr:text-caption igr:italic igr:dark:bg-white/5" role="status">
                <FileText className="igr:size-3.5 igr:shrink-0" aria-hidden />
                {label} · {t('inbox.attachment.loading')}
            </p>
        );
    }
    return (
        <div className="igr:rounded-xl igr:bg-black/5 igr:px-3 igr:py-2 igr:text-caption igr:dark:bg-white/5" role="status">
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:font-medium">
                <FileText className="igr:size-3.5 igr:shrink-0" aria-hidden />
                {label} · {t('inbox.attachment.failed')}
            </p>
            <p className="igr-bubble-meta igr:mt-0.5 igr:flex igr:items-start igr:gap-1.5">
                <AlertCircle className="igr:mt-px igr:size-3.5 igr:shrink-0" aria-hidden />
                <span className="igr:min-w-0 igr:break-words">{t(`inbox.attachment.problems.${text.key}`, text.values)}</span>
            </p>
            {text.retry ? (
                <button
                    type="button"
                    disabled={actions.understand.isPending}
                    onClick={() => actions.understand.mutate(id, { onSuccess: () => setRetried(true), onError: (e) => toast.error(errorMessage(e, t)) })}
                    className="igr:mt-1 igr:inline-flex igr:items-center igr:gap-1 igr:rounded-md igr:px-1.5 igr:py-0.5 igr:font-medium igr:text-primary igr:outline-none igr:hover:bg-primary/10 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:opacity-60"
                >
                    <RotateCw className={cn('igr:size-3', actions.understand.isPending && 'igr:animate-spin igr:motion-reduce:animate-none')} aria-hidden />
                    {t('inbox.attachment.retry')}
                </button>
            ) : null}
        </div>
    );
}

/** `found` y `hit` (0.88.0): si se llegó a ella y si es el resultado en el que se va al buscar en el chat. */
interface NoteProps {
    n: ConversationNote;
    time: string;
    found: boolean;
    hit: boolean;
}

/** Una nota interna entre los mensajes: solo la ve el equipo (el cliente nunca). */
function NoteBubble(note: NoteProps) {
    const { n, time, found, hit } = note;
    const { t } = useTranslation();
    const text = messageTextStyle(useChatPrefs());
    if (n.for_ai) return <InstructionBubble {...note} />;
    return (
        <div className="igr:my-1.5 igr:flex igr:justify-center">
            <div
                id={`msg-${n.id}`}
                data-hit={hit || undefined}
                style={text}
                className={cn(
                    'igr:w-full igr:max-w-[85%] igr:rounded-xl igr:border igr:border-warning-line igr:bg-warning-soft igr:px-3.5 igr:py-2 igr:text-foreground igr:sm:max-w-[72%]',
                    found && FOUND_RING,
                )}
            >
                {/* «La automatización «…»» puede ser larga (0.93.0): en el celular ocupa su línea y «solo tu equipo» baja, sin encoger los íconos. */}
                <p className="igr:mb-0.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:text-caption">
                    <span className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5">
                        {n.by_ai ? <Bot className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden /> : <StickyNote className="igr:size-3.5 igr:shrink-0 igr:text-warning-icon" aria-hidden />}
                        <span className="igr:font-medium igr:text-warning">{n.by_ai ? t('inbox.notes.byAi') : (n.author ?? t('inbox.notes.team'))}</span>
                    </span>
                    <span className="igr:inline-flex igr:items-center igr:gap-1 igr:whitespace-nowrap igr:text-muted-foreground">
                        <span className="igr:max-sm:hidden">·</span>
                        <Lock className="igr:size-3" aria-hidden />
                        {t('inbox.notes.private')}
                    </span>
                </p>
                <NoteText n={n} meta={<span className="igr:text-caption igr:whitespace-nowrap igr:text-muted-foreground igr:tabular-nums">{time}</span>} />
            </div>
        </div>
    );
}

/** Una instrucción para la IA en este chat (0.16.0): quién la dejó y si sigue rigiendo o ya no (la quitaron o se cerró el chat). */
function InstructionBubble({ n, time, found, hit }: NoteProps) {
    const { t } = useTranslation();
    const text = messageTextStyle(useChatPrefs());
    return (
        <div className="igr:my-1.5 igr:flex igr:justify-center">
            <div
                id={`msg-${n.id}`}
                data-hit={hit || undefined}
                style={text}
                className={cn(
                    'igr:w-full igr:max-w-[85%] igr:rounded-xl igr:border igr:px-3.5 igr:py-2 igr:sm:max-w-[72%]',
                    n.active ? 'igr:border-ai-line igr:bg-ai-soft igr:text-foreground' : 'igr:border-dashed igr:border-border-strong igr:bg-card igr:text-muted-foreground',
                    found && FOUND_RING,
                )}
            >
                <p className="igr:mb-0.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:text-caption">
                    <Sparkles className={cn('igr:size-3.5', n.active && 'igr:text-ai-icon')} aria-hidden />
                    <span className={cn('igr:font-medium', n.active && 'igr:text-ai')}>{t('inbox.instructions.bubble', { name: n.author ?? t('inbox.notes.team') })}</span>
                    <span className="igr:text-muted-foreground">· {t(n.active ? 'inbox.instructions.active' : 'inbox.instructions.inactive')}</span>
                </p>
                <p className={cn('igr:whitespace-pre-wrap igr:break-words', !n.active && 'igr:line-through igr:decoration-1')}>
                    <Marked text={n.body} />
                </p>
                <p className="igr:mt-0.5 igr:text-right igr:text-caption igr:text-muted-foreground igr:tabular-nums">{time}</p>
            </div>
        </div>
    );
}

function EventLine({ e, time, agents }: { e: ChatEvent; time: string; agents: InboxAiAgent[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const line = eventLine(e);
    if (!line) return null;
    const named = e.kind.startsWith('agent_') ? agentNames(line.values, agents, t('inbox.agents.gone')) : line.values;
    const values = {
        ...named,
        reason: named.reason ? t(`inbox.handoff.reasons.${named.reason}`, { defaultValue: t('inbox.handoff.reasons.other') }) : '',
        // «Enviar más tarde» (0.32.0): la fecha en la hora del negocio.
        // Un seguimiento que salió por otro canal (0.73.0).
        ...(named.channel ? { channel: channelWord(t, named.channel) } : {}),
        ...(named.when ? { when: formatDateTime(named.when, workspace.locale, workspace.timezone) } : {}),
    };
    return (
        <div className="igr:flex igr:justify-center igr:py-0.5">
            <p className={cn(SYSTEM_PILL, 'igr:flex igr:max-w-[90%] igr:items-start igr:gap-1.5 igr:rounded-2xl igr:text-pretty', e.kind === 'handoff' && 'igr:text-foreground')}>
                <EventIcon e={e} />
                <span>
                    <FlowNamed e={e} text={t(line.key, values)} />{' '}
                    {e.kind === 'other_mail' && e.data.state === 'held' ? (
                        <Link to={otherMailPath(workspace.id)} className="igr:underline igr:underline-offset-2 igr:hover:text-foreground">
                            {t('otherMail.event.see')}
                        </Link>
                    ) : null}{' '}
                    <span className="igr:whitespace-nowrap igr:text-muted-foreground igr:tabular-nums">· {time}</span>
                </span>
            </p>
        </div>
    );
}

/** Si lo hizo una automatización (0.93.0), su nombre la abre: así se entiende por qué pasó y se puede cambiar. */
function FlowNamed({ e, text }: { e: ChatEvent; text: string }) {
    const { workspace } = useWorkspace();
    const sees = useCan('viewDashboards');
    const { flow, name } = e.actor;
    const at = flow && name && sees ? text.indexOf(name) : -1;
    if (at < 0 || !name) return text;
    return (
        <>
            {text.slice(0, at)}
            <Link to={`/w/${workspace.id}/flujos/${flow}`} className="igr:underline igr:underline-offset-2 igr:hover:text-foreground">
                {name}
            </Link>
            {text.slice(at + name.length)}
        </>
    );
}

function EventIcon({ e }: { e: ChatEvent }) {
    const cls = 'igr:mt-0.5 igr:size-3 igr:shrink-0';
    if (e.kind === 'handoff') return <Hand className={cn(cls, 'igr:text-warning-icon')} aria-hidden />;
    if (e.kind === 'ai_mode') return e.data.reason === 'team' ? <Pause className={cls} aria-hidden /> : <Bot className={cn(cls, 'igr:text-ai-icon')} aria-hidden />;
    if (e.kind === 'status' || e.kind === 'outcome') return <CheckCircle2 className={cn(cls, 'igr:text-success-icon')} aria-hidden />;
    if (e.kind === 'label') return <Tag className={cls} aria-hidden />;
    if (e.kind === 'contact_field') return <UserPen className={cls} aria-hidden />;
    if (e.kind === 'team_notified' || e.kind === 'order_check') return <BellRing className={cls} aria-hidden />;
    if (e.kind === 'team_question_withdrawn') return <ShieldQuestionMark className={cls} aria-hidden />;
    if (e.data.kind === 'approval' && (e.kind === 'team_question' || e.kind === 'team_answered' || e.kind === 'team_question_expired')) {
        return <ShieldQuestionMark className={cn(cls, e.kind === 'team_question_expired' || e.data.decision === 'unsure' ? 'igr:text-warning-icon' : 'igr:text-ai-icon')} aria-hidden />;
    }
    if (e.kind === 'team_question' || e.kind === 'team_answered') return <MessageCircleQuestion className={cn(cls, 'igr:text-ai-icon')} aria-hidden />;
    if (e.kind === 'team_question_expired') return <MessageCircleQuestion className={cn(cls, 'igr:text-warning-icon')} aria-hidden />;
    if (e.kind === 'follow_up' || e.kind === 'follow_up_on') return <Repeat className={cls} aria-hidden />;
    if (e.kind === 'ai_quiet') return <Bot className={cls} aria-hidden />;
    if (e.kind === 'follow_up_off') return <Repeat className={cls} aria-hidden />;
    if (e.kind === 'scheduled' || e.kind === 'scheduled_cancelled') return <Clock className={cls} aria-hidden />;
    if (e.kind === 'scheduled_failed') return <AlertCircle className={cn(cls, 'igr:text-destructive-icon')} aria-hidden />;
    if (e.kind === 'action') return <Workflow className={cn(cls, e.data.status === 'failed' && 'igr:text-destructive-icon')} aria-hidden />;
    if (e.kind === 'chat_task') return <CirclePlus className={cls} aria-hidden />;
    if (e.kind === 'review_requested') return <ShieldAlert className={cn(cls, 'igr:text-warning-icon')} aria-hidden />;
    if (e.kind === 'agent_routed' || e.kind === 'agent_transferred' || e.kind === 'agent_changed') return <ArrowRightLeft className={cls} aria-hidden />;
    if (e.kind === 'visitor_rating') return <Star className={cn(cls, 'igr:text-warning-icon')} aria-hidden />;
    if (e.kind === 'call') {
        const talked = e.data.call_status === 'completed' || e.data.call_status === 'answered';
        return talked ? <PhoneIncoming className={cn(cls, 'igr:text-success-icon')} aria-hidden /> : <PhoneMissed className={cn(cls, 'igr:text-destructive-icon')} aria-hidden />;
    }
    if (e.kind === 'other_assistant') return <Bot className={cls} aria-hidden />;
    if (e.kind === 'other_mail') return <Mail className={cn(cls, e.data.state === 'held' && 'igr:text-warning-icon')} aria-hidden />;
    if (e.kind === 'identity_check') {
        if (identityKnown(e)) return <ShieldCheck className={cn(cls, 'igr:text-success-icon')} aria-hidden />;
        return e.data.state === 'unsent' || e.data.state === 'shared' ? <ShieldAlert className={cn(cls, 'igr:text-warning-icon')} aria-hidden /> : <ShieldQuestionMark className={cls} aria-hidden />;
    }
    return <UserRoundCheck className={cls} aria-hidden />;
}

function DeliveryIcon({ m }: { m: ChatMessage }) {
    const { t } = useTranslation();
    if (m.read_at) return <CheckCheck className="igr:size-3.5 igr:text-info-icon" role="img" aria-label={t('inbox.delivery.read')} />;
    if (m.delivered_at) return <CheckCheck className="igr:size-3.5" role="img" aria-label={t('inbox.delivery.delivered')} />;
    if (m.status === 'sent') return <Check className="igr:size-3.5" role="img" aria-label={t('inbox.delivery.sent')} />;
    if (['failed', 'bounced', 'denied', 'skipped'].includes(m.status)) return <AlertCircle className="igr:size-3.5 igr:text-destructive-icon" role="img" aria-label={t('inbox.delivery.notSent')} />;
    const label = m.status === 'sending' ? 'sending' : m.status === 'deferred' ? 'deferredShort' : 'queued';
    return <Clock className="igr:size-3.5" role="img" aria-label={t(`inbox.delivery.${label}`)} />;
}
