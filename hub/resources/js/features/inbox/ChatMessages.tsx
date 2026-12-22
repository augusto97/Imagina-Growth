import { AlertCircle, ArrowRightLeft, BellRing, Bot, Check, CheckCheck, CheckCircle2, CirclePlus, Clock, Download, ExternalLink, FileText, Hand, Loader2, Lock, MapPin, MessageCircle, MessageCircleQuestion, MoreHorizontal, Pause, PhoneIncoming, PhoneMissed, Repeat, RotateCw, ShieldAlert, Smartphone, Sparkles, Star, StickyNote, Tag, UserPen, UserRoundCheck, Workflow } from 'lucide-react';
import { type CSSProperties, Fragment, memo, useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { CopyButton } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { FoldedRow } from '@/components/ui/folded-row';
import { errorMessage } from '@/features/contacts/errors';
import { nextAnswer } from '@/features/reviews/qa';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { foldMarks } from '@/lib/fold';
import { formatDate, formatDateTime } from '@/lib/format';
import { toast } from '@/stores/toast';
import { agentNames, inboxAgentOptions } from './aiAgents';
import { attachmentUrl, useChatHistory, useConversationActions } from './api';
import { LONG_PRESS_ATTR, useLongPress } from './gestures';
import { LazyQuestionDialog } from './LazyQuestionDialog';
import {
    attachmentView,
    BUBBLE_CLASS,
    chatTime,
    chatWhen,
    dayKey,
    emptyBubbleLabel,
    eventLine,
    formatBytes,
    mapsUrl,
    messageTextStyle,
    NOTED_TYPES,
    openLinkKey,
    sellsOnline,
    sharedKind,
    SPACING_CLASS,
    timeline,
    type TimelineItem,
    WALLPAPER_CLASS,
    waMeUrl,
    withHistory,
} from './lib';
import { BubbleCards, BubbleText, OrderCard, QuotedBlock, ReplyButton } from './Bubble';
import { useChatPrefs } from './prefs';
import type { ChatAttachment, ChatEvent, ChatMessage, ConversationDetail, ConversationNote, InboxAiAgent, MediaProblem, SharedContact, SharedLocation } from './types';
import { MediaUnderstood, SellBadge } from './Understanding';
import { attachmentLost, problemText } from './understanding';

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

type Zoom = { src: string; download: string };

/** Cuántas páginas de mensajes anteriores se cargan, como mucho, para llegar al mensaje de una cita. */
const SEEK_PAGES = 15;

/**
 * Los mensajes con la historia del chat (traspasos, pausas de la IA, quién lo tomó, cierres) y las notas internas del
 * equipo en su lugar, separados por día (0.9.0). Las fotos, los audios, los videos y los documentos se ven dentro del
 * chat. El fondo, el color de las burbujas del equipo, el tamaño del texto y qué tan juntas van las elige cada persona.
 * Desde la 0.16.0, la transcripción de las notas de voz, lo que la IA ve en una foto o un PDF, el estado de los enlaces
 * de pago y, con `onSuggest`, «Sugerir respuesta» sobre un mensaje del cliente. Desde la 0.56.0, en una tienda con
 * reseñas, el menú de un mensaje de texto del cliente trae «Guardar como pregunta de un producto» (con la respuesta que
 * le siguió en el chat).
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
    // «Ver mensajes anteriores» (0.26.1): lo cargado se junta con el chat sin repetir.
    const older = useChatHistory(workspace.id, c);
    const shown = useMemo(() => withHistory(c, older.history), [c, older.history]);
    const items = useMemo(() => timeline(shown.messages, shown.events, shown.hasMore, shown.notes), [shown]);
    // El día de cada elemento, una vez: separa los días y corta los pliegues.
    const days = useMemo(() => items.map((item) => dayKey(item.at || null, timezone)), [items, timezone]);
    // Tres o más eventos del sistema seguidos (asignaciones, estados, IA) van plegados en una línea (0.19.0).
    const [openFolds, setOpenFolds] = useState<ReadonlySet<string>>(() => new Set());
    const folds = useMemo(() => {
        const dayOf = new Map<TimelineItem, string>(items.map((item, i) => [item, days[i] ?? '']));
        return foldMarks(items, {
            isSystem: (item) => item.type === 'event',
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
    // En el celular, mantener presionado un mensaje del cliente pide la sugerencia de la IA para él.
    const longPress = useLongPress((id) => onSuggest?.(id), Boolean(onSuggest));
    // Baja al final cuando llega algo nuevo al final (no cuando se cargan mensajes anteriores arriba).
    const lastKey = itemKey(items[items.length - 1]);
    useEffect(() => {
        atBottom.current = true;
        bottom.current?.scrollIntoView({ block: 'end' });
    }, [lastKey]);
    // Al cargar lo anterior, lo que se estaba viendo queda en su lugar: se corre lo que creció arriba.
    const anchor = useRef<{ height: number; top: number } | null>(null);
    const loadOlder = () => {
        const el = scroller.current;
        if (el) anchor.current = { height: el.scrollHeight, top: el.scrollTop };
        atBottom.current = false;
        older.loadOlder();
    };
    useLayoutEffect(() => {
        const el = scroller.current;
        const a = anchor.current;
        if (!el || !a) return;
        anchor.current = null;
        el.scrollTop = el.scrollHeight - a.height + a.top;
    }, [older.history]);
    useEffect(() => {
        if (older.error) toast.error(t('inbox.chat.olderFailed'), errorMessage(older.error, t));
    }, [older.error, t]);
    // Tocar una cita lleva a ese mensaje (0.79.0): si es de más arriba, se cargan los anteriores hasta encontrarlo.
    const [seeking, setSeeking] = useState<string | null>(null);
    /** La página que ya se pidió para esta búsqueda y cuántas van. */
    const asked = useRef<{ cursor: string | null; pages: number }>({ cursor: null, pages: 0 });
    const [found, setFound] = useState<string | null>(null);
    const openQuoted = useCallback((id: string) => {
        asked.current = { cursor: null, pages: 0 };
        setSeeking(id);
    }, []);
    useEffect(() => {
        if (seeking === null || older.loading) return undefined;
        const timer = window.setTimeout(() => {
            const el = document.getElementById(`msg-${seeking}`);
            if (el !== null) {
                atBottom.current = false;
                el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                setFound(seeking);
                setSeeking(null);
            } else if (older.canLoad && asked.current.cursor !== older.cursor && asked.current.pages < SEEK_PAGES) {
                asked.current = { cursor: older.cursor, pages: asked.current.pages + 1 };
                loadOlder();
            } else if (!older.canLoad || older.error || asked.current.pages >= SEEK_PAGES) {
                setSeeking(null);
                if (!older.error) toast.info(t('inbox.bubble.quotedNotLoaded'));
            }
        }, 0);
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps -- solo cuando se busca o termina de cargar una página
    }, [seeking, older.loading, older.cursor, older.error]);
    useEffect(() => {
        if (found === null) return undefined;
        const timer = window.setTimeout(() => setFound(null), 1800);
        return () => window.clearTimeout(timer);
    }, [found]);
    useEffect(() => {
        const el = content.current;
        if (!el || typeof ResizeObserver === 'undefined') return undefined;
        const observer = new ResizeObserver(() => {
            if (atBottom.current && scroller.current) scroller.current.scrollTop = scroller.current.scrollHeight;
        });
        observer.observe(el);
        return () => observer.disconnect();
    }, []);
    // El formateador de la hora se reutiliza (`chatTime`): antes se creaba uno por burbuja en cada pintada.
    const time = useCallback((iso: string | null) => chatTime(iso, locale, timezone), [locale, timezone]);
    const when = useCallback((iso: string) => chatWhen(iso, locale, timezone, new Date(), t), [locale, timezone, t]);
    const bubbleClass = BUBBLE_CLASS[prefs.bubble];
    const suggestBusy = Boolean(suggestingId);
    // «Guardar como pregunta de un producto» (0.56.0): en una tienda con el módulo de reseñas, para quien atiende o maneja
    // marketing. La pregunta es el texto del cliente y la respuesta, el mensaje que el negocio mandó después.
    const canInbox = useCan('useInbox');
    const canMarketing = useCan('manageMarketing');
    const qaOn = sellsOnline(workspace) && (workspace.modules === undefined || workspace.modules.includes('reviews')) && (canInbox || canMarketing);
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

    return (
        <div
            ref={scroller}
            onScroll={(e) => {
                const el = e.currentTarget;
                atBottom.current = el.scrollHeight - el.scrollTop - el.clientHeight < 80;
            }}
            className={cn('igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:px-3 igr:py-4 igr:md:px-6', WALLPAPER_CLASS[prefs.wallpaper])}
            role="log"
            aria-live="polite"
            aria-label={t('inbox.chat.messages')}
            {...longPress}
        >
            {c.messages.length === 0 ? <p className="igr:py-8 igr:text-center igr:text-xs igr:text-muted-foreground">{t('inbox.chat.noMessages')}</p> : null}
            {older.canLoad ? (
                <div className="igr:flex igr:justify-center igr:pb-3">
                    <button
                        type="button"
                        onClick={loadOlder}
                        disabled={older.loading}
                        aria-busy={older.loading}
                        className="igr:inline-flex igr:items-center igr:gap-1.5 igr:rounded-full igr:border igr:bg-card/95 igr:px-3 igr:py-1 igr:text-caption igr:font-medium igr:text-muted-foreground igr:shadow-xs igr:hover:text-foreground igr:disabled:opacity-70"
                    >
                        {older.loading ? <Loader2 className="igr:size-3.5 igr:animate-spin" aria-hidden /> : null}
                        {older.loading ? t('inbox.chat.olderLoading') : t('inbox.chat.olderShow')}
                    </button>
                </div>
            ) : null}
            <div ref={content} className={cn('igr:mx-auto igr:flex igr:max-w-3xl igr:flex-col', spacing.list)}>
                {items.map((item, i) => {
                    const day = days[i] ?? '';
                    const newDay = day !== '' && day !== (i > 0 ? (days[i - 1] ?? '') : '');
                    const dayLine = newDay ? (
                        <div className="igr:flex igr:justify-center igr:py-2">
                            <span className="igr:rounded-full igr:border igr:bg-card/95 igr:px-2.5 igr:py-0.5 igr:text-[11px] igr:font-medium igr:text-muted-foreground igr:shadow-xs">
                                {formatDate(item.at, locale, timezone)}
                            </span>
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
                                <NoteBubble n={item.note} time={time(item.at)} />
                            </Fragment>
                        );
                    }
                    const m = item.message;
                    const prev = items[i - 1];
                    const showAuthor = m.direction === 'out' && m.author !== null && (newDay || prev?.type !== 'message' || authorKey(prev.message) !== authorKey(m));
                    const suggestable = Boolean(onSuggest) && m.direction === 'in';
                    return (
                        <Fragment key={m.id}>
                            {dayLine}
                            <MessageRow
                                m={m}
                                conversationId={c.id}
                                workspaceId={workspace.id}
                                showAuthor={showAuthor}
                                spacing={spacing}
                                bubbleClass={bubbleClass}
                                textStyle={textStyle}
                                time={time}
                                when={when}
                                onSuggest={suggestable ? onSuggest : undefined}
                                suggestBusy={suggestable && suggestBusy}
                                suggesting={suggestable && suggestingId === m.id}
                                onSaveQuestion={qaOn && m.direction === 'in' && m.text ? saveQuestion : undefined}
                                onZoom={setZoom}
                                onOpenQuoted={openQuoted}
                                found={found === m.id}
                            />
                        </Fragment>
                    );
                })}
            </div>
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
                <DialogContent className="igr:w-auto igr:max-w-[95vw] igr:bg-black/95 igr:p-2 igr:sm:max-w-[95vw]">
                    <DialogTitle className="igr:sr-only">{t('inbox.attachment.image')}</DialogTitle>
                    {zoom ? (
                        <div className="igr:flex igr:flex-col igr:items-center igr:gap-2">
                            <img src={zoom.src} alt={t('inbox.attachment.image')} className="igr:max-h-[80dvh] igr:max-w-full igr:rounded-lg igr:object-contain" />
                            <a href={zoom.download} className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-xs igr:font-medium igr:text-white/90 igr:hover:text-white">
                                <Download className="igr:size-3.5" aria-hidden />
                                {t('inbox.attachment.download')}
                            </a>
                        </div>
                    ) : null}
                </DialogContent>
            </Dialog>
        </div>
    );
}

/**
 * Una burbuja del chat (0.42.0, memorizada): sus props son estables entre pintadas (el mensaje conserva su identidad con
 * el «structural sharing» de TanStack Query y las funciones vienen de `useCallback`), así que solo se vuelve a pintar la
 * burbuja que cambió.
 */
const MessageRow = memo(function MessageRow({
    m,
    conversationId,
    workspaceId,
    showAuthor,
    spacing,
    bubbleClass,
    textStyle,
    time,
    when,
    onSuggest,
    suggestBusy,
    suggesting,
    onSaveQuestion,
    onZoom,
    onOpenQuoted,
    found,
}: {
    m: ChatMessage;
    conversationId: string;
    workspaceId: string;
    showAuthor: boolean;
    spacing: (typeof SPACING_CLASS)[keyof typeof SPACING_CLASS];
    bubbleClass: string;
    textStyle: CSSProperties;
    time: (iso: string | null) => string;
    /** Un momento próximo con su día. */
    when: (iso: string) => string;
    /** Solo en los mensajes del cliente con «Sugerir respuesta» disponible. */
    onSuggest?: (messageId: string) => void;
    suggestBusy: boolean;
    suggesting: boolean;
    /** Solo en los mensajes de texto del cliente de una tienda con reseñas (0.56.0). */
    onSaveQuestion?: ((messageId: string) => void) | undefined;
    onZoom: (z: Zoom) => void;
    /** Tocar la cita: ir a ese mensaje. */
    onOpenQuoted: (messageId: string) => void;
    /** Acaba de encontrarse al tocar una cita: se resalta un momento. */
    found: boolean;
}) {
    const { t } = useTranslation();
    const ai = m.author?.kind === 'ai';
    const media = m.attachments.length > 0;
    const empty = emptyBubbleLabel(m);
    return (
        <div
            className={cn(
                'igr:group igr:flex igr:items-center igr:gap-1',
                m.direction === 'out' ? 'igr:justify-end' : 'igr:justify-start',
                showAuthor && spacing.author,
                m.reaction && 'igr:mb-3',
            )}
        >
            {m.direction === 'out' ? <ReplyButton m={m} conversationId={conversationId} /> : null}
            <div
                id={`msg-${m.id}`}
                {...(onSuggest ? { [LONG_PRESS_ATTR]: m.id } : {})}
                // Tamaño e interlineado elegidos en «Apariencia del chat» (0.25.1).
                style={textStyle}
                className={cn(
                    'igr:relative igr:max-w-[85%] igr:rounded-2xl igr:shadow-xs igr:sm:max-w-[72%]',
                    media ? 'igr:p-1.5' : spacing.bubble,
                    m.direction === 'in' && 'igr:rounded-bl-md igr:border igr:bg-card',
                    m.direction === 'out' && !ai && cn('igr:rounded-br-md', bubbleClass),
                    ai && 'igr:rounded-br-md igr:border igr:border-violet-200 igr:bg-violet-50 igr:text-foreground igr:dark:border-violet-400/25 igr:dark:bg-violet-400/10',
                    m.status === 'failed' && 'igr:ring-1 igr:ring-destructive/50',
                    found && 'igr:ring-2 igr:ring-primary/60',
                )}
            >
                {showAuthor && m.author ? (
                    <p
                        className={cn(
                            'igr:mb-0.5 igr:flex igr:items-center igr:gap-1 igr:text-[11px] igr:font-medium',
                            media && 'igr:px-2 igr:pt-1',
                            ai ? 'igr:text-violet-700 igr:dark:text-violet-200' : 'igr:opacity-70',
                        )}
                    >
                        {ai ? <Bot className="igr:size-3" aria-hidden /> : null}
                        {m.author.kind === 'phone' ? <Smartphone className="igr:size-3" aria-hidden /> : null}
                        {m.author.kind === 'auto' ? <Clock className="igr:size-3" aria-hidden /> : null}
                        {m.author.kind === 'auto' ? t('inbox.chat.fromAuto') : ai ? t('inbox.chat.fromAi') : m.author.name}
                    </p>
                ) : null}
                {m.quoted ? <QuotedBlock quoted={m.quoted} onOpen={onOpenQuoted} /> : null}
                {m.attachments.map((a, k) => (
                    <Attachment key={a.id ?? k} a={a} at={m.at} onZoom={onZoom} conversationId={conversationId} />
                ))}
                {m.location ? <LocationCard loc={m.location} /> : null}
                {m.order ? <OrderCard order={m.order} /> : null}
                {(m.contacts ?? []).map((contact, k) => (
                    <ContactCard key={k} contact={contact} />
                ))}
                <div className={cn(media && 'igr:px-2 igr:pt-1 igr:pb-0.5')}>
                    {m.type === 'revoked' ? <p className="igr:text-[11px] igr:italic igr:opacity-70">{t('inbox.chat.revoked')}</p> : null}
                    {m.type === 'media_placeholder' ? <p className="igr:text-[11px] igr:italic igr:opacity-70">{t('inbox.chat.historyMedia')}</p> : null}
                    {empty ? <p className="igr:text-[12px] igr:italic igr:opacity-75">{t(`inbox.shared.empty.${empty}`)}</p> : null}
                    {m.template ? <p className="igr:text-[11px] igr:opacity-70">{t('inbox.chat.template', { name: m.template })}</p> : null}
                    {(NOTED_TYPES as readonly string[]).includes(m.type) ? (
                        <p className="igr:text-[11px] igr:italic igr:opacity-70">{t(m.type === 'ephemeral' ? 'inbox.attachment.ephemeralNote' : `inbox.attachment.${m.type}`)}</p>
                    ) : null}
                    {m.media_url && !media ? (
                        <a href={m.media_url} target="_blank" rel="noopener noreferrer nofollow" className="igr:text-[11px] igr:text-primary igr:underline">
                            {t(`inbox.chat.${openLinkKey(m.type)}`)}
                        </a>
                    ) : null}
                    {/* Como lo ve el cliente (0.27.0): formato de WhatsApp, enlaces y tarjetas. */}
                    {m.text ? <BubbleText text={m.text} /> : null}
                    {m.direction === 'out' ? <BubbleCards cards={m.cards} /> : null}
                    <MediaUnderstood m={m} conversationId={conversationId} />
                    {m.direction === 'out' && m.sell ? <SellBadge sell={m.sell} /> : null}
                    <p className="igr:mt-0.5 igr:flex igr:items-center igr:justify-end igr:gap-1 igr:text-[10px] igr:tabular-nums igr:opacity-60">
                        {/* «Corregir» (0.38.0): abre «Entrenar» con esta respuesta para decirle cómo debió responder. */}
                        {ai && m.ai_turn ? (
                            <Link
                                to={`/w/${workspaceId}/bandeja/agente?seccion=entrenar&respuesta=${encodeURIComponent(m.ai_turn)}`}
                                className="igr:mr-auto igr:font-medium igr:text-violet-700 igr:underline-offset-2 igr:hover:underline igr:dark:text-violet-200"
                            >
                                {t('inbox.chat.correctAi')}
                            </Link>
                        ) : null}
                        {m.edited ? <span>{t('inbox.chat.edited')}</span> : null}
                        {time(m.at)}
                        {m.direction === 'out' ? <DeliveryIcon m={m} /> : null}
                    </p>
                    {m.status === 'failed' && m.failed_reason ? <p className="igr:text-[11px] igr:text-destructive">{m.failed_reason}</p> : null}
                    {/* Estaba en la fila y ya no debía salir (0.75.0): se dio de baja, ya compró o se canceló la campaña. */}
                    {(m.status === 'denied' || m.status === 'skipped') && m.failed_reason ? (
                        <p className="igr:text-[11px] igr:opacity-80">{t('inbox.delivery.notSentBecause', { reason: m.failed_reason })}</p>
                    ) : null}
                    {m.status === 'deferred' && m.deferred_until ? (
                        <p className="igr:text-[11px] igr:opacity-80">
                            {t('inbox.delivery.deferred', { when: when(m.deferred_until) })}
                            {m.deferred_reason && t(`inbox.delivery.deferredReason.${m.deferred_reason}`, { defaultValue: '' }) !== ''
                                ? ` · ${t(`inbox.delivery.deferredReason.${m.deferred_reason}`)}`
                                : ''}
                        </p>
                    ) : null}
                    {(m.degraded ?? []).map((d) => (
                        <p key={d} className="igr:text-[11px] igr:opacity-70">
                            {t(`inbox.chat.degraded_${d}`, { defaultValue: '' })}
                        </p>
                    ))}
                </div>
                {m.reaction ? (
                    <span
                        className={cn(
                            'igr:absolute igr:-bottom-3 igr:rounded-full igr:border igr:bg-card igr:px-1.5 igr:py-0.5 igr:text-[13px] igr:leading-none igr:shadow-xs',
                            m.direction === 'out' ? 'igr:left-2' : 'igr:right-2',
                        )}
                        role="img"
                        aria-label={t('inbox.shared.reacted', { emoji: m.reaction })}
                        title={t('inbox.shared.reacted', { emoji: m.reaction })}
                    >
                        {m.reaction}
                    </span>
                ) : null}
            </div>
            {m.direction === 'in' ? <ReplyButton m={m} conversationId={conversationId} /> : null}
            {onSaveQuestion ? <MessageMenu onSaveQuestion={() => onSaveQuestion(m.id)} /> : null}
            {onSuggest ? (
                <button
                    type="button"
                    onClick={() => onSuggest(m.id)}
                    disabled={suggestBusy}
                    className={cn(
                        'igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:border igr:bg-card igr:text-primary igr:shadow-xs igr:outline-none igr:transition-opacity igr:hover:bg-brand-soft igr:focus-visible:opacity-100 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:cursor-wait',
                        suggesting ? 'igr:opacity-100' : 'igr:opacity-0 igr:group-hover:opacity-100 igr:pointer-coarse:opacity-70',
                    )}
                    aria-label={t('inbox.composer.suggestFor')}
                    title={t('inbox.composer.suggestFor')}
                >
                    {suggesting ? <Loader2 className="igr:size-3.5 igr:animate-spin igr:motion-reduce:animate-none" aria-hidden /> : <Sparkles className="igr:size-3.5" aria-hidden />}
                </button>
            ) : null}
        </div>
    );
});

/** El menú de un mensaje del cliente (0.56.0): por ahora, guardarlo como pregunta de la ficha de un producto. */
function MessageMenu({ onSaveQuestion }: { onSaveQuestion: () => void }) {
    const { t } = useTranslation();
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button
                    type="button"
                    className="igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:border igr:bg-card igr:text-muted-foreground igr:opacity-0 igr:shadow-xs igr:outline-none igr:transition-opacity igr:group-hover:opacity-100 igr:hover:text-foreground igr:focus-visible:opacity-100 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:data-[state=open]:opacity-100 igr:pointer-coarse:opacity-70"
                    aria-label={t('inbox.chat.messageMenu')}
                    title={t('inbox.chat.messageMenu')}
                >
                    <MoreHorizontal className="igr:size-3.5" aria-hidden />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start">
                <DropdownMenuItem onSelect={onSaveQuestion}>
                    <MessageCircleQuestion aria-hidden />
                    {t('inbox.chat.saveQuestion')}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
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
                <span className="igr:block igr:font-medium igr:break-words">{loc.name || t('inbox.shared.location')}</span>
                {loc.address ? <span className="igr:block igr:text-[12px] igr:break-words igr:opacity-75">{loc.address}</span> : null}
                <span className="igr:mt-1 igr:inline-flex igr:items-center igr:gap-1 igr:text-[12px] igr:font-medium igr:underline igr:underline-offset-2">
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
                    <p className="igr:font-medium igr:break-words">{contact.name}</p>
                    {contact.company ? <p className="igr:text-[12px] igr:opacity-75">{contact.company}</p> : null}
                    {contact.email ? <p className="igr:text-[12px] igr:break-all igr:opacity-75">{contact.email}</p> : null}
                </div>
            </div>
            {contact.phones.length > 0 ? (
                <ul className="igr:mt-2 igr:space-y-1.5" aria-label={t('inbox.shared.phones', { name: contact.name })}>
                    {contact.phones.map((phone) => {
                        const wa = waMeUrl(phone);
                        return (
                            <li key={phone} className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                                <span className="igr:me-auto igr:text-[13px] igr:tabular-nums">{phone}</span>
                                <CopyButton value={phone} label={t('inbox.shared.copyPhone')} variant="ghost" size="sm" className="igr:h-7 igr:px-2" />
                                {wa ? (
                                    <a
                                        href={wa}
                                        target="_blank"
                                        rel="noopener noreferrer nofollow"
                                        className="igr:inline-flex igr:h-7 igr:items-center igr:gap-1 igr:rounded-md igr:px-2 igr:text-[12px] igr:font-medium igr:underline igr:underline-offset-2 igr:outline-none igr:hover:bg-black/5 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:dark:hover:bg-white/10"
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

function Attachment({ a, at, onZoom, conversationId }: { a: ChatAttachment; at: string | null; onZoom: (z: Zoom) => void; conversationId: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const view = attachmentView(a.kind, a.mime);
    // Lo compartido sin tipo todavía (0.71.1) se nombra por lo que es («Publicación», «Historia»), no como documento.
    const shared = sharedKind(a.kind);
    const label = shared !== null && !a.ready ? t(`inbox.attachment.shared.${shared}`) : t(`inbox.attachment.${view}`, { defaultValue: a.kind });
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
            <span className="igr:flex igr:size-9 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-destructive/10 igr:text-destructive">
                <FileText className="igr:size-4.5" aria-hidden />
            </span>
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:block igr:truncate igr:text-xs igr:font-medium">{docLabel(a.mime, t)}</span>
                <span className="igr:block igr:text-[11px] igr:opacity-70">{formatBytes(a.size, workspace.locale)}</span>
            </span>
            <Download className="igr:size-4 igr:shrink-0 igr:opacity-70" aria-hidden />
        </a>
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
        <p className="igr:flex igr:items-center igr:gap-1.5 igr:rounded-xl igr:bg-black/5 igr:px-3 igr:py-2 igr:text-[11px] igr:italic igr:opacity-80 igr:dark:bg-white/5">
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
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:rounded-xl igr:bg-black/5 igr:px-3 igr:py-2 igr:text-[11px] igr:italic igr:opacity-80 igr:dark:bg-white/5" role="status">
                <FileText className="igr:size-3.5 igr:shrink-0" aria-hidden />
                {label} · {t('inbox.attachment.loading')}
            </p>
        );
    }
    return (
        <div className="igr:rounded-xl igr:bg-black/5 igr:px-3 igr:py-2 igr:text-[11px] igr:dark:bg-white/5" role="status">
            <p className="igr:flex igr:items-center igr:gap-1.5 igr:italic igr:opacity-80">
                <FileText className="igr:size-3.5 igr:shrink-0" aria-hidden />
                {label} · {t('inbox.attachment.failed')}
            </p>
            <p className="igr:mt-0.5 igr:flex igr:items-start igr:gap-1.5 igr:opacity-80">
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

/** Una nota interna entre los mensajes: solo la ve el equipo (el cliente nunca). */
function NoteBubble({ n, time }: { n: ConversationNote; time: string }) {
    const { t } = useTranslation();
    const text = messageTextStyle(useChatPrefs());
    if (n.for_ai) return <InstructionBubble n={n} time={time} />;
    return (
        <div className="igr:my-1 igr:flex igr:justify-center">
            <div style={text} className="igr:w-full igr:max-w-[85%] igr:rounded-xl igr:border igr:border-amber-300/60 igr:bg-amber-50 igr:px-3.5 igr:py-2 igr:text-amber-950 igr:shadow-xs igr:sm:max-w-[72%] igr:dark:border-amber-400/25 igr:dark:bg-amber-400/10 igr:dark:text-amber-50">
                <p className="igr:mb-0.5 igr:flex igr:items-center igr:gap-1 igr:text-[11px] igr:font-medium igr:text-amber-800 igr:dark:text-amber-200">
                    {n.by_ai ? <Bot className="igr:size-3" aria-hidden /> : <StickyNote className="igr:size-3" aria-hidden />}
                    {n.by_ai ? t('inbox.notes.byAi') : (n.author ?? t('inbox.notes.team'))}
                    <span className="igr:inline-flex igr:items-center igr:gap-0.5 igr:font-normal igr:opacity-80">
                        · <Lock className="igr:size-2.5" aria-hidden />
                        {t('inbox.notes.private')}
                    </span>
                </p>
                <p className="igr:whitespace-pre-wrap igr:break-words">{n.body}</p>
                <p className="igr:mt-0.5 igr:text-right igr:text-[10px] igr:tabular-nums igr:opacity-60">{time}</p>
            </div>
        </div>
    );
}

/** Una instrucción para la IA en este chat (0.16.0): quién la dejó y si sigue rigiendo o ya no (la quitaron o se cerró el chat). */
function InstructionBubble({ n, time }: { n: ConversationNote; time: string }) {
    const { t } = useTranslation();
    const text = messageTextStyle(useChatPrefs());
    return (
        <div className="igr:my-1 igr:flex igr:justify-center">
            <div
                style={text}
                className={cn(
                    'igr:w-full igr:max-w-[85%] igr:rounded-xl igr:border igr:px-3.5 igr:py-2 igr:shadow-xs igr:sm:max-w-[72%]',
                    n.active
                        ? 'igr:border-violet-300/70 igr:bg-violet-50 igr:text-violet-950 igr:dark:border-violet-400/30 igr:dark:bg-violet-400/10 igr:dark:text-violet-50'
                        : 'igr:border-dashed igr:border-border igr:bg-card/80 igr:text-muted-foreground',
                )}
            >
                <p className="igr:mb-0.5 igr:flex igr:flex-wrap igr:items-center igr:gap-1 igr:text-[11px] igr:font-medium">
                    <Sparkles className="igr:size-3" aria-hidden />
                    {t('inbox.instructions.bubble', { name: n.author ?? t('inbox.notes.team') })}
                    <span className="igr:font-normal igr:opacity-80">· {t(n.active ? 'inbox.instructions.active' : 'inbox.instructions.inactive')}</span>
                </p>
                <p className={cn('igr:whitespace-pre-wrap igr:break-words', !n.active && 'igr:line-through igr:decoration-1')}>{n.body}</p>
                <p className="igr:mt-0.5 igr:text-right igr:text-[10px] igr:tabular-nums igr:opacity-60">{time}</p>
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
        ...(named.channel ? { channel: t(`inbox.channel.${named.channel}`, { defaultValue: named.channel }) } : {}),
        ...(named.when ? { when: formatDateTime(named.when, workspace.locale, workspace.timezone) } : {}),
    };
    return (
        <div className="igr:flex igr:justify-center igr:py-1">
            <span
                className={cn(
                    'igr:inline-flex igr:max-w-[90%] igr:items-center igr:gap-1.5 igr:rounded-2xl igr:px-2.5 igr:py-1 igr:text-center igr:text-[11px] igr:text-muted-foreground igr:shadow-xs',
                    e.kind === 'handoff' ? 'igr:bg-warning/15 igr:text-foreground' : 'igr:bg-card/90 igr:ring-1 igr:ring-border',
                )}
            >
                <EventIcon e={e} />
                <span>{t(line.key, values)}</span>
                <span className="igr:shrink-0 igr:tabular-nums igr:opacity-70">{time}</span>
            </span>
        </div>
    );
}

function EventIcon({ e }: { e: ChatEvent }) {
    const cls = 'igr:size-3 igr:shrink-0';
    if (e.kind === 'handoff') return <Hand className={cn(cls, 'igr:text-warning')} aria-hidden />;
    if (e.kind === 'ai_mode') return e.data.reason === 'team' ? <Pause className={cls} aria-hidden /> : <Bot className={cn(cls, 'igr:text-primary')} aria-hidden />;
    if (e.kind === 'status') return <CheckCircle2 className={cn(cls, 'igr:text-success')} aria-hidden />;
    if (e.kind === 'label') return <Tag className={cn(cls, 'igr:text-primary')} aria-hidden />;
    if (e.kind === 'contact_field') return <UserPen className={cn(cls, 'igr:text-primary')} aria-hidden />;
    if (e.kind === 'team_notified') return <BellRing className={cn(cls, 'igr:text-primary')} aria-hidden />;
    if (e.kind === 'follow_up' || e.kind === 'follow_up_on') return <Repeat className={cn(cls, 'igr:text-primary')} aria-hidden />;
    if (e.kind === 'follow_up_off') return <Repeat className={cls} aria-hidden />;
    if (e.kind === 'scheduled') return <Clock className={cn(cls, 'igr:text-primary')} aria-hidden />;
    if (e.kind === 'scheduled_failed') return <AlertCircle className={cn(cls, 'igr:text-destructive')} aria-hidden />;
    if (e.kind === 'action') return <Workflow className={cn(cls, e.data.status === 'failed' ? 'igr:text-destructive' : 'igr:text-primary')} aria-hidden />;
    if (e.kind === 'chat_task') return <CirclePlus className={cn(cls, 'igr:text-primary')} aria-hidden />;
    if (e.kind === 'review_requested') return <ShieldAlert className={cn(cls, 'igr:text-warning')} aria-hidden />;
    if (e.kind === 'agent_routed' || e.kind === 'agent_transferred' || e.kind === 'agent_changed') return <ArrowRightLeft className={cn(cls, 'igr:text-primary')} aria-hidden />;
    if (e.kind === 'visitor_rating') return <Star className={cn(cls, 'igr:text-warning')} aria-hidden />;
    if (e.kind === 'call') {
        const talked = e.data.call_status === 'completed' || e.data.call_status === 'answered';
        return talked ? <PhoneIncoming className={cn(cls, 'igr:text-success')} aria-hidden /> : <PhoneMissed className={cn(cls, 'igr:text-destructive')} aria-hidden />;
    }
    return <UserRoundCheck className={cls} aria-hidden />;
}

function DeliveryIcon({ m }: { m: ChatMessage }) {
    const { t } = useTranslation();
    if (m.read_at) return <CheckCheck className="igr:size-3.5 igr:text-sky-500" role="img" aria-label={t('inbox.delivery.read')} />;
    if (m.delivered_at) return <CheckCheck className="igr:size-3.5" role="img" aria-label={t('inbox.delivery.delivered')} />;
    if (m.status === 'sent') return <Check className="igr:size-3.5" role="img" aria-label={t('inbox.delivery.sent')} />;
    if (['failed', 'bounced', 'denied', 'skipped'].includes(m.status)) return <AlertCircle className="igr:size-3" role="img" aria-label={t('inbox.delivery.notSent')} />;
    const label = m.status === 'sending' ? 'sending' : m.status === 'deferred' ? 'deferredShort' : 'queued';
    return <Clock className="igr:size-3" role="img" aria-label={t(`inbox.delivery.${label}`)} />;
}
